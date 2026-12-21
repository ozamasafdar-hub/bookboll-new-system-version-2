<?php

namespace App\Services;

use App\Models\{ClassProgram, HostedGame, User, Venue};
use App\Support\{AccessScope, BookingActivity, Capabilities, CustomerTypes, EventAccessScope, MembershipListingPolicy};
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** Counts identifiable customers once per service and once across all visible services. */
final class CustomerActivityReport
{
    public function summarize(User $actor, Builder $bookings, array $filters): array
    {
        $sources = [];
        $unlinkedPlaces = null;
        $booking = $actor->hasCapability(Capabilities::VIEW_BOOKINGS);
        $membership = $actor->hasCapability(Capabilities::VIEW_SUBSCRIPTIONS);
        $event = $actor->hasCapability(Capabilities::VIEW_EVENTS);

        if ($booking) {
            // This is the same scoped, filtered projection as the booking report, including
            // its membership-session, block, cancellation and refund exclusions.
            $selection = (clone $bookings)->reorder()->toBase();
            $sources[] = BookingActivity::eligible(DB::query()->fromSub($selection, 'activity'))
                ->selectRaw("user_id, 'booking' as product");
        }
        if ($membership) {
            $programs = MembershipListingPolicy::scope(ClassProgram::query(), $actor)
                ->when(AccessScope::pinnedProgramIds($actor), fn ($q, $ids) => $q->whereIn('id', $ids));
            $this->locations($programs, $filters, 'venue_id');
            $programIds = $programs->select('id');

            // Register entries can be created by staff. Use the verified enrolment link
            // from the customer detail page, never staff IDs, matching names or emails.
            $members = DB::table('provider_members as m')
                ->join('membership_collections as mc', function ($join) {
                    $join->on('mc.member_id', 'm.id')->on('mc.program_id', 'm.program_id')
                        ->on('mc.customer_id', 'm.created_by');
                })
                ->whereIn('mc.channel', ['marketplace', 'provider_site'])
                ->whereIn('m.program_id', $programIds)
                ->where('m.access_payment_pending', false)
                ->where('m.status', '!=', 'cancelled')
                ->selectRaw("mc.customer_id as user_id, 'membership' as product");
            $this->period($members, $filters, 'm.starts_on', 'm.created_at');
            $sources[] = $members;

            // Older subscriptions use UUIDs. Reuse CRM activation rules. Converted
            // subscriptions and renewals collapse into the same membership flag.
            $sources[] = DB::table('users')->selectRaw("users.id as user_id, 'membership' as product")
                ->whereExists(function ($q) use ($programIds, $filters) {
                    CustomerTypes::membershipExists($q, null)->whereIn('program_id', $programIds);
                    $this->period($q, $filters, DB::raw('COALESCE(started_at, first_charge_at)'), 'class_subscriptions.created_at');
                });
        }
        if ($event) {
            $games = EventAccessScope::apply(HostedGame::query(), $actor)
                ->where('hosted_games.status', '!=', 'cancelled');
            $this->locations($games, $filters, 'location_id');
            $joins = DB::table('game_join_requests as j')
                ->joinSub($games->select(['id', 'game_date']), 'g', 'g.id', '=', 'j.game_id')
                ->leftJoin('users', 'users.uuid', '=', 'j.joiner_customer_id')
                ->where('j.status', 'accepted')
                ->selectRaw("users.id as user_id, 'event' as product");
            $this->period($joins, $filters, 'g.game_date', 'j.created_at');
            // A reserved seat can be valid even when no customer account is linked.
            if (!$filters['customer_id']) {
                $unlinkedPlaces = (clone $joins)->where(fn ($q) => $q
                    ->whereNull('users.id')->orWhere('users.email', 'walkin@bookboll.local'))->count();
            }
            $sources[] = $joins;
        }

        $union = array_shift($sources);
        if (!$union) {
            return array_fill_keys(['venue_bookers', 'membership_customers', 'event_joiners', 'unique_customers', 'multi_service_customers', 'unlinked_event_places'], null);
        }
        foreach ($sources as $source) {
            $union->unionAll($source);
        }
        $people = DB::query()->fromSub($union, 'uses_service')
            ->join('users as person', 'person.id', '=', 'uses_service.user_id')
            ->where(fn ($q) => $q->whereNull('person.email')->orWhere('person.email', '!=', 'walkin@bookboll.local'))
            ->when($filters['customer_id'], fn ($q, $id) => $q->where('person.id', $id))
            ->groupBy('person.id')
            ->selectRaw("MAX(product = 'booking') as booked, MAX(product = 'membership') as enrolled, MAX(product = 'event') as joined_event");
        $counts = DB::query()->fromSub($people, 'people')
            ->selectRaw('SUM(booked) as bookings, SUM(enrolled) as memberships, SUM(joined_event) as events,
                COUNT(*) as customers, SUM(booked + enrolled + joined_event > 1) as multiple')->first();

        return [
            'unlinked_event_places' => $unlinkedPlaces,
            'venue_bookers' => $booking ? (int) $counts->bookings : null,
            'membership_customers' => $membership ? (int) $counts->memberships : null,
            'event_joiners' => $event ? (int) $counts->events : null,
            'unique_customers' => (int) $counts->customers,
            'multi_service_customers' => (int) $counts->multiple,
        ];
    }

    /** The reservation basis uses the event day or membership start. Creation uses the join or enrolment record. */
    private function period($query, array $filters, $serviceDate, string $created): void
    {
        $day = $filters['date_basis'] === 'created' ? $created : $serviceDate;
        foreach (['from' => '>=', 'to' => '<='] as $bound => $op) {
            if ($date = $filters["date_$bound"]) $query->whereDate($day, $op, $date);
            if ($date = $filters["created_$bound"]) $query->whereDate($created, $op, $date);
        }
    }

    /** Only the shared location filters cross products. Booking search and status stay on the booking selection. */
    private function locations(Builder $query, array $filters, string $venueKey): void
    {
        if ($filters['venue_id']) $query->whereIn($venueKey, $filters['venue_id']);
        foreach (['country_id', 'city_id'] as $key) {
            if (!$filters[$key]) continue;
            $venues = Venue::whereIn($key, $filters[$key])->select('id');
            if ($venueKey === 'location_id') {
                // Events can also run at a custom address without a venue.
                $query->where(fn ($q) => $q->whereIn($key, $filters[$key])
                    ->orWhere(fn ($w) => $w->whereNull($key)->whereIn($venueKey, $venues)));
            } else {
                $query->whereIn($venueKey, $venues);
            }
        }
        if ($filters['business_id']) {
            $venues = Venue::query()->where(function ($options) use ($filters) {
                foreach ($filters['business_id'] as $id) {
                    if ($id === 'bookboll') {
                        $options->orWhereRaw("COALESCE(operator_type, IF(business_id IS NOT NULL OR owner_user_id IS NOT NULL,'provider','bookboll')) = 'bookboll'");
                    } else {
                        $options->orWhere('business_id', $id);
                    }
                }
            });
            $query->whereIn($venueKey, $venues->select('id'));
        }
    }
}
