<?php
namespace App\Http\Controllers;

use App\Services\CustomerBookingCredit;
use App\Services\RefundDecisions;
use Illuminate\Http\Request;

class CustomerBookingCreditController extends Controller
{
    public function index(Request $request, CustomerBookingCredit $credits)
    {
        $payer = $request->user();
        return sendSuccess('Booking credit', $credits->statement($payer) + [
            'refund_update'=>\App\Services\RefundNotifications::detail($payer,$request->integer('refund')),
            'refund_requests'=>app(RefundDecisions::class)->pending($payer),
        ]);
    }

    public function decide(Request $request, RefundDecisions $decisions, int $refund)
    {
        $reviewed = $request->validate([
            'destination'=>'required|string|in:credit,card',
            'amount_minor'=>'required|integer|min:1', 'currency'=>'required|string|size:3',
            'confirmed'=>'required|accepted',
        ]);
        $decision = $decisions->choose($request->user(), $refund, $reviewed['destination'], $reviewed);
        return sendSuccess('Refund choice saved', [
            'id'=>$refund, 'state'=>$decision['state'], 'amount_minor'=>$decision['amount_minor'],
            'currency'=>$decision['currency'], 'decided_at'=>$decision['decided_at'],
        ]);
    }
    public function retry(Request $request, \App\Services\RefundCardDelivery $delivery, int $attempt)
    {
        $request->validate(['confirmed'=>'required|accepted','destination'=>'sometimes|in:credit,card',
            'amount_minor'=>'required_if:destination,credit|integer|min:1','currency'=>'required_if:destination,credit|string|size:3']);
        $prior = \App\Models\CustomerCreditBankRefund::whereKey($attempt)
            ->where(fn($q)=>$q->where('requested_by',$request->user()->id)
                ->orWhere('reason',\App\Services\RefundCardDelivery::DEADLINE_REASON))
            ->whereHas('credit',fn($q)=>$q->where('user_id',$request->user()->id))->firstOrFail();
        abort_unless(in_array($prior->status,['failed','canceled'],true),409,'This return cannot be retried.');
        if ($request->input('destination')==='credit') {
            abort_unless($prior->amount_minor===$request->integer('amount_minor') && $prior->currency===$request->input('currency'),409);
            $delivery->deliver($prior->credit_id,$prior,true);
            return sendSuccess('Bookboll credit accepted',['status'=>'credit_accepted']);
        }
        $result = $delivery->deliver($prior->credit_id,$prior);
        return sendSuccess('Card refund status',['status'=>$result->status]);
    }

    public function quote(Request $request, \App\Services\CustomerCreditQuote $quotes)
    {
        $d=$request->validate(['currency'=>'required|string|size:3','due'=>'required|numeric|min:0.01|max:1000000']);
        $currency=strtoupper($d['currency']);
        return sendSuccess('Credit payment quote',$quotes->create($request->user(),$currency,\App\Support\Money::toMinor($d['due'],$currency)));
    }
}
