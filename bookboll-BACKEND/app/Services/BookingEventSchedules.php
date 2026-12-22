<?php

namespace App\Services;

use App\Models\{Booking, Business, User};
use App\Support\{BookingEventPolicy, BookingPurpose, BusinessSupport};
use Carbon\CarbonImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Owner-only order foundation, never a participant response. A snapshot records
 * the available units, not a selection, an allocation or a grant of access.
 * $site is resolved by the server, null only on the marketplace.
 */
final class BookingEventSchedules
{
    public function review(int $bookingId, ?Business $site): array
    {
        $this->guard();

        return $this->resolve($bookingId, $site, false);
    }

    /** Prior evidence is not authorization. Rebuild the whole order on return. */
    public function reopen(int $bookingId, ?Business $site, string $revision): array
    {
        $current = $this->review($bookingId, $site);
        abort_unless(hash_equals($current['revision'], $revision)
            && DB::table('booking_event_schedules')->where('owner_id', $current['owner_id'])
                ->where('policy_version', $current['policy']['event_policy_version'])
                ->where('checkout_reference', $current['checkout_reference'])
                ->where('revision', $revision)->exists(), 409, 'Review the updated bookings before continuing.');

        return $current;
    }

    public function capture(int $bookingId, ?Business $site, string $reviewedRevision): array
    {
        $this->guard();
        abort_unless(config('booking_events.capture') === true, 404);

        return DB::transaction(function () use ($bookingId, $site, $reviewedRevision) {
            $schedule = $this->resolve($bookingId, $site, true);
            abort_unless($schedule['windows'] && hash_equals($schedule['revision'], $reviewedRevision),
                409, 'Review the updated bookings before continuing.');

            // Every writer locks the same booking rows in the same order first.
            $snapshots = DB::table('booking_event_schedules');
            if (! $snapshots->where('revision', $schedule['revision'])->lockForUpdate()->exists()) {
                DB::table('booking_event_schedules')->insert([
                    'revision' => $schedule['revision'],
                    'owner_id' => $schedule['owner_id'],
                    'checkout_reference' => $schedule['checkout_reference'],
                    'policy_version' => $schedule['policy']['event_policy_version'],
                    'snapshot' => json_encode($schedule, JSON_THROW_ON_ERROR),
                    'created_at' => now('UTC'),
                ]);
            }

            return $schedule;
        }, 3);
    }

    private function guard(): void
    {
        abort_unless(config('booking_events.review') === true && config('preview.workspace') === true
            && config('preview.enabled') === true, 404);
        $database = DB::connection()->getDatabaseName();
        $isolated = app()->runningUnitTests() && app()->runningInConsole() && $database === ':memory:';
        abort_unless($isolated || ($database === 'bookboll_preview'
            && Schema::hasTable('preview_import_marker') && DB::table('preview_import_marker')->exists()), 404);

        $owner = auth()->user();
        abort_unless($owner instanceof User && $owner->exists && $owner->getKey() && $owner->status === User::ACTIVE
            && ! BusinessSupport::session(), 403);
    }

