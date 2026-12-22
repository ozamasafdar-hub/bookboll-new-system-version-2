<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\Listing;
use App\Models\SlotLock;
use BookingStatus;
use Carbon\CarbonImmutable;

/** Occupied intervals for the booking picker. Never return a holder's identity or session. */
final class DashboardSlotInventory
{
    public static function forDay(Listing $listing, string $day): array
    {
        $date = CarbonImmutable::parse($day);
        $offsets = [$date->subDay()->toDateString() => -1, $date->toDateString() => 0, $date->addDay()->toDateString() => 1];
        $resources = $listing->resourceRequirements->filter(fn ($r) => (int) $r->pivot->quantity > 0);
        $ids = $resources->modelKeys();
        $bookings = Booking::query()->where('status', '!=', BookingStatus::CANCELLED)
            ->whereIn('date', array_keys($offsets))
            ->where(function ($q) use ($listing, $ids) {
                $q->where('listing_id', $listing->id);
                if ($ids) {
                    $q->orWhereHas('resourcesAllocated', fn ($r) => $r->whereIn('resources.id', $ids));
                }
            });
        $holds = SlotLock::active()->whereIn('date', array_keys($offsets))
            ->whereNotNull('start_time')->whereNotNull('end_time')
            ->where(function ($q) use ($listing, $ids) {
                $q->where('listing_id', $listing->id);
                if ($ids) {
                    $q->orWhereHas('listing.resourceRequirements', fn ($r) => $r->whereIn('resources.id', $ids));
                }
            });
        $limits = [];
        if ($ids) {
            $select = fn ($q) => $q->whereIn('resources.id', $ids)->select('resources.id');
            $bookings->with(['resourcesAllocated' => $select]);
            $holds->with(['listing.resourceRequirements' => $select]);
            foreach ($resources as $resource) {
                $limits[$resource->id] = [
                    'total' => (int) $resource->total_quantity,
                    'per_booking' => (int) $resource->pivot->quantity,
                    'used' => [],
                ];
            }
        }

        $existing = [];
        $fields = ['id', 'listing_id', 'date', 'start_time', 'end_time'];
        foreach ($bookings->get($fields)->toBase()->concat($holds->get($fields)) as $row) {
            $held = $row instanceof SlotLock;
            $sameListing = (int) $row->listing_id === (int) $listing->id;
            $iso = substr((string) $row->date, 0, 10);
            $start = substr($row->start_time, 0, 5);
            $end = substr($row->end_time, 0, 5);
            if ($offsets[$iso] < 0 && $end > $start) {
                continue;
            }
            $interval = [
                'id' => !$held && $sameListing ? (string) $row->id : null,
                'date' => $iso, 'day_offset' => $offsets[$iso],
                'start_time' => $start, 'end_time' => $end,
            ];
            if ($sameListing) {
                $existing[] = $interval;
            }
            if ($limits) {
                $allocated = $held ? $row->listing?->resourceRequirements : $row->resourcesAllocated;
                foreach ($allocated ?? [] as $resource) {
                    $limits[$resource->id]['used'][] = $interval + ['units' => (int) $resource->pivot->quantity];
                }
            }
        }

        return ['existing_bookings' => $existing, 'resource_limits' => array_values($limits)];
    }
}
