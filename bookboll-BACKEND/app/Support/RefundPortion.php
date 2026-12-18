<?php

namespace App\Support;

use App\Models\Payment;
use App\Services\SettlementWalletLedger;

/** All deltas use consecutive boundaries of the original, immutable receipt. */
final class RefundPortion
{
    public static function range(Payment $payment, int $amount): array
    {
        $ctx = $payment->financial_context;
        $start = (int)($ctx['partial_refund']['loss_minor'] ?? 0);
        $gross = Money::toMinor($payment->amount, $payment->currency);
        abort_unless($amount > 0 && $start >= 0 && $amount <= $gross - $start, 422,
            'Enter an amount within the remaining refundable balance.');
        $end = $start + $amount;
        $range = compact('gross','start','end','amount');
        $snapshot = $ctx['tax'] ?? $payment->booking?->financial_context['tax'] ?? null;
        $offset = $ctx['tax_offset_minor'] ?? (($payment->type === 'remaining' || !empty($ctx['booking_credit_tender_id']))
            ? ($snapshot['total_minor'] ?? $gross) - $gross : 0);
        $tax = SaleTax::slice($snapshot, $payment->currency, $amount, $offset + $start);
        abort_if(!empty($snapshot['tax_minor']) && !$tax,409,'Review the original tax breakdown before refunding.');
        if ($tax) $tax['returned_minor'] = $tax['tax_minor'];
        $fee = $payment->ownedAllocations->firstWhere('bucket','platform')?->amount_minor
            ?? SettlementWalletLedger::bookingFee($payment);
        return $range + ['tax'=>$tax, 'fee_minor'=>self::slice($range, (int)$fee)];
    }

    public static function slice(array $range, int $total): int
    {
        $half = intdiv($range['gross'], 2);
        return intdiv($range['end'] * $total + $half, $range['gross'])
            - intdiv($range['start'] * $total + $half, $range['gross']);
    }
}