    private function resolve(int $bookingId, ?Business $site, bool $lock): array
    {
        $ownerId = (int) auth()->id();
        $owned = Booking::query()->where('user_id', $ownerId);
        if ($site !== null) {
            abort_unless($site->exists && $site->getKey() && $site->status === Business::STATUS_ACTIVE, 403);
            // A new venue operator does not inherit another provider's orders.
            $owned->where('financial_context->operator', 'provider')
                ->where('financial_context->business_id', $site->getKey())
                ->whereIn('venue_id', DB::table('venues')->select('id')->where('business_id', $site->getKey()));
        }

        // Only a reference stamped by CheckoutReference can expand a booking.
        // A missing or noncanonical reference is never a group, even if shared.
        $anchor = (clone $owned)->findOrFail($bookingId, ['id', 'checkout_reference']);
        $reference = $anchor->checkout_reference;
        if (! is_string($reference) || ! preg_match('/^CHK-[0-7][0-9A-HJKMNP-TV-Z]{25}$/D', $reference)) {
            $reference = null;
        }
        if ($reference !== null) {
            $owned->where('checkout_reference', $reference);
        } else {
            $owned->whereKey($bookingId);
        }
        if ($lock) {
            $owned->lockForUpdate();
        }
        $rows = $owned->orderBy('id')->limit(101)->get([
            'id', 'checkout_reference', 'record_purpose', 'program_id', 'status', 'cancelled_at', 'payment_status',
            'date', 'start_time', 'end_time', 'venue_id', 'listing_id', 'currency', 'players',
            'financial_context', 'creation_context',
        ]);
        abort_if($rows->count() > 100 || ! $rows->contains('id', $bookingId)
            || $rows->contains(fn (Booking $booking) => $booking->checkout_reference !== $anchor->checkout_reference),
            409, 'Refresh the booking to review this order.');

        $windows = $excluded = [];
        foreach ($rows as $booking) {
            $window = $this->window($booking);
            if (is_string($window)) {
                $excluded[] = ['booking_id' => $booking->id, 'reason' => $window];
                continue;
            }
            $key = implode('|', $window);
            $windows[$key] ??= $window + ['units' => []];
            // One booking row is one unit. Player quantities are not court counts.
            $windows[$key]['units'][] = [
                'booking_id' => $booking->id,
                'players' => $booking->players,
                'booking_terms_version' => $booking->financial_context['service_terms']['version'] ?? null,
            ];
        }
        ksort($windows);
        $snapshot = [
            'schema' => 1,
            'owner_id' => $ownerId,
            'site_business_id' => $site?->getKey(),
            'checkout_reference' => $reference,
            'windows' => array_values($windows),
            'excluded' => $excluded,
            'policy' => BookingEventPolicy::snapshot(),
        ];

        return ['revision' => hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR))] + $snapshot;
    }

    /** Exclude reservations with uncertain history from the available windows. */
    private function window(Booking $booking): array|string
    {
        if ($booking->status === \BookingStatus::CANCELLED || $booking->cancelled_at
            || $booking->payment_status === \BookingPaymentStatus::CANCELLED) {
            return 'cancelled';
        }
        if ($booking->record_purpose !== BookingPurpose::SALE || $booking->program_id
            || $booking->payment_status === \BookingPaymentStatus::PAYMENT_SKIPPED) {
            return 'not_reservation';
        }
        if ($booking->status !== \BookingStatus::CONFIRMED) {
            return match ($booking->status) {
                \BookingStatus::PENDING => 'pending',
                \BookingStatus::COMPLETED => 'past',
                default => 'needs_review',
            };
        }

        $context = $booking->financial_context;
        if (($booking->getRawOriginal('financial_context') !== null && ! is_array($context))
            || (isset($context['venue_id']) && (int) $context['venue_id'] !== (int) $booking->venue_id)
            || (isset($context['currency']) && $context['currency'] !== $booking->currency)) {
            return 'needs_review';
        }
        $terms = $context['service_terms'] ?? null;
        if ($terms !== null && (! is_array($terms) || ($terms['schema'] ?? null) !== 1
            || ($terms['module'] ?? null) !== 'booking' || ! is_string($terms['version'] ?? null)
            || ! preg_match('/^[a-f0-9]{64}$/D', $terms['version']))) {
            return 'needs_review';
        }
        $legacy = $booking->creation_context['refundable_window'] ?? [];
        $zone = $terms === null && ! isset($legacy['source']) ? ($legacy['timezone'] ?? null) : ($terms['timezone'] ?? null);
        $date = $booking->date;
        $start = $booking->start_time;
        $end = $booking->end_time;
        $time = '/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/D';
        if (! $booking->venue_id || ! $booking->listing_id || ($booking->players !== null && $booking->players < 1)
            || ! preg_match('/^[A-Z]{3}$/D', (string) $booking->currency)
            || ! is_string($zone) || ! isset(self::timezones()[$zone])
            || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', (string) $date, $parts)
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
            || ! preg_match($time, (string) $start) || ! preg_match($time, (string) $end)) {
            return 'needs_review';
        }

        $start = strlen($start) === 5 ? $start.':00' : $start;
        $end = strlen($end) === 5 ? $end.':00' : $end;
        $from = CarbonImmutable::parse("$date $start", $zone);
        $endDate = $end < $start ? $from->addDay()->toDateString() : $date;
        $to = CarbonImmutable::parse("$endDate $end", $zone);
        if ($from->format('Y-m-d H:i:s') !== "$date $start" || $to->format('Y-m-d H:i:s') !== "$endDate $end"
            || $to->lte($from)) {
            return 'needs_review';
        }
        if (! $from->isFuture()) {
            return 'past';
        }

        return [
            'date' => $date,
            'start_time' => $start,
            'end_date' => $endDate,
            'end_time' => $end,
            'timezone' => $zone,
            'venue_id' => $booking->venue_id,
            'listing_id' => $booking->listing_id,
            'currency' => $booking->currency,
        ];
    }

    private static function timezones(): array
    {
        static $zones = null;

        return $zones ??= array_flip(DateTimeZone::listIdentifiers());
    }
}
