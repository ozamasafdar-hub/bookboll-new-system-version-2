<?php

namespace App\Support;

use App\Models\Promocode;
use Illuminate\Validation\ValidationException;

/** Shared, currency-aware economics. A discount changes a sale, not bank cash. */
final class PromotionAllocation
{
    public const VERSION = 'net-checkout-2026-12-06';

    public static function discountMinor(Promocode $promo, int $gross, string $currency): int
    {
        $hasMoneyLimit = $promo->discount_type === 'fixed' || (float) $promo->max_discount_amount > 0 || (float) $promo->min_order_amount > 0;
        if ($hasMoneyLimit && $promo->currency && strtoupper($promo->currency) !== strtoupper($currency)) {
            throw ValidationException::withMessages(['promocode' => 'This code uses a different currency.']);
        }
        if ($gross < Money::toMinor($promo->min_order_amount ?? 0, $currency)) return 0;
        $discount = $promo->discount_type === 'percentage'
            ? Money::percentOf($gross, (float) $promo->discount_value)
            : Money::toMinor($promo->discount_value ?? 0, $currency);
        if ((float) $promo->max_discount_amount > 0) $discount = min($discount, Money::toMinor($promo->max_discount_amount, $currency));
        return max(0, min($gross, $discount));
    }

    /** Largest remainders, stable by item index; input and output are minor units. */
    public static function distribute(int $amount, array $weights): array
    {
        $weights = array_map(fn ($v) => max(0, (int) $v), array_values($weights));
        $total = array_sum($weights);
        $target = min($total, max(0, $amount));
        if (!$total) return array_fill(0, count($weights), 0);
        $parts = $remainders = [];
        foreach ($weights as $i => $weight) {
            $numerator = $target * $weight;
            $parts[$i] = intdiv($numerator, $total);
            $remainders[$i] = $numerator % $total;
        }
        arsort($remainders, SORT_NUMERIC);
        $left = $target - array_sum($parts);
        foreach (array_keys($remainders) as $i) {
            if ($left-- <= 0) break;
            ++$parts[$i];
        }
        return $parts;
    }

    public static function quote(int $gross, int $requestedDiscount, float $rate, bool $bookbollOwned, bool $bookbollFunded): array
    {
        $gross = max(0, $gross);
        $originalFee = $bookbollOwned ? 0 : Money::split($gross, $rate)['fee'];
        $discount = max(0, min($requestedDiscount, $bookbollFunded && !$bookbollOwned ? $originalFee : $gross));
        $net = $gross - $discount;
        $fee = $bookbollOwned ? 0 : ($bookbollFunded ? $originalFee - $discount : Money::split($net, $rate)['fee']);
        return [
            'version' => self::VERSION, 'original_minor' => $gross, 'discount_minor' => $discount,
            'customer_minor' => $net, 'funded_by' => $bookbollOwned || $bookbollFunded ? 'bookboll' : 'provider',
            'operator' => $bookbollOwned ? 'bookboll' : 'provider', 'fee_rate' => $rate,
            'fee_basis_minor' => $bookbollFunded && !$bookbollOwned ? $gross : $net,
            'fee_minor' => $fee, 'bookboll_minor' => $bookbollOwned ? $net : $fee,
            'provider_minor' => $bookbollOwned ? 0 : $net - $fee,
        ];
    }
}
