<?php
namespace App\Support;

use App\Models\{Listing,Promocode};

/** The same promo budget is used by checkout preview, booking creation and rewards. */
final class BookingPromotion
{
    public static function platformFunded(?Promocode $promo): bool
    {
        return $promo && !$promo->is_gift_card_promocode && ($promo->recipient !== 'provider');
    }

    public static function bookbollOwned(Listing $listing): bool
    {
        $venue = $listing->venue;
        return $venue && ($venue->operator_type === 'bookboll' || (!$venue->operator_type && !$venue->business_id && !$venue->owner_user_id));
    }

    public static function allowsSurface(?Promocode $promo, string $surface): bool
    {
        if (!$promo) return true;
        if ($promo->channels) return in_array($surface === 'provider_site' ? 'site' : $surface, $promo->channels, true);
        return !$promo->comeback_booking_id || $surface === 'marketplace';
    }

    public static function snapshot(Promocode $promo, Listing $listing, \App\Models\Booking $booking): array
    {
        $currency = $booking->commission_currency ?: CommissionPolicy::currencyFor($listing);
        $owned = self::bookbollOwned($listing);
        $owner = ListingComebackOffer::owner($listing->venue);
        $bookboll = $owned || self::platformFunded($promo);
        $net = Money::toMinor($booking->total_price, $currency);
        $discount = Money::toMinor((float) $booking->discount_amount - (float) $booking->loyalty_discount, $currency);
        $fee = $owned ? 0 : max(0, (int) $booking->commission_fee_minor - Money::toMinor((float) $booking->platform_promo_discount + (float) $booking->loyalty_discount, $currency));
        $systemFee = !$owned && ($booking->financial_context['offline_fee_assessed'] ?? false);
        if ($systemFee) $fee = (int) ($booking->financial_context['offline_fee_minor'] ?? 0);
        return ['version' => PromotionAllocation::VERSION, 'code' => $promo->code, 'promocode_id' => $promo->id,
            'recipient' => $bookboll ? 'bookboll' : 'provider', 'funded_by' => $bookboll ? 'bookboll' : 'provider',
            'funding_business_id' => $bookboll ? null : $owner['business_id'],
            'funding_name' => $bookboll ? 'Bookboll' : (\App\Models\Business::find($owner['business_id'])?->name ?: 'Provider'),
            'owner' => $owner, 'currency' => $currency, 'original_minor' => Money::toMinor($booking->subtotal, $currency),
            'discount_minor' => $discount, 'discount' => Money::toMajor($discount, $currency), 'customer_minor' => $net,
            'fee_basis_minor' => $booking->payment_breakdown['tax']['net_minor'] ?? ($systemFee ? (int) ($booking->financial_context['offline_fee_basis_minor'] ?? $booking->financial_context['total_minor'] ?? $net) : $net + Money::toMinor((float) $booking->platform_promo_discount + (float) $booking->loyalty_discount, $currency)),
            'fee_rate' => $owned ? 0 : (float) ($systemFee ? $booking->financial_context['offline_fee_rate'] : $booking->commission_effective_pct), 'fee_minor' => $fee,
            'fee_type' => $systemFee ? 'system_fee' : 'platform_fee',
            'bookboll_minor' => $owned ? $net : $fee, 'provider_minor' => $owned ? 0 : $net - $fee,
            'platform_funded' => (float) $booking->platform_promo_discount, 'comeback' => (bool) $promo->comeback_booking_id];
    }

    public static function fee(Listing $listing, float $gross, string $surface, string $method, int $count = 1): float
    {
        // Owned venues retain the same recorded commission mechanics as external venues.
        if (in_array($method,['cash','cash_on_arrival'],true)) return 0;
        $currency = CommissionPolicy::currencyFor($listing);
        return Money::toMajor(Money::percentOf(Money::toMinor($gross, $currency), CommissionPolicy::effectiveRatePct($listing, $surface)), $currency);
    }

    public static function deposit(Listing $listing, float $gross, string $surface): float
    {
        $currency = CommissionPolicy::currencyFor($listing);
        $quote = CommissionPolicy::quote($listing, $surface, Money::toMinor($gross, $currency), $currency, 'deposit');
        return Money::toMajor($quote['due_now_minor'], $currency);
    }

    public static function discount(Promocode $promo, Listing $listing, float $gross, string $surface, string $method, int $count = 1): float
    {
        return self::breakdown($promo, $listing, [$gross], $surface, $method)['discount'];
    }

    /** Price each slot first so rounding and fixed deposits cannot overspend a fee. */
    public static function breakdown(?Promocode $promo, Listing $listing, array $grossAmounts, string $surface, string $method): array
    {
        $currency = CommissionPolicy::currencyFor($listing);
        $exponent = Money::exponent($currency);
        $grossAmounts = array_map(fn ($v) => Money::toMajor(max(0, Money::toMinor($v, $currency)), $currency), array_values($grossAmounts));
        $owned = self::bookbollOwned($listing);
        $funded = self::platformFunded($promo) && !$owned;
        $fees = array_map(fn ($gross) => self::fee($listing, $gross, $surface, $method), $grossAmounts);
        $weights = $funded ? $fees : $grossAmounts;
        $discount = $promo && self::allowsSurface($promo, $surface)
            ? Money::toMajor(PromotionAllocation::discountMinor($promo, array_sum(array_map(fn ($v) => Money::toMinor($v, $currency), $grossAmounts)), $currency), $currency) : 0;
        $parts = self::distribute(min($discount, array_sum($weights)), $weights, $currency);
        $platform = $funded ? $parts : array_fill(0, count($parts), 0.0);
        $netFees = array_map(fn ($i) => max(0, self::fee($listing, $grossAmounts[$i] - $parts[$i] + $platform[$i], $surface, $method) - $platform[$i]), array_keys($grossAmounts));
        $deposit = $method === 'deposit_remaining_on_arrival'
            ? array_sum(array_map(fn ($i) => max(0, self::deposit($listing, $grossAmounts[$i] - $parts[$i] + $platform[$i], $surface) - $platform[$i]), array_keys($grossAmounts))) : 0;
        return ['deposit' => round($deposit, $exponent), 'discount' => round(array_sum($parts), $exponent), 'parts' => $parts, 'platform_parts' => $platform,
            'platform_discount' => round(array_sum($platform), $exponent), 'fee_parts' => $netFees, 'fee' => round(array_sum($netFees), $exponent)];
    }

    /** Largest-remainder allocation: never put an equal discount on unequal slots. */
    public static function distribute(float $amount, array $weights, string $currency = 'QAR'): array
    {
        $parts = PromotionAllocation::distribute(Money::toMinor($amount, $currency), array_map(fn ($v) => Money::toMinor($v, $currency), $weights));
        return array_map(fn ($v) => Money::toMajor($v, $currency), $parts);
    }
}
