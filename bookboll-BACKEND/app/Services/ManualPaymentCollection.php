<?php

namespace App\Services;

use App\Models\{Booking, Payment};
use App\Support\{AccessScope, Money};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Compatibility for older clients, using the dashboard's scoped offline collection rules. */
final class ManualPaymentCollection
{
    public function payment(Request $request, int $id)
    {
        $data=$request->validate(['method'=>'required|in:cash,cheque,wire_transfer,credit_card',
            'stripe_charge_id'=>'prohibited','stripe_payment_intent_id'=>'prohibited']);
        $payment=app(PaymentDetailService::class)->find($request->user(),$id);
        abort_unless($payment->booking_id,422,'Only booking receipts can be collected here.');
        return $this->collect($request,(int)$payment->booking_id,$data['method'],$id);
    }

    public function booking(Request $request, bool $confirm = false)
    {
        $rules=['booking_id'=>'required|integer|exists:bookings,id','selected_due_bookings'=>'nullable|array|max:0',
            'stripe_charge_id'=>'prohibited','stripe_payment_intent_id'=>'prohibited'];
        $rules += $confirm ? ['payment_method'=>'required|in:cash,wire,cheque','total_amount'=>'required|numeric|min:0']
            : ['payment_status'=>'required|in:paid_cash,paid_cheque,paid_wire,paid_wire_transfer,paid_credit_card'];
        $data=$request->validate($rules);
        $method=$confirm ? $data['payment_method'] : substr($data['payment_status'],5);
        return $this->collect($request,(int)$data['booking_id'],$method,null,$data['total_amount'] ?? null);
    }

    private function collect(Request $request, int $bookingId, string $method, ?int $paymentId = null, $total = null)
    {
        return DB::transaction(function () use ($request,$bookingId,$method,$paymentId,$total) {
            $booking=AccessScope::applyVenue(Booking::query(), 'venue_id', $request->user())->whereKey($bookingId)->lockForUpdate()->firstOrFail();
            $query=$booking->payments()->orderBy('id');
            $payments=($paymentId ? $query->whereKey($paymentId) : $query->whereIn('status',['pending','unpaid']))->lockForUpdate()->get();
            abort_unless($payments->isNotEmpty(),409,'There is no outstanding payment to collect.');
            abort_unless($booking->status!=='cancelled' && $payments->every(fn($p)=>
                in_array($p->status,['pending','unpaid'],true) && $p->method!=='online'
                && !$p->charge_id && !$p->payment_intent_id && in_array($p->type,['full','remaining'],true)),422,
                'Only unpaid offline receipts on active bookings can be collected. Online payments must be confirmed by Stripe.');
            if ($total !== null) {
                abort_unless($payments->pluck('currency')->unique()->count()===1
                    && Money::toMinor($total,$payments->first()->currency)===$payments->sum(fn($p)=>Money::toMinor($p->amount,$p->currency)),422,
                    'The amount must match this booking’s outstanding payment. Refresh and try again.');
            }
            foreach ($payments as $payment) {
                // Includes historical operator scope and listing restrictions.
                app(PaymentDetailService::class)->find($request->user(),$payment->id);
                $response=app(BookingService::class)->dashboardCollect(Request::create('/','PUT',['method'=>$method]),$booking->id,$payment->id);
                $body=$response->getData(true);
                abort_unless($response->getStatusCode()===200 && ($body['success'] ?? false),
                    $response->getStatusCode()>=400 ? $response->getStatusCode() : 409,
                    $body['message'] ?? 'This payment cannot be collected.');
            }
            return $response;
        },3);
    }
}
