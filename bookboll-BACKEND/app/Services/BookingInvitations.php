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

    public function free(array $data): array
    {
        $owner = $this->owner();
        $id = (int) $data['booking_id'];

        return DB::transaction(function () use ($owner, $id, $data) {
            User::where('status', User::ACTIVE)->lockForUpdate()->findOrFail($owner, ['id']);
            $link = BookingInvitation::where('anchor_booking_id', $id)->lockForUpdate()->first();
            $units = $this->schedule->booking($owner, $id, $data['brand_owner'] ?? null);
            $unit = $units[$id];
            abort_if($unit['reason'], 409, 'This booking is not available for invitations.');
            if ($link) {
                abort_unless($link->owner_id === $owner && $this->schedule->current($link, $units),
                    409, 'The booking has changed.');
            } else {
                $link = new BookingInvitation;
                $link->owner_id = $owner;
                $link->anchor_booking_id = $id;
                $link->schedule = [\Illuminate\Support\Arr::except($unit, ['reason'])];
                $link->policy_version = \App\Support\BookingEventPolicy::VERSION;
                $link->version = 1;
                $link->claimed = 0;
                $link->paused = false;
                $link->replaceCredential();
                $link->save();
            }
            if (isset($data['paid_places'])) {
                // Only a private, owner-visible draft. No publication, inventory or money.
                $link->paid_places = (int) $data['paid_places'];
                $link->save();
            }

            return $this->schedule->owner($link, $units);
        }, 3);
    }

    public function join(string $token): array
    {
        $guest = $this->owner();

        return DB::transaction(function () use ($guest, $token) {
            $link = BookingInvitation::where('token_hash', hash('sha256', $token))
                ->where('paused', false)->lockForUpdate()->firstOrFail();
            abort_if($guest === $link->owner_id, 409, 'You already own this booking.');
            $host = User::where('status', User::ACTIVE)->findOrFail($link->owner_id, ['id', 'name']);
            abort_unless($this->schedule->current($link, $this->schedule->forLink($link, null, true)), 404);
            $identity = ['invitation_id' => $link->id, 'user_id' => $guest];
            if (!DB::table('booking_invitation_guests')->where($identity)->exists()) {
                DB::table('booking_invitation_guests')->insert($identity + ['joined_at' => now()]);
                $link->increment('claimed');
            }

            return $this->schedule->recipient($link, $host->name);
        }, 3);
    }

    public function joined(): array
    {
        $guest = $this->owner();
        $links = BookingInvitation::whereIn('id', DB::table('booking_invitation_guests')
            ->select('invitation_id')->where('user_id', $guest))->get();
        $hosts = User::where('status', User::ACTIVE)->whereIn('id', $links->pluck('owner_id'))->pluck('name', 'id');

        // Pausing or rotating a URL does not revoke existing participation.
        return $links->filter(fn ($link) => $hosts->has($link->owner_id)
            && $this->schedule->current($link, $this->schedule->forLink($link, existingGuest: true)))
            ->map(fn ($link) => $this->schedule->recipient($link, $hosts[$link->owner_id]))
            ->sortBy('windows.0.date')->values()->all();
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

            return [$link, $units];
        });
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
                $link = BookingInvitation::where('owner_id', $owner)->findOrFail($prior->invitation_id);
                $units = $this->schedule->forLink($link, $data['brand_owner'] ?? null, true);
                abort_unless($this->schedule->current($link, $units), 409, 'This schedule changed.');
            } else {
                [$link, $units] = $write();
                DB::table('booking_invitation_requests')->insert($key + [
                    'invitation_id' => $link->id, 'fingerprint' => $fingerprint,
                ]);
            }

            return $this->schedule->owner($link, $units);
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
