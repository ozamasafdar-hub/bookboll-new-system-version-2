<?php

namespace App\Services;

use App\Models\{GameJoinRequest, HostedGame, User};
use App\Notifications\HostedEvents\{EventJoinConfirmedNotification, EventJoinDeclinedNotification, EventRequestReceivedNotification};
use Illuminate\Support\Facades\DB;

final class GamePlayerLinks
{
    public function __construct(private EventJoinPaymentService $spots) {}

    // Only the host receives the reusable credential. Public game data contains no secret.
    private function token(HostedGame $game): string
    {
        $key = (string) config('app.key');
        abort_if($key === '', 503, 'Invitations are unavailable.');
        return hash_hmac('sha256', "private-player:{$game->uuid}:{$game->host_customer_id}:{$game->player_link_version}", $key);
    }

    private function checkEvent(HostedGame $game): void
    {
        abort_unless($game->published_at && $game->status === 'open' && $game->moderation_status !== 'removed'
            && EventJoinPaymentService::uses($game) && $game->game_type !== 'tournament'
            && !($game->payment_policy['manual_only'] ?? false), 422, 'This event is unavailable for private invitations.');
    }

    public function settings(User $host, string $uuid, array $options = [])
    {
        return DB::transaction(function () use ($host, $uuid, $options) {
            $game = HostedGame::where('uuid', $uuid)->lockForUpdate()->firstOrFail();
            abort_unless($host->uuid === $game->host_customer_id, 403, 'Only the host can manage invitations.');
            $this->checkEvent($game);
            if ($options['reset'] ?? false) $game->player_link_version++;
            if (isset($options['auto_approve'])) $game->player_link_auto_approve = (bool) $options['auto_approve'];
            if ($game->isDirty()) $game->save();

            return sendSuccess('Invitation links', [
                'token' => $this->token($game), 'auto_approve' => (bool) $game->player_link_auto_approve,
                'host' => $host->name, 'title' => $game->title ?: $game->sport,
                'paid' => ($game->payment_policy['online_minor'] ?? 0) > 0,
            ], 200, false)->header('Cache-Control', 'private, no-store');
        });
    }

    private function verify(HostedGame $game, string $token): void
    {
        abort_unless(hash_equals($this->token($game), $token), 404, 'This private link is invalid or has been replaced.');
        $this->checkEvent($game);
    }

    public function preview(string $uuid, string $token)
    {
        $game = HostedGame::where('uuid', $uuid)->firstOrFail();
        $this->verify($game, $token);
        return sendSuccess('Private invitation', [
            'auto_approve' => (bool) $game->player_link_auto_approve,
            'full' => $this->spots->occupied($game) >= $game->max_players,
        ]);
    }

    private function checkRoom(HostedGame $game, User $user): void
    {
        $this->checkEvent($game);
        $this->spots->assertJoinable($game, $user);
        abort_if($this->spots->occupied($game) >= $game->max_players, 409, 'All spots are taken or held for payment.');
    }

    public function join(User $user, string $uuid, string $token, bool $expectedAuto)
    {
        $row = DB::transaction(function () use ($user, $uuid, $token, $expectedAuto) {
            $game = HostedGame::where('uuid', $uuid)->lockForUpdate()->firstOrFail();
            $this->verify($game, $token);
            $previous = GameJoinRequest::where('game_id', $game->id)->where('joiner_customer_id', $user->uuid)
                ->latest('id')->lockForUpdate()->first();
            if ($previous && !in_array($previous->status, ['cancelled', 'rejected'], true)) {
                abort_unless(($previous->payment_snapshot['source'] ?? null) === 'player_link', 409,
                    'You already have a place or request for this event.');
                return $previous;
            }
            abort_if(GameJoinRequest::where('game_id', $game->id)->where('joiner_customer_id', $user->uuid)
                ->where('status', 'rejected')->where('payment_snapshot->link_version', $game->player_link_version)->exists(),
                403, 'The host declined this invitation. Contact the host for a new link.');
            $auto = (bool) $game->player_link_auto_approve;
            abort_if($auto !== $expectedAuto, 409, 'The host changed the approval setting. Refresh your invitation.');
            $this->checkRoom($game, $user);

            $row = GameJoinRequest::create([
                'game_id' => $game->id, 'joiner_customer_id' => $user->uuid, 'joiner_name' => $user->name,
                'host_added' => true, 'invitation_claimed_at' => now(),
                'status' => $auto ? 'accepted' : 'pending', 'payment_status' => 'not_required',
                'payment_snapshot' => [
                    'source' => 'player_link', 'link_version' => (int) $game->player_link_version,
                    'currency' => $game->currency, 'onlineDue' => 0, 'arrivalDue' => 0, 'platformFee' => 0, 'hostCredit' => 0,
                ],
            ]);
            DB::afterCommit(function () use ($game, $user, $auto) {
                try {
                    User::where('uuid', $game->host_customer_id)->first()?->notify(new EventRequestReceivedNotification($game, $user->name, $auto));
                    if ($auto) $user->notify(new EventJoinConfirmedNotification($game, 'instant', true));
                } catch (\Throwable $error) { report($error); }
            });
            return $row;
        });

        return sendSuccess('Private invitation', ['request' => app(CustomerGameService::class)->mapRequest($row)]);
    }

    public function decide(User $host, GameJoinRequest $request, string $status)
    {
        return DB::transaction(function () use ($host, $request, $status) {
            $game = HostedGame::whereKey($request->game_id)->lockForUpdate()->firstOrFail();
            abort_unless($host->uuid === $game->host_customer_id, 403, 'Only the host can decide this.');
            $this->checkEvent($game);
            $row = GameJoinRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
            $confirmed = $row->status === 'accepted';
            abort_unless($row->host_added && !$row->payment_id && $row->payment_status === 'not_required'
                && ($row->payment_snapshot['source'] ?? null) === 'player_link'
                && ($row->status === 'pending' || ($confirmed && $status === 'rejected'))
                && in_array($status, ['accepted', 'rejected'], true), 409, 'This invitation is no longer pending.');
            $user = User::where('uuid', $row->joiner_customer_id)->first();
            if ($status === 'accepted') {
                abort_unless($user, 409, 'This player is unavailable.');
                $this->checkRoom($game, $user);
            }
            $row->update(['status' => $status]);
            DB::afterCommit(function () use ($game, $user, $confirmed, $status) {
                if ($confirmed) $this->spots->promoteWaitlist($game->id);
                try {
                    $user?->notify($status === 'accepted'
                        ? new EventJoinConfirmedNotification($game, 'accepted', true)
                        : new EventJoinDeclinedNotification($game, $confirmed));
                } catch (\Throwable $error) { report($error); }
            });
            return sendSuccess('Invitation updated', ['request' => app(CustomerGameService::class)->mapRequest($row)]);
        });
    }
}
