<?php

namespace App\Services;

use App\Models\{BookingInvitation, User, Venue};
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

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
                abort_if((int) $data['paid_places'] < app(InvitationRehearsals::class)->occupied($link),
                    409, 'Keep enough places for paid players and pending checkouts.');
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
            abort_unless($this->schedule->current($link, $this->schedule->forLink($link, null, true)), 404);

            return $this->admitLocked($link, $guest, 'free');
        }, 3);
    }

    /** Called only after locking the invitation and rechecking the reservation.
     * Paid confirmation belongs to the verified rehearsal transaction.
     */
    public function admitLocked(BookingInvitation $link, int $guestId, string $admission): array
    {
        abort_unless(DB::transactionLevel() && in_array($admission, ['free', 'paid'], true), 409);
        abort_if($guestId === $link->owner_id, 409);
        $host = User::where('status', User::ACTIVE)->findOrFail($link->owner_id, ['id', 'name']);
        User::where('status', User::ACTIVE)->lockForUpdate()->findOrFail($guestId, ['id']);
        $identity = ['invitation_id' => $link->id, 'user_id' => $guestId];
        $guest = DB::table('booking_invitation_guests')->where($identity)->lockForUpdate()->first();

        if ($guest && ! $guest->left_at) {
            abort_unless($guest->admission === $admission, 409, 'You already have a place.');
        } else {
            $visit = [
                'visit_id' => (string) Str::uuid(),
                'joined_at' => now(),
                'left_at' => null,
                'admission' => $admission,
            ];
            DB::table('booking_invitation_guests')->updateOrInsert($identity, $visit);
            $guest = (object) $visit;
            // This counter appears in the private link options. Paid seats have separate inventory.
            if ($admission === 'free') {
                $link->increment('claimed');
            }
        }

        return $this->visit($link, $host->name, $guest, $this->directions([$link->schedule[0]['venue']['id']]));
    }

    public function leave(string $visitId): array
    {
        $guest = $this->owner();

        return DB::transaction(function () use ($guest, $visitId) {
            $mine = DB::table('booking_invitation_guests')->where('visit_id', $visitId)->where('user_id', $guest);
            $link = BookingInvitation::lockForUpdate()->findOrFail((clone $mine)->value('invitation_id'));
            // Lock in the same order as admission. An old leave request cannot affect a later rejoin.
            $visit = (clone $mine)->lockForUpdate()->first();
            abort_unless($visit, 404);
            abort_unless($visit->admission === 'free', 409, 'Paid places are protected.');
            if (! $visit->left_at) {
                abort_unless($this->schedule->current($link, $this->schedule->forLink($link, null, true)),
                    409, 'This visit is no longer open.');
                $mine->update(['left_at' => now()]);
                if ($link->claimed > 0) {
                    $link->decrement('claimed');
                }
            }

            return ['left' => true];
        }, 3);
    }

    /** Only the original booker can see names. The link is never created or returned by this read. */
    public function roster(array $data): array
    {
        $owner = $this->owner();
        $id = (int) $data['booking_id'];

        return DB::transaction(function () use ($owner, $id, $data) {
            $link = BookingInvitation::where('anchor_booking_id', $id)->lockForUpdate()->first();
            // Existing participants remain visible at the venue after new invitations close.
            $units = $this->schedule->booking($owner, $id, $data['brand_owner'] ?? null, existingGuest: true);
            abort_if($units[$id]['reason'] || ($link && ($link->owner_id !== $owner
                || ! $this->schedule->current($link, $units))), 409, 'This booking has changed.');

            $players = [];
            $counts = ['free' => 0, 'paid' => 0, 'total' => 0];
            if ($link) {
                $guests = DB::table('booking_invitation_guests as g')
                    ->join('users as u', 'u.id', '=', 'g.user_id')
                    ->where('g.invitation_id', $link->id)->whereNull('g.left_at')
                    ->where('u.status', User::ACTIVE)->whereIn('g.admission', ['free', 'paid'])
                    ->orderBy('g.joined_at')->orderBy('g.user_id')->get(['u.name', 'g.admission', 'g.joined_at']);
                foreach ($guests as $guest) {
                    $name = trim((string) $guest->name);
                    $players[] = [
                        'name' => preg_match("/^(?=.*\p{L})[\p{L}\p{M}\p{N} '’.-]{1,120}$/u", $name)
                            && preg_match_all('/\p{N}/u', $name) <= 4 ? $name : '',
                        'admission' => $guest->admission,
                        'joined_at' => CarbonImmutable::parse($guest->joined_at)->toISOString(),
                    ];
                    $counts[$guest->admission]++;
                    $counts['total']++;
                }
            }

            return ['players' => $players, 'counts' => $counts, 'windows' => $this->schedule->windows($units)];
        }, 3);
    }

    private function directions(array $venueIds): array
    {
        return Venue::whereKey(array_unique($venueIds))->get(['id', 'latitude', 'longitude'])
            ->mapWithKeys(fn (Venue $venue) => [$venue->id => $venue->directionsUrl()])->all();
    }

    private function visit(BookingInvitation $link, ?string $host, object $guest, array $directions): array
    {
        $slot = $link->schedule[0];

        return $this->schedule->recipient($link, $host) + [
            'visit_id' => $guest->visit_id,
            'admission' => $guest->admission,
            'can_leave' => $guest->admission === 'free'
                && CarbonImmutable::parse($slot['date'].' '.$slot['start_time'], $slot['timezone'])->isFuture(),
            'directions_url' => $directions[$slot['venue']['id']] ?? null,
        ];
    }

    public function joined(): array
    {
        $guest = $this->owner();
        $visits = DB::table('booking_invitation_guests')->where('user_id', $guest)->whereNull('left_at')
            ->get()->keyBy('invitation_id');
        if ($visits->isEmpty()) {
            return [];
        }

        $links = BookingInvitation::whereKey($visits->keys()->all())->get();
        $hosts = User::where('status', User::ACTIVE)->whereIn('id', $links->pluck('owner_id'))->pluck('name', 'id');
        $units = $this->schedule->joinedUnits($links);
        $directions = $this->directions(array_column(array_column($units, 'venue'), 'id'));

        // Pausing or rotating a URL does not revoke existing participation.
        return $links->filter(fn ($link) => $hosts->has($link->owner_id) && $this->schedule->current($link, $units))
            ->map(fn ($link) => $this->visit($link, $hosts[$link->owner_id], $visits[$link->id], $directions))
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

        return is_string($token) && preg_match('/^[a-f0-9]{64}$/D', $token)
            ? $this->resolve($token, null) : null;
    }

    /** Authentication can change on the trip to sign-in. Inspect the actual returning account. */
    public function status(string $token): array
    {
        return $this->resolve($token, $this->owner());
    }

    private function resolve(string $token, ?int $viewer): array
    {
        $link = BookingInvitation::where('token_hash', hash('sha256', $token))->first();
        $host = $link ? User::where('status', User::ACTIVE)->find($link->owner_id, ['id', 'name']) : null;
        if (! $host) {
            return ['status' => 'unavailable'];
        }

        $guest = $viewer ? DB::table('booking_invitation_guests')->where('invitation_id', $link->id)
            ->where('user_id', $viewer)->whereNull('left_at')->first() : null;
        $units = $this->schedule->forLink($link, existingGuest: (bool) $guest);
        if (! $this->schedule->current($link, $units)) {
            return ['status' => ($units[$link->anchor_booking_id]['reason'] ?? null) === 'past'
                ? 'expired' : 'unavailable'];
        }

        if ($guest) {
            $directions = $this->directions([$link->schedule[0]['venue']['id']]);
            return ['status' => 'joined'] + $this->visit($link, $host->name, $guest, $directions);
        }
        if ($link->paused) {
            return ['status' => 'paused'];
        }

        $result = $this->schedule->recipient($link, $host->name);
        if ($viewer) {
            $result['status'] = $viewer === $link->owner_id ? 'owner' : 'open';
        }

        return $result;
    }
}
