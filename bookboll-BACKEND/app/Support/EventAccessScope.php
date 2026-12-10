<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/** The same event ownership boundary for reports and moderation actions. */
final class EventAccessScope
{
    public static function apply(Builder $query, ?User $actor): Builder
    {
        if (! $actor) {
            return $query->whereRaw('1 = 0');
        }
        $venueIds = AccessScope::allowedVenueIds($actor);
        if ($venueIds !== null && (! AccessScope::isPlatform($actor)
            || $actor->assigned_city_ids || $actor->assigned_business_ids || AccessScope::pinnedVenueIds($actor))) {
            $query->whereIn('location_id', $venueIds);
        }
        $countries = AccessScope::jurisdictionCountryIds($actor);

        return $query
            ->when($countries !== null, fn ($q) => $q->whereIn('country_id', $countries))
            ->when(AccessScope::pinnedListingIds($actor), fn ($q, $ids) => $q->whereIn('listing_id', $ids));
    }
}
