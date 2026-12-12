<?php

namespace App\Support;

use App\Models\Listing;
use App\Models\Venue;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Validator;

final class ListingLastMinuteOffer
{
    public static function normalize(Listing $listing, ?array $input): array
    {
        $data = Validator::make(['last_minute_offer' => $input ?? []], [
            'last_minute_offer.enabled' => 'sometimes|boolean',
            'last_minute_offer.discount_pct' => 'required_if:last_minute_offer.enabled,true|nullable|numeric|gt:0|max:100',
            'last_minute_offer.window_minutes' => 'required_if:last_minute_offer.enabled,true|nullable|integer|min:1|max:10080',
        ])->validate()['last_minute_offer'] ?? [];
        $enabled = (bool) ($data['enabled'] ?? false);
        $rate = (float) ($data['discount_pct'] ?? 10);
        $window = (int) ($data['window_minutes'] ?? 120);
        $owner = ListingComebackOffer::owner(Venue::find($listing->venue_id));
        $currency = CommissionPolicy::currencyFor($listing);
        $previous = json_decode($listing->getRawOriginal('last_minute_offer') ?: 'null', true) ?: [];
        $same = (bool) ($previous['enabled'] ?? false) === $enabled
            && (float) ($previous['discount_pct'] ?? 10) === $rate
            && (int) ($previous['window_minutes'] ?? 120) === $window
            && ($previous['funding'] ?? []) === $owner
            && ($previous['currency'] ?? null) === $currency;
        if ($previous && $same) return $previous;

        $actor = auth()->user();
        if ($actor && !AccountAdministration::isSuperAdmin($actor) && ($enabled || ($previous['enabled'] ?? false))) {
            abort_unless(AccessScope::isProviderScoped($actor) && $owner['operator'] === 'provider'
                && (int) AccessScope::businessId($actor) === (int) $owner['business_id'], 403,
                'Only this business or a superadmin can authorize its last-minute offer.');
        }
        if ($enabled && $owner['operator'] === 'provider' && !$owner['business_id']) {
            throw \Illuminate\Validation\ValidationException::withMessages(['last_minute_offer' => 'Assign an active business before enabling this offer.']);
        }
        return ['enabled'=>$enabled, 'discount_pct'=>$rate, 'window_minutes'=>$window,
            'funding'=>$owner, 'currency'=>$currency, 'accepted_by'=>auth()->id(), 'accepted_at'=>now()->toIso8601String()];
    }

    /** Prices are recalculated on the server; never trust a client discount or clock. */
    public static function quote(Listing $listing, string $date, string $startTime, float $price): array
    {
        $base = round(max(0, $price), 2);
        $result = ['price'=>$base, 'original_price'=>$base, 'discount'=>0.0, 'discount_pct'=>0.0];
        $offer = $listing->last_minute_offer ?? [];
        if (!($offer['enabled'] ?? false) || $price <= 0) return $result;
        if (($offer['funding'] ?? []) !== ListingComebackOffer::owner($listing->venue)
            || ($offer['currency'] ?? null) !== CommissionPolicy::currencyFor($listing)) return $result;
        $zone = $listing->venue?->timezone_override ?: config('app.timezone');
        $start = CarbonImmutable::parse($date.' '.substr($startTime, 0, 5), $zone);
        $seconds = $start->getTimestamp() - CarbonImmutable::now($zone)->getTimestamp();
        if ($seconds <= 0 || $seconds > (int) ($offer['window_minutes'] ?? 0) * 60) return $result;
        $rate = max(0, min(100, (float) ($offer['discount_pct'] ?? 0)));
        $discount = round($base * $rate / 100, 2);
        return ['price'=>round($base - $discount, 2), 'original_price'=>$base, 'discount'=>$discount, 'discount_pct'=>$rate];
    }
}
