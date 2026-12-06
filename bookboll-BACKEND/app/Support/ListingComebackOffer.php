<?php

namespace App\Support;

use App\Models\Listing;
use App\Models\Venue;
use Illuminate\Support\Facades\Validator;

final class ListingComebackOffer
{
    public static function owner(?Venue $venue): array
    {
        $operator = $venue?->operator_type ?: (($venue?->business_id || $venue?->owner_user_id) ? 'provider' : 'bookboll');
        return ['operator' => $operator, 'business_id' => $operator === 'provider' ? ($venue?->business_id ?: \App\Models\Business::forOwnerId($venue?->owner_user_id)?->id) : null,
            'owner_user_id' => $operator === 'provider' ? $venue?->owner_user_id : null];
    }

    public static function normalize(Listing $listing, ?array $input): array
    {
        $data = Validator::make(['comeback_offer' => $input ?? []], [
            'comeback_offer.enabled' => 'sometimes|boolean',
            'comeback_offer.discount_pct' => 'nullable|numeric|gt:0|max:100',
            'comeback_offer.max_discount' => 'nullable|numeric|gt:0',
        ])->validate()['comeback_offer'] ?? [];
        $enabled = (bool) ($data['enabled'] ?? false);
        $rate = (float) ($data['discount_pct'] ?? 10);
        $venue = Venue::find($listing->venue_id);
        $owner = self::owner($venue);
        $previous = json_decode($listing->getRawOriginal('comeback_offer') ?: 'null', true) ?: [];
        if ($previous && (bool) ($previous['enabled'] ?? false) === $enabled
            && (float) ($previous['discount_pct'] ?? 10) === $rate
            && (float) ($previous['max_discount'] ?? 0) === (float) ($data['max_discount'] ?? 0)
            && ($previous['funding'] ?? []) === $owner
            && ($previous['currency'] ?? null) === CommissionPolicy::currencyFor($listing)) return $previous;
        $actor = auth()->user();
        if ($actor && !AccountAdministration::isSuperAdmin($actor)) {
            $old = json_decode($listing->getRawOriginal('comeback_offer') ?: 'null', true) ?: [];
            $changed = (bool) ($old['enabled'] ?? false) !== $enabled
                || ($enabled && ((float) ($old['discount_pct'] ?? 10) !== $rate
                    || (float) ($old['max_discount'] ?? 0) !== (float) ($data['max_discount'] ?? 0)
                    || ($old['funding'] ?? []) !== $owner
                    || ($old['currency'] ?? null) !== CommissionPolicy::currencyFor($listing)));
            if ($changed) abort_unless(AccessScope::isProviderScoped($actor) && $owner['operator'] === 'provider'
                && (int) AccessScope::businessId($actor) === (int) $owner['business_id'], 403,
                'Only this business or a superadmin can authorize its comeback offer.');
        }
        if ($enabled && $owner['operator'] === 'provider' && !$owner['business_id']) {
            throw \Illuminate\Validation\ValidationException::withMessages(['comeback_offer' => 'Assign an active business before enabling this offer.']);
        }
        return ['version' => PromotionAllocation::VERSION, 'enabled' => $enabled, 'discount_pct' => $rate,
            'max_discount' => isset($data['max_discount']) ? (float) $data['max_discount'] : null,
            'currency' => CommissionPolicy::currencyFor($listing), 'funding' => $owner,
            'accepted_by' => auth()->id(), 'accepted_at' => now()->toIso8601String(),
            'enabled_at' => $enabled ? (($previous['enabled'] ?? false) && ($previous['funding'] ?? []) === $owner ? ($previous['enabled_at'] ?? now()->toIso8601String()) : now()->toIso8601String()) : null];
    }

    public static function active(Listing $listing): bool
    {
        $offer = $listing->comeback_offer ?? [];
        return ($offer['enabled'] ?? false) && ($offer['funding'] ?? []) === self::owner($listing->venue)
            && ($offer['currency'] ?? null) === CommissionPolicy::currencyFor($listing);
    }
}
