<?php

namespace App\Services\Accounting;

use App\Models\CustomerBookingCreditUse;
use DomainException;
use Illuminate\Support\Facades\DB;

/** Explicit shadow replay; no production wallet or gateway writes. */
final class SavedCreditUseImport
{
    public function __construct(private BookingCreditPosting $posting) {}

    public function import(int $scope, CustomerBookingCreditUse $use): array
    {
        if (!in_array($use->state, ['spent','returned'], true) || $use->settlement_minor === null) throw new DomainException('A spent credit lot with exact settlement evidence is required.');
        $source = $use->credit->payment;
        $receipt = 'payment:'.$source->id;
        $capture = DB::table('accounting_events as e')->join('accounting_lines as l','l.event_id','=','e.id')
            ->where('e.scope_id',$scope)->where('e.purpose','capture_and_processing')->where('l.lot',$receipt)->value('e.id');
        if (!$capture) throw new DomainException('Import the event receipt and bank settlement before its redemption.');
        $payment = $use->payment; $context = $payment->financial_context ?? [];
        $currency = $source->processing_cost['settlement_currency'] ?? null;
        $company = ($context['operator'] ?? '') === 'bookboll' ? $use->settlement_minor : $use->settlement_fee_minor;
        $id = 'booking-credit:'.$use->id;
        $extra=[];
        $native=($use->metadata['policy']??'')==='native-credit-v1';
        if ($native) $extra+=['tender_aud_minor'=>$use->settlement_minor,'native_currency'=>$use->credit->native_currency,'native_minor'=>$use->native_amount_minor,'fx_payer'=>'bookboll'];
        if ($use->credit->source_type==='refund_credit') {
            $refund=$source->paymentRefund;
            if (!$refund || $refund->delivery_method!=='bookboll_credit' || $refund->status!=='succeeded') throw new DomainException('Confirmed credit refund required.');
            $row=collect($refund->credit_context['rows']??[])->firstWhere('payment_id',$source->id);
            if (!$row) throw new DomainException('Exact saved credit funding required.');
            $extra['credit_refund_event_id']=(new CreditRefundPosting(app(Journal::class)))->post($scope,[
                'id'=>'credit-refund:'.$refund->id.':'.$source->id,'capture_event_id'=>(int)$capture,'receipt_id'=>$receipt,
                'original_minor'=>$row['native_minor'],'company_minor'=>$row['bookboll_minor'],'customer_id'=>(int)$use->credit->user_id,
                'retain_platform_fee'=>(int)$refund->policy_version>=4 && $refund->retainsBookbollFee(),'customer_agreed'=>!empty($refund->credit_context['consented_at']),'actor'=>'user:'.$refund->requested_by,
                'reason'=>'Saved funded credit refund','occurred_at'=>$refund->credit_context['consented_at'],
                ...(!empty($row['reserve_policy'])?['reserve_policy'=>$row['reserve_policy']]:[]),
                ...(!empty($row['processing_advance_minor'])?['processing_advance_minor'=>(int)$row['processing_advance_minor']]:[]),
                ...(!empty($row['provider_advance_minor'])?['provider_advance_minor'=>(int)$row['provider_advance_minor']]:[]),
            ]);
        }
        $spent = $this->posting->spend($scope, $extra+['id'=>$id,'capture_event_id'=>(int)$capture,'source_receipt_id'=>$receipt,
            'target_receipt_id'=>'payment:'.$payment->id,'booking_id'=>$use->booking_id,'currency'=>$currency,
            'amount_minor'=>$native?$use->amount_minor:$use->settlement_minor,'company_minor'=>$company,'operator'=>$context['operator'] ?? null,
            'business_id'=>$context['business_id'] ?? null,'original_amount_minor'=>$use->amount_minor,'original_currency'=>$use->credit->currency,
            'occurred_at'=>($payment->paid_at ?? $use->created_at)->toIso8601String()]);
        $returned = $use->state === 'returned' ? $this->posting->returnCredit($scope,$id,['state'=>'returned','occurred_at'=>$use->updated_at->toIso8601String()]) : null;
        return ['spent_event_id'=>$spent,'returned_event_id'=>$returned];
    }
}
