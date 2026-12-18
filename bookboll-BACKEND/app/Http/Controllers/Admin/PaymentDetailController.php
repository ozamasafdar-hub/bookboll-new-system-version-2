<?php
namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\PaymentDetailService;
use App\Services\PaymentRefundService;
use Illuminate\Http\Request;

class PaymentDetailController extends Controller
{
    public function processingCost(Request $request, int $id, \App\Services\StripeFeeEvidence $evidence)
    {
        $request->validate(['format'=>'nullable|in:pdf,csv','scope'=>'nullable|in:booking,checkout']);
        $p=$evidence->payment($request->user(),$id);
        $data=$evidence->data($request->user(),$p,$request->input('scope')==='checkout');
        if (!$request->boolean('download')) return sendSuccess('Stripe processing cost evidence', $data);
        abort_unless(($data['cost']['status']??'')==='confirmed',409,'Wait for Stripe to confirm the processing cost.');
        if ($request->input('format')==='pdf') {
            return \Barryvdh\DomPDF\Facade\Pdf::loadView('pdfs.stripe-processing-cost',['data'=>$data])
                ->setOptions(['isRemoteEnabled'=>false,'isPhpEnabled'=>false,'isJavascriptEnabled'=>false])
                ->setPaper('a4')->download('bookboll-fee-statement-'.$p->id.'.pdf')->header('Cache-Control','private, no-store');
        }
        return response()->streamDownload(function () use ($data) {
            $f=fopen('php://output','w');
            fputcsv($f,['Bookboll processing-cost statement', $data['statement']]);
            fputcsv($f,['Payment reference',$data['payment_id']]);
            fputcsv($f,['Allocation method',$data['allocation']]);
            fputcsv($f,['Additional dispute fees (settlement minor units)',$data['dispute_fee_minor']??0]);
            foreach ($data['cost'] as $k=>$v) {
                $value=is_array($v)?json_encode($v):strval($v);
                if (preg_match('/^[=+@\-\t\r]/',$value)) $value="'".$value;
                fputcsv($f,[$k,$value]);
            }
            fclose($f);
        },'bookboll-processing-cost-'.$p->id.'.csv',['Content-Type'=>'text/csv; charset=UTF-8','Cache-Control'=>'private, no-store']);
    }

    public function feeReport(Request $request, int $id, \App\Services\StripeFeeEvidence $evidence)
    {
        return sendSuccess('Stripe fee report checked',$evidence->request($request->user(),$id));
    }
    public function feeReportDownload(Request $request, int $id, \App\Services\StripeFeeEvidence $evidence)
    {
        $rows=$evidence->reportRows($request->user(),$id);
        return response()->streamDownload(function() use($rows) {
            $f=fopen('php://output','w');fputcsv($f,array_keys($rows[0]),',','"','');
            foreach($rows as $row) fputcsv($f,array_map(fn($v)=>preg_match('/^[=+@\-\t\r]/',(string)$v)?"'".$v:$v,$row),',','"','');
            fclose($f);
        },'stripe-fee-report-extract-'.$id.'.csv',['Content-Type'=>'text/csv; charset=UTF-8','Cache-Control'=>'private, no-store']);
    }

    public function show(Request $request, int $id, PaymentDetailService $details)
    {
        $request->validate(['row_id'=>'nullable|string|max:100', 'share'=>'nullable|in:provider']);
        return sendSuccess('Payment details', $details->details($request->user(), $id, $request->input('row_id'), $request->input('share') === 'provider'));
    }
    private function requireReceiptScope(Request $request): void
    {
        // Never silently turn an amount-specific request into a full receipt refund.
        abort_if($request->hasAny(['amount','amount_minor','refund_amount','refund_amount_minor']), 422,
            'Use partial_minor for a custom refund in checkout minor units.');
    }

    public function preview(Request $request, int $id, PaymentRefundService $refunds)
    {
        $this->requireReceiptScope($request);
        $request->validate(['partial_minor'=>'sometimes|required|integer|min:1|max:999999999']);
        $data=$request->validate(['booking_id'=>'nullable|integer|min:1']);
        return sendSuccess('Review refund selection', $refunds->preview($request->user(), $id,isset($data['booking_id'])?(int)$data['booking_id']:null,$request->input('partial_minor')));
    }
    public function refundReview(Request $request, int $id, PaymentDetailService $details)
    {
        abort_unless(\App\Support\PaymentRefundAccess::canRefund($request->user()),403,'Refund review is restricted to authorised financial users.');
        $data=$request->validate(['reason'=>'required|string|min:10|max:1000']);
        $business=\App\Support\AccessScope::managedBusiness($request->user());
        $payment=$details->find($request->user(),$id);
        abort_unless((\App\Support\PaymentRefundAccess::platform($request->user()) || ($business && (int)($payment->financial_context['business_id']??0)===(int)$business->id))
            && $payment->method==='online' && $payment->status==='paid' && !$payment->payment_refund_id,403,'Only your own unrefunded online receipts may be submitted for review.');
        \Illuminate\Support\Facades\DB::table('payment_refund_reviews')->insertOrIgnore(['payment_id'=>$id,'business_id'=>$payment->financial_context['business_id']??null,
            'requested_by'=>$request->user()->id,'reason'=>$data['reason'],'status'=>'pending','created_at'=>now(),'updated_at'=>now()]);
        return sendSuccess('Sent to Bookboll for refund review. No money has moved.');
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
        $this->requireReceiptScope($request);
        $request->validate(['partial_minor'=>'sometimes|required|integer|min:1|max:999999999']);
        $data = $request->validate(['fee_payer'=>'nullable|in:provider,bookboll','fingerprint'=>'required|string|size:64', 'reason'=>'required|in:requested_by_customer,duplicate,fraudulent', 'requested_for'=>'nullable|in:provider,bookboll,customer',
            'delivery_method'=>'nullable|in:online,bookboll_credit','customer_agreed'=>'nullable|boolean',
            'booking_id'=>'nullable|integer|min:1','cancel_booking_ids'=>'nullable|array','cancel_booking_ids.*'=>'integer|min:1|distinct']);
        return sendSuccess('Refund recorded', $refunds->refund($request->user(), $id, $data['fingerprint'], $data['reason'], $data['requested_for']??'provider', $data['delivery_method']??'bookboll_credit', $data['customer_agreed']??false,
            isset($data['booking_id'])?(int)$data['booking_id']:null,$data['cancel_booking_ids']??[], $data['fee_payer']??null,$request->input('partial_minor')));
    }
    public function refresh(Request $request, int $id, PaymentRefundService $refunds)
    {
        return sendSuccess('Refund status refreshed', $refunds->refresh($request->user(), $id));
    }
}
