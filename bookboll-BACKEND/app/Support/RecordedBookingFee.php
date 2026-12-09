<?php
namespace App\Support;

use App\Models\Booking;

/** Historical collections must never inherit today's commercial terms. */
final class RecordedBookingFee
{
    public static function rate(Booking $booking): float
    {
        if ($booking->commission_effective_pct !== null) return (float)$booking->commission_effective_pct;
        $context = $booking->financial_context ?? [];
        $evidence = [];
        if (isset($context['fee_rate'])) $evidence[] = (float)$context['fee_rate'];
        $currency = $booking->commission_currency ?: $booking->currency;
        $basis = (int)($context['total_minor'] ?? ($currency ? Money::toMinor($booking->total_price,$currency) : 0));
        $fee = $context['fee_minor'] ?? $booking->commission_fee_minor;
        if ($fee !== null && $basis > 0) $evidence[] = (int)$fee * 100 / $basis;
        $amount = $booking->payment_breakdown['commission_amount'] ?? null;
        if ($amount !== null && is_numeric($amount) && $basis > 0 && $currency) {
            $evidence[] = Money::toMinor($amount,$currency) * 100 / $basis;
        }
        // Compare money, not percentage differences: small receipts can have a
        // visibly different inferred percentage solely from cent rounding.
        $consistent = $basis > 0
            ? count(array_unique(array_map(fn ($rate) => Money::percentOf($basis,$rate),$evidence))) <= 1
            : (!$evidence || max($evidence)-min($evidence)<=0.02);
        abort_unless($evidence && min($evidence)>=0 && max($evidence)<=100
            && $consistent,409,'The original booking fee is missing or conflicting. Financial review is required; current rates were not applied.');
        return $evidence[0];
    }
}
