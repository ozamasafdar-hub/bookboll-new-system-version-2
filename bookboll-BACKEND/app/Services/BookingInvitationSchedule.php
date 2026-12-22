<?php

namespace App\Services;

use App\Models\{Booking, BookingInvitation};
use App\Support\CheckoutReference;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;

final class BookingInvitationSchedule
{
    public function __construct(private readonly BookingEventSchedules $schedules) {}

    /** Ownership and checkout membership come from the reservation snapshots.
     * Old purchases retain their original per-booking links. */
    public function selection(int $owner, array $data, bool $existingGuest = false): array
    {
        $id = (int) $data['booking_id'];
        $owned = CustomerBookingOrder::owned($owner, $data['brand_owner'] ?? null);
        $booking = (clone $owned)->findOrFail($id, ['id', 'creation_context']);
        $size = (int) ($booking->creation_context['game_size'] ?? 0);
        if ($size) {
            [$reference, $rows] = CheckoutReference::resolve($owned, $id, true);
            abort_unless($reference && count($rows) === $size && $rows->every(
                fn ($row) => (int) ($row->creation_context['game_size'] ?? 0) === $size
            ), 409, 'The booking has changed.');
        } else {
            $rows = $owned->whereKey($id)->lockForUpdate()->get();
            abort_if($rows->isEmpty(), 404);
        }
        $units = $this->units($rows, true, $existingGuest);
        $first = reset($units);
        foreach ($units as $unit) {
            abort_if($unit['reason'] || $unit['date'] !== $first['date'] || $unit['timezone'] !== $first['timezone']
                || $unit['venue']['id'] !== $first['venue']['id'] || $unit['currency'] !== $first['currency'],
                409, 'All bookings in this game must be available on the same day.');
        }
        // Use a stable anchor regardless of which reference the owner opened.
        $anchor = min(array_keys($units));
        $link = BookingInvitation::where('anchor_booking_id', $anchor)->lockForUpdate()->first();
        if ($link) {
            abort_unless($link->owner_id === $owner && $link->bookingIds() === array_keys($units)
                && $this->current($link, $units), 409, 'The booking has changed.');
        }

        return [$units, $link];
    }

    /** Load a participant's visits together, rechecking each link's original booker. */
    public function joinedUnits(Collection $links): array
    {
        $owners = $links->flatMap(fn ($link) => array_map(fn ($id) => [$id, $link->owner_id], $link->bookingIds()))
            ->mapWithKeys(fn ($pair) => [$pair[0] => $pair[1]]);
        $bookings = Booking::whereKey($owners->keys()->all())->get()
            ->filter(fn ($booking) => $owners[$booking->id] === (int) $booking->user_id);

        return $this->units($bookings, false, true);
    }

    /** Re-open exactly the saved units. New reservations never change an existing offer. */
    public function forLink(BookingInvitation $link, mixed $brandOwner = null, bool $lock = false, bool $existingGuest = false): array
    {
        $query = CustomerBookingOrder::owned($link->owner_id, $brandOwner)
            ->whereKey($link->bookingIds())->orderBy('id');
        if ($lock) {
            $query->lockForUpdate();
        }

        return $this->units($query->get(), $lock, $existingGuest);
    }

