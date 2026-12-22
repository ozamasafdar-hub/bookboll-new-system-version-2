<?php

namespace App\Services;

use App\Models\{BookingInvitation, User};
use Illuminate\Support\Facades\DB;

final class BookingInvitations
{
    public function __construct(private readonly BookingInvitationSchedule $schedule) {}

    private function owner(): int
    {
        $this->guard();
        BookingEventSchedules::guardOwner();

        return (int) auth()->id();
    }

    private function guard(): void
    {
        abort_unless(config('booking_events.invitations') === true, 404);
        BookingEventSchedules::guardPreviewWorkspace();
    }

    public function index(array $data): array
    {
        $owner = $this->owner();
        $order = $this->schedule->order($owner, $data);
        $units = $order['units'];
        $links = BookingInvitation::where('owner_id', $owner)
            ->whereIn('anchor_booking_id', array_keys($units))
            ->latest('id')->get()
            ->filter(fn ($link) => ! array_diff($link->bookingIds(), array_keys($units)))
            ->map(fn ($link) => $this->schedule->owner($link, $units))->values();

        return [
            'revision' => $order['revision'],
            'bookings' => $this->schedule->choices($units),
            'links' => $links,
        ];
    }

    public function review(array $data): array
    {
        $owner = $this->owner();
        $order = $this->schedule->order($owner, $data);
        $this->checkRevision($order, $data);
        $plan = $this->schedule->plan($owner, $order, $data);

        return [
            'revision' => $plan['revision'],
            'links' => array_map(fn ($link) => $this->schedule->owner($link, $order['units']), $plan['links']),
        ];
    }

    private function checkRevision(array $current, array $data): void
    {
        abort_unless(hash_equals($current['revision'], $data['revision']), 409, 'Review the updated bookings before continuing.');
    }

    public function create(array $data): array
    {
        $owner = $this->owner();

        return $this->once($owner, 'create', $data, function () use ($owner, $data) {
            $order = $this->schedule->order($owner, $data, true);
            $plan = $this->schedule->plan($owner, $order, $data);
            $this->checkRevision($plan, $data);

            $units = $order['units'];
            $windows = [];
            foreach ($plan['links'] as $link) {
                foreach ($link->schedule as $slot) {
                    $id = $slot['id'];
                    if ($units[$id]['places'] === null) {
                        $windows[$slot['window_key']] ??= [
                            'window_key' => $slot['window_key'], 'owner_id' => $owner,
                            'anchor_booking_id' => $id, 'places' => $link->places,
                        ];
                        $units[$id]['places'] = $link->places;
                    }
                }
            }
            if ($windows) {
                ksort($windows);
                DB::table('booking_invitation_windows')->insert(array_values($windows));
            }
            foreach ($plan['links'] as $link) {
                $link->version = 1;
                $link->paused = false;
                $link->replaceCredential();
                $link->save();
            }

            return [$plan['links'], $units];
        });
    }

    public function manage(int $id, string $action, array $data): array
    {
        $owner = $this->owner();

        return $this->once($owner, "$id/$action", $data, function () use ($owner, $id, $action, $data) {
            $link = BookingInvitation::where('owner_id', $owner)->lockForUpdate()->findOrFail($id);
            $units = $this->schedule->forLink($link, $data['brand_owner'] ?? null, true);
            abort_if(array_diff($link->bookingIds(), array_keys($units)), 404);
            abort_unless($link->version === (int) $data['version'] && $this->schedule->current($link, $units),
                409, 'The link or schedule changed. Review it again.');
            if ($action === 'replace') {
                // Rotate only the credential. Preserve pause state, roster, terms and all assignments.
                $link->replaceCredential();
            } else {
                $link->paused = $action === 'pause';
            }
            if ($link->isDirty()) {
                $link->version++;
                $link->save();
            }

            return [[$link], $units];
        })[0];
    }

    /** Serialize overlapping orders for the same host, including a retry from another tab. */
    private function once(int $owner, string $operation, array $data, \Closure $write): array
    {
        $key = ['owner_id' => $owner, 'retry_key' => strtolower($data['retry_key'])];
        ksort($data);
        $fingerprint = hash('sha256', json_encode([$operation, $data], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($owner, $key, $fingerprint, $data, $write) {
            User::where('status', User::ACTIVE)->lockForUpdate()->findOrFail($owner, ['id']);
            $prior = DB::table('booking_invitation_requests')->where($key)->first();
            if ($prior) {
                abort_unless(hash_equals($prior->fingerprint, $fingerprint), 409, 'This request was already used.');
                $ids = json_decode($prior->invitation_ids, true, flags: JSON_THROW_ON_ERROR);
                $links = BookingInvitation::where('owner_id', $owner)->whereKey($ids)->orderBy('id')->get()->all();
                abort_unless(count($links) === count($ids), 409);
                $order = $this->schedule->order($owner, [
                    'booking_id' => $prior->anchor_booking_id, 'brand_owner' => $data['brand_owner'] ?? null,
                ], true);
                $units = $order['units'];
                foreach ($links as $link) {
                    abort_unless($this->schedule->current($link, $units), 409, 'This schedule changed.');
                }
            } else {
                [$links, $units] = $write();
                DB::table('booking_invitation_requests')->insert($key + [
                    'anchor_booking_id' => $links[0]->anchor_booking_id,
                    'fingerprint' => $fingerprint,
                    'invitation_ids' => json_encode(array_column($links, 'id'), JSON_THROW_ON_ERROR),
                ]);
            }

            return array_map(fn ($link) => $this->schedule->owner($link, $units), $links);
        }, 3);
    }

    public function inspect(mixed $token): ?array
    {
        $this->guard();
        if (! is_string($token) || ! preg_match('/^[a-f0-9]{64}$/D', $token)) {
            return null;
        }
        $link = BookingInvitation::where('token_hash', hash('sha256', $token))->where('paused', false)->first();
        $host = $link ? User::where('status', User::ACTIVE)->find($link->owner_id, ['id', 'name']) : null;
        if (! $host
            || ! $this->schedule->current($link, $this->schedule->forLink($link))) {
            return null;
        }

        return $this->schedule->recipient($link, $host->name);
    }
}
