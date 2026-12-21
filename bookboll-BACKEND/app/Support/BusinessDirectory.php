<?php

namespace App\Support;

use App\Models\ClassProgram;
use App\Models\User;
use App\Models\Venue;
use Illuminate\Support\Collection;

/** Inventory for one directory page, including drafts and paused listings. */
final class BusinessDirectory
{
    public static function withInventory(Collection $rows, User $actor): Collection
    {
        if ($rows->isEmpty()) {
            return $rows;
        }

        $ids = $rows->pluck('id')->all();
        $byOwner = $rows->filter(fn ($row) => $row['scope_owner_user_id'])
            ->pluck('id', 'scope_owner_user_id')->all();
        $owners = array_keys($byOwner);
        $allowed = AccessScope::allowedVenueIds($actor);
        $pins = AccessScope::pinnedListingIds($actor);
        $venues = Venue::query()
            ->select(['id', 'city_id', 'business_id', 'owner_user_id'])
            ->where(fn ($q) => $q->whereIn('business_id', $ids)
                ->orWhere(fn ($v) => $v->whereNull('business_id')->whereIn('owner_user_id', $owners)))
            ->where(fn ($q) => $q->whereNull('operator_type')->orWhere('operator_type', 'provider'))
            ->when($allowed !== null, fn ($q) => $q->whereIn('id', $allowed))
            ->withCount(['listings' => fn ($q) => $q->when($pins, fn ($l) => $l->whereIn('listings.id', $pins))])
            ->with('city:id,name,country_id')
            ->get();

        $byVenue = $cities = $venuesCount = $listings = $memberships = [];
        foreach ($venues as $venue) {
            $id = $venue->business_id ?? $byOwner[$venue->owner_user_id];
            $byVenue[$venue->id] = $id;
            $venuesCount[$id] = ($venuesCount[$id] ?? 0) + 1;
            $listings[$id] = ($listings[$id] ?? 0) + $venue->listings_count;
            if ($city = $venue->city) {
                $cities[$id][$city->id] = $city->only(['id', 'name', 'country_id']);
            }
        }

        // A transferred program can be run by a different business than its venue.
        // Explicit operators take precedence. Only unassigned legacy programs use owners.
        $programs = MembershipListingPolicy::scope(ClassProgram::query(), $actor)
            ->where(fn ($q) => $q->where(fn ($explicit) => $explicit
                ->where('operator_type', 'provider')->whereIn('operating_business_id', $ids))
                ->orWhere(fn ($legacy) => $legacy->whereNull('operator_type')
                    ->where(fn ($p) => $p->whereIn('venue_id', array_keys($byVenue))
                        ->orWhere(fn ($solo) => $solo->whereNull('venue_id')
                            ->where(fn ($o) => $o->whereIn('mapped_owner_user_id', $owners)
                                ->orWhereIn('owner_user_id', array_map('strval', $owners)))))))
            ->toBase()->get(['operator_type', 'operating_business_id', 'venue_id', 'mapped_owner_user_id', 'owner_user_id']);
        foreach ($programs as $program) {
            $id = $program->operator_type === 'provider' ? $program->operating_business_id
                : ($byVenue[$program->venue_id] ?? $byOwner[$program->mapped_owner_user_id ?: $program->owner_user_id] ?? null);
            if ($id) {
                $memberships[$id] = ($memberships[$id] ?? 0) + 1;
            }
        }

        return $rows->map(function (array $row) use ($cities, $venuesCount, $listings, $memberships) {
            $id = $row['id'];
            return $row + [
                'cities' => collect($cities[$id] ?? [])->sortBy('name')->values()->all(),
                'venue_count' => $venuesCount[$id] ?? 0,
                'venue_listing_count' => $listings[$id] ?? 0,
                'membership_listing_count' => $memberships[$id] ?? 0,
                'listing_count' => ($listings[$id] ?? 0) + ($memberships[$id] ?? 0),
            ];
        });
    }
}
