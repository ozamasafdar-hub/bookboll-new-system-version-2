<?php

namespace App\Services;

use App\Models\{Booking, BookingInvitation};
use App\Support\{BookingEventPolicy, CheckoutReference};
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/** The checkout is a picker. Only selected units are saved on each invitation. */
final class BookingInvitationSchedule
{
    public function __construct(private readonly BookingEventSchedules $schedules) {}

    public function order(int $owner, array $data, bool $lock = false): array
    {
        [$reference, $rows] = CheckoutReference::resolve(
            CustomerBookingOrder::owned($owner, $data['brand_owner'] ?? null), $data['booking_id'], $lock
        );
        $units = $this->units($owner, $rows, $lock);
        $revision = $this->revision([$owner, $data['brand_owner'] ?? null, $reference, $units]);

        return compact('revision', 'units');
    }

    /** Re-open exactly the saved units. New reservations never change an existing offer. */
    public function forLink(BookingInvitation $link, mixed $brandOwner = null, bool $lock = false): array
    {
        $query = CustomerBookingOrder::owned($link->owner_id, $brandOwner)
            ->whereKey($link->bookingIds())->orderBy('id');
        if ($lock) {
            $query->lockForUpdate();
        }

        return $this->units($link->owner_id, $query->get(), $lock);
    }

    private function units(int $owner, Collection $rows, bool $lock): array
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
            $slot = $this->slot($row);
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
                'window_key' => $reason ? null : hash('sha256', json_encode([$owner, Arr::except($slot, 'currency')], JSON_THROW_ON_ERROR)),
                'currency' => $row->currency,
                'terms' => $row->financial_context['service_terms']['version'] ?? null,
            ];
        }

        $limits = DB::table('booking_invitation_windows')->where('owner_id', $owner)
            ->whereIn('window_key', array_unique(array_filter(array_column($units, 'window_key'))))
            ->orderBy('window_key');
        if ($lock) {
            $limits->lockForUpdate();
        }
        $saved = $limits->get()->keyBy('window_key');
        foreach ($units as $id => $unit) {
            $limit = $saved->get($unit['window_key']);
            $units[$id]['places'] = $limit ? (int) $limit->places : null;
            $units[$id]['claimed'] = (int) ($limit->claimed ?? 0);
        }

        return $units;
    }

    private function slot(Booking $row): array|string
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

        return $this->schedules->window($row, includePaidDeposits: true);
    }

    public function choices(array $units): array
    {
        return array_values(array_map(fn ($unit) => Arr::except($unit, ['window_key', 'currency', 'terms']), $units));
    }

    /** Bind a review to both the owner and the exact server-resolved selection. */
    private function revision(array $details): string
    {
        $payload = json_encode([BookingEventPolicy::VERSION, $details], JSON_THROW_ON_ERROR);

        return hash_hmac('sha256', $payload, config('app.key'));
    }

    public function plan(int $owner, array $order, array $data): array
    {
        $selected = array_intersect_key($order['units'], array_flip(array_map('intval', $data['booking_ids'])));
        abort_unless(count($selected) === count($data['booking_ids']), 409, 'Review your bookings again.');
        $groups = [];
        foreach ($selected as $id => $unit) {
            abort_if($unit['reason'], 409, 'A selected booking is unavailable. Review your selection.');
            abort_if($unit['places'] !== null && $unit['places'] !== (int) $data['places'],
                409, 'Use the number of places already saved for this time.');
            $key = match ($data['grouping']) {
                'date' => $unit['date'],
                'booking' => $id,
                'together' => 'all',
            };
            $groups[$key][] = Arr::except($unit, ['places', 'claimed', 'reason']);
        }

        $links = [];
        foreach ($groups as $key => $schedule) {
            $link = new BookingInvitation;
            $link->owner_id = $owner;
            $link->anchor_booking_id = $schedule[0]['id'];
            $link->schedule = $schedule;
            $suffix = $data['grouping'] === 'date' ? $key : (count($links) + 1).'/'.count($groups);
            $link->label = $data['label'].(count($groups) > 1 ? ' · '.$suffix : '');
            $link->approval = $data['approval'];
            $link->places = (int) $data['places'];
            $link->policy_version = BookingEventPolicy::VERSION;
            $links[] = $link;
        }
        $revision = $this->revision([$order['revision'], $data['grouping'], $data['label'], $data['approval'],
            (int) $data['places'], array_keys($selected)]);

        return compact('revision', 'links');
    }

    public function current(BookingInvitation $link, array $units): bool
    {
        foreach ($link->schedule as $original) {
            $unit = $units[$original['id']] ?? null;
            // Native JSON columns may reorder object keys on storage.
            if (! $unit || $unit['reason'] || $unit['places'] !== $link->places
                || Arr::sortRecursive(Arr::except($unit, ['places', 'claimed', 'reason'])) !== Arr::sortRecursive($original)) {
                return false;
            }
        }

        return true;
    }

    /** Shared public allowlist for host review and anonymous inspection. */
    public function recipient(BookingInvitation $link, ?string $hostName): array
    {
        $windows = [];
        foreach ($link->schedule as $slot) {
            $key = $slot['window_key'];
            $windows[$key] ??= Arr::only($slot, ['date', 'start_time', 'end_date', 'end_time', 'timezone']) + [
                'venue' => $slot['venue']['name'],
                'listing' => $slot['listing']['name'],
                'units' => 0,
            ];
            $windows[$key]['units']++;
        }

        // Use the same first name in review and on the guest ticket. Never show contact details.
        $first = preg_split('/\s+/u', trim((string) $hostName), 2)[0] ?? '';
        $host = preg_match("/^[\p{L}\p{M}'’.-]{1,48}$/u", $first) ? $first : null;

        return ['host' => $host, 'approval' => $link->approval, 'windows' => array_values($windows)];
    }

    public function owner(BookingInvitation $link, array $units): array
    {
        $ids = $link->bookingIds();
        $claimed = max(array_map(fn ($id) => $units[$id]['claimed'] ?? 0, $ids));
        $result = $this->recipient($link, auth()->user()->name) + [
            'booking_ids' => $ids,
            'label' => $link->label,
            'places' => $link->places,
            'claimed' => $claimed,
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
