<?php

namespace App\Services;

use App\Models\{Booking, BookingInvitation};
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;

final class BookingInvitationSchedule
{
    public function __construct(private readonly BookingEventSchedules $schedules) {}

    public function booking(int $owner, int $id, mixed $brandOwner, bool $existingGuest = false): array
    {
        $rows = CustomerBookingOrder::owned($owner, $brandOwner)->whereKey($id)->lockForUpdate()->get();
        abort_if($rows->isEmpty(), 404);

        return $this->units($rows, true, $existingGuest);
    }

    /** Load a participant's visits together, rechecking each link's original booker. */
    public function joinedUnits(Collection $links): array
    {
        $owners = $links->pluck('owner_id', 'anchor_booking_id');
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
        if ($link->bookingIds() !== [$link->anchor_booking_id]) {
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
