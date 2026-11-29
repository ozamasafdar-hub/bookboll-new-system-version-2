<?php
namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\PaymentDetailService;
use App\Services\PaymentRefundService;
use Illuminate\Http\Request;

class PaymentDetailController extends Controller
{
    public function processingCost(Request $request, int $id, PaymentDetailService $details, \App\Services\PaymentReportService $report)
    {
        $p = $details->find($request->user(), $id);
        $cost = $p->processing_cost;
        abort_unless($cost, 404, 'Stripe has not confirmed processing-cost details yet.');
        $all = \App\Models\Payment::where('charge_id', $p->charge_id)->where('method','online')->whereIn('type',['full','remaining','deposit','commission'])->pluck('id');
        $complete = $report->authorizedQuery($request->user())->whereIn('id', $all)->count() === $all->count();
        if (!$complete) foreach (['charge_amount_minor','settlement_amount_minor','stripe_fee_minor','stripe_net_minor','fee_details'] as $key) unset($cost[$key]);
        $data = ['payment_id'=>$p->payment_id, 'currency'=>$p->currency, 'minor_factor'=>\App\Support\Money::factor($p->currency),
            'settlement_minor_factor'=>\App\Support\Money::factor($cost['settlement_currency']??$p->currency), 'cost'=>$cost,
            'statement'=>'Bookboll statement generated from Stripe Balance Transaction API records. This is not a Stripe-issued tax invoice.',
            'allocation'=>'Shared charges allocate processing costs proportionally to the amount collected for each booking, with rounding conserved across the charge. Cross-currency equivalents use the actual settlement ratio.'];
        if (!$request->boolean('download')) return sendSuccess('Stripe processing cost evidence', $data);
        return response()->streamDownload(function () use ($data) {
            $f=fopen('php://output','w');
            fputcsv($f,['Bookboll processing-cost statement', $data['statement']]);
            fputcsv($f,['Payment reference',$data['payment_id']]);
            fputcsv($f,['Allocation method',$data['allocation']]);
            foreach ($data['cost'] as $k=>$v) {
                $value=is_array($v)?json_encode($v):strval($v);
                if (preg_match('/^[=+@\-\t\r]/',$value)) $value="'".$value;
                fputcsv($f,[$k,$value]);
            }
            fclose($f);
        },'bookboll-processing-cost-'.$p->id.'.csv',['Content-Type'=>'text/csv; charset=UTF-8']);
    }

    public function show(Request $request, int $id, PaymentDetailService $details)
    {
        $request->validate(['row_id'=>'nullable|string|max:100']);
        return sendSuccess('Payment details', $details->details($request->user(), $id, $request->input('row_id')));
    }
    public function preview(Request $request, int $id, PaymentRefundService $refunds)
    {
        return sendSuccess('Review full Stripe refund', $refunds->preview($request->user(), $id));
    }
    private function reviewInput(Request $request, bool $save = false): array
    {
        $request->merge(['reason'=>trim((string)$request->input('reason'))]);
        return $request->validate(['action'=>'required|in:cancelled_uncollected,retained_deposit,provider_split,note,reopen',
            'reason'=>'required|string|min:10|max:1500','fee_amount'=>'nullable|numeric|min:0',
            'fingerprint'=>($save ? 'required' : 'nullable').'|string|size:64']);
    }
    public function reviewPreview(Request $request, int $id, \App\Services\PaymentReviewService $reviews)
    {
        return sendSuccess('Review reporting change',$reviews->preview($request->user(),$id,$this->reviewInput($request)));
    }
    public function reviewSave(Request $request, int $id, \App\Services\PaymentReviewService $reviews)
    {
        return sendSuccess('Payment review saved',$reviews->save($request->user(),$id,$this->reviewInput($request,true)));
    }
    public function collectionPreview(Request $request, int $id, \App\Services\CheckoutPaymentCollection $collections)
    {
        $request->validate(['row_id'=>'nullable|string|max:100']);
        return sendSuccess('Review remaining payment', $collections->preview($request->user(), $id, $request->input('row_id')));
    }
    public function collectCheckout(Request $request, int $id, \App\Services\CheckoutPaymentCollection $collections)
    {
        $data = $request->validate(['row_id'=>'nullable|string|max:100','fingerprint'=>'required|string|size:64','method'=>'required|in:cash,card,cheque,wire_transfer']);
        return sendSuccess('Remaining payment recorded', $collections->collect($request->user(), $id, $data));
    }
    public function refund(Request $request, int $id, PaymentRefundService $refunds)
    {
        $data = $request->validate(['fingerprint'=>'required|string|size:64', 'reason'=>'required|in:requested_by_customer,duplicate,fraudulent', 'requested_for'=>'required|in:provider,bookboll']);
        return sendSuccess('Stripe refund request recorded', $refunds->refund($request->user(), $id, $data['fingerprint'], $data['reason'], $data['requested_for']));
    }
    public function refresh(Request $request, int $id, PaymentRefundService $refunds)
    {
        return sendSuccess('Refund status refreshed', $refunds->refresh($request->user(), $id));
    }
}