    private function units(Collection $rows, bool $lock, bool $existingGuest = false): array
    {
        $rows->load([
            'venue:id,name,business_id',
            'listing:id,name,venue_id',
            'payments' => function ($query) use ($lock) {
                $query->select('booking_id', 'type', 'status')->where('type', \PaymentType::DEPOSIT)->orderBy('id');
                if ($lock) {
                    $query->lockForUpdate();
                }
            },
            'history' => fn ($query) => $query->select('booking_id')->where('action', 'user_changed'),
        ]);

        $units = [];
        foreach ($rows->sortBy([['date'], ['start_time'], ['end_time'], ['id']]) as $row) {
            $slot = $this->slot($row, $existingGuest);
            $reason = is_string($slot) ? $slot : null;
            $units[$row->id] = [
                ...(!empty($row->creation_context['game_size']) ? ['checkout' => $row->checkout_reference, 'game_size' => $row->creation_context['game_size']] : []),
                'id' => $row->id,
                'booking_id' => $row->booking_id,
                'date' => $row->date,
                'start_time' => $row->start_time,
                'end_time' => $row->end_time,
                'end_date' => $reason ? $row->date : $slot['end_date'],
                'timezone' => $reason ? null : $slot['timezone'],
                'venue' => $row->venue?->only('id', 'name'),
                'listing' => $row->listing?->only('id', 'name'),
                'reason' => $reason,
                'currency' => $row->currency,
                'terms' => $row->financial_context['service_terms']['version'] ?? null,
            ];
        }

        return $units;
    }

    private function slot(Booking $row, bool $existingGuest): array|string
    {
        if (! $row->venue || ! $row->listing || $row->listing->venue_id != $row->venue_id) {
            return 'needs_review';
        }
        $business = $row->financial_context['business_id'] ?? null;
        if ($row->history->isNotEmpty() || ($business && $business != $row->venue->business_id)) {
            return 'transferred';
        }
        if ($row->payment_method === 'payment_skipped') {
            return 'not_reservation';
        }

        $window = $this->schedules->window($row, includePaidDeposits: true, existingGuest: $existingGuest);
        // An end boundary at midnight occupies only the selected day.
        if (is_array($window) && $window['date'] !== $window['end_date'] && $window['end_time'] !== '00:00:00') {
            return 'overnight';
        }

        return $window;
    }

    public function current(BookingInvitation $link, array $units): bool
    {
        if (! $link->schedule || min($link->bookingIds()) !== $link->anchor_booking_id
            || count($link->schedule) !== (int) ($link->schedule[0]['game_size'] ?? 1)) {
            return false;
        }
        foreach ($link->schedule as $original) {
            $unit = $units[$original['id']] ?? null;
            // Native JSON columns may reorder object keys on storage.
            if (! $unit || $unit['reason']
                || Arr::sortRecursive(Arr::except($unit, ['reason'])) !== Arr::sortRecursive($original)) {
                return false;
            }
        }

        return true;
    }

    public function windows(array $slots): array
    {
        $windows = [];
        foreach ($slots as $slot) {
            $key = implode('|', [$slot['date'], $slot['start_time'], $slot['end_time'], $slot['timezone'],
                $slot['venue']['id'], $slot['listing']['id']]);
            $windows[$key] ??= Arr::only($slot, ['date', 'start_time', 'end_date', 'end_time', 'timezone']) + [
                'venue' => $slot['venue']['name'],
                'listing' => $slot['listing']['name'],
                'units' => 0,
            ];
            $windows[$key]['units']++;
        }

        return array_values($windows);
    }

    /** Shared public allowlist for host review and anonymous inspection. */
    public function recipient(BookingInvitation $link, ?string $hostName): array
    {
        // Use the same first name in review and on the guest ticket. Never show contact details.
        $first = preg_split('/\s+/u', trim((string) $hostName), 2)[0] ?? '';
        $host = preg_match("/^[\p{L}\p{M}'’.-]{1,48}$/u", $first) ? $first : null;

        return ['host' => $host, 'approval' => 'automatic', 'windows' => $this->windows($link->schedule)];
    }

    public function owner(BookingInvitation $link, array $units): array
    {
        $result = $this->recipient($link, auth()->user()->name) + [
            'booking_ids' => $link->bookingIds(),
            'paid_places' => $link->paid_places,
            'claimed' => $link->claimed,
            'status' => 'active',
        ];
        if ($link->exists) {
            $result['id'] = $link->id;
            $result['version'] = $link->version;
            $result['status'] = ! $this->current($link, $units) ? 'unavailable' : ($link->paused ? 'paused' : 'active');
            $result['token'] = $result['status'] === 'active' ? $link->token : null;
        }

        return $result;
    }
}
