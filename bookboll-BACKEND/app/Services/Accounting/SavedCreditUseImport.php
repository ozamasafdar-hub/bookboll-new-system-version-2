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
        $spent = $this->posting->spend($scope, ['id'=>$id,'capture_event_id'=>(int)$capture,'source_receipt_id'=>$receipt,
            'target_receipt_id'=>'payment:'.$payment->id,'booking_id'=>$use->booking_id,'currency'=>$currency,
            'amount_minor'=>$use->settlement_minor,'company_minor'=>$company,'operator'=>$context['operator'] ?? null,
            'business_id'=>$context['business_id'] ?? null,'original_amount_minor'=>$use->amount_minor,'original_currency'=>$use->credit->currency,
            'occurred_at'=>($payment->paid_at ?? $use->created_at)->toIso8601String()]);
        $returned = $use->state === 'returned' ? $this->posting->returnCredit($scope,$id,['state'=>'returned','occurred_at'=>$use->updated_at->toIso8601String()]) : null;
        return ['spent_event_id'=>$spent,'returned_event_id'=>$returned];
    }
}
