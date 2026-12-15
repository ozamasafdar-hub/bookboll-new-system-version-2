<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\GameJoinRequest;
use App\Models\HostedGame;
use App\Models\User;
use App\Support\AccountAdministration;
use App\Support\EventAccessScope;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

final class EventCancellation
{
    public function __construct(private CustomerBookingCancellation $venues) {}

    private function event(User $actor, string $id, bool $lock = false): HostedGame
    {
        abort_unless(AccountAdministration::isSuperAdmin($actor), 403);
        $query = EventAccessScope::apply(HostedGame::query(), $actor);
        $game = ($lock ? $query->lockForUpdate() : $query)->findOrFail($id);
        abort_if((int)$game->payment_model_version !== 2 || $game->moderation_status === 'removed'
            || $game->status === 'cancelled', 409, 'This event is no longer available for cancellation.');
        return $game;
    }

    private function venue(HostedGame $game): array
    {
        $booking = $game->booking_id && $game->listing_id && $game->host_customer_id
            ? Booking::whereKey($game->booking_id)->where('listing_id', $game->listing_id)
                ->whereHas('user', fn ($q) => $q->where('uuid', $game->host_customer_id))->first()
            : null;
        if (!$booking) return [null, ['blocked' => 'No matching venue booking for this host.']];
        if (!in_array($booking->status, ['confirmed','pending'], true)) {
            return [$booking, ['blocked' => 'This venue booking is no longer active.']];
        }
        return [$booking, $this->venues->eventDecision($booking)];
    }

    public function players(HostedGame $game, bool $lock = false): array
    {
        $query = GameJoinRequest::where('game_id', $game->id)->orderBy('id')
            ->with(['payment' => function ($q) use ($lock) { if ($lock) $q->lockForUpdate(); }]);
        $requests = ($lock ? $query->lockForUpdate() : $query)->get();
        $rows = $facts = [];
        $excluded = 0;
        foreach ($requests as $request) {
            $payment = $request->payment;
            $facts[] = [$request->id, $request->status, $request->payment_status, $request->refund_state,
                $request->payment_id, $payment?->status, $payment?->payment_refund_id, $payment?->amount];
            if ($request->refund_state === 'non_refundable' || $payment?->status !== 'paid'
                || $payment->payment_refund_id || $request->payment_status === 'refunded') {
                $excluded++;
                continue;
            }
            $currency = $payment->currency;
            $snapshot = $request->payment_snapshot ?? [];
            $paid = Money::toMinor($payment->amount, $currency);
            $mixed = !empty($payment->financial_context['booking_credit_tender_id']);
            $total = $mixed ? (int)($snapshot['online_minor'] ?? $paid) : $paid;
            $rows[] = [
                'name' => $request->joiner_name ?: 'Player #'.$request->id,
                'currency' => $currency, 'refund_minor' => $total,
                'restored_minor' => $payment->method === 'account_credit' ? $total : max(0, $total - $paid),
                'arrival_minor' => (int)($snapshot['arrival_due_minor'] ?? 0),
                'earnings_minor' => (int)($snapshot['host_credit_minor'] ?? 0),
            ];
        }
        return ['rows' => $rows, 'excluded' => $excluded, 'revision' => hash('sha256', json_encode($facts))];
    }

    private function signature(HostedGame $game, array $players, ?string $venueDecision): string
    {
        return hash_hmac('sha256', json_encode([$game->id, $game->uuid, $game->title, $game->status,
            $game->moderation_status, $game->host_customer_id, $game->listing_id, $game->booking_id,
            $players, $venueDecision], JSON_THROW_ON_ERROR), config('app.key'));
    }

    public function preview(User $actor, string $id): array
    {
        $game = $this->event($actor, $id);
        $players = $this->players($game);
        [$booking, $decision] = $this->venue($game);
        return [
            'title' => $game->title, 'players' => $players['rows'], 'excluded' => $players['excluded'],
            'booking' => ['reference' => $booking?->booking_id, 'status' => $booking?->status,
                'venue' => $booking?->venue?->name] + array_intersect_key($decision, array_flip([
                    'blocked', 'currency', 'early', 'refund_minor', 'booking_credit_refund_minor', 'deposit_paid', 'deposit_amount',
                ])),
            'fingerprints' => [
                'event' => $this->signature($game, $players, null),
                'event_and_booking' => $decision['blocked'] ? null : $this->signature($game, $players, $decision['fingerprint']),
            ],
        ];
    }

    public function confirm(User $actor, string $id, array $input): HostedGame
    {
        $game = $this->event($actor, $id);
        $both = $input['scope'] === 'event_and_booking';
        [$booking, $decision] = $both ? $this->venue($game) : [null, null];
        if ($both && $decision['blocked']) abort(409, $decision['blocked']);

        $close = function (?Booking $locked = null) use ($actor, $id, $input, $decision, $booking) {
            $current = $this->event($actor, $id, true);
            if ($locked) {
                abort_unless((int)$current->booking_id === (int)$locked->id &&
                    (int)$locked->listing_id === (int)$current->listing_id &&
                    (int)$locked->user_id === (int)$booking->user_id &&
                    $locked->user->uuid === $current->host_customer_id, 409, 'Venue booking changed.');
            }
            $signature = $this->signature($current, $this->players($current, true), $decision['fingerprint'] ?? null);
            abort_unless(hash_equals($signature, $input['fingerprint']), 409, 'Refund details changed. Review the amounts again.');
            $current->update(['status' => 'cancelled', 'moderation_status' => 'removed',
                'moderation_reason' => $input['reason'], 'moderated_by' => (string)$actor->id, 'moderated_at' => now()]);
        };
        if ($both) {
            $this->venues->cancelForEvent($booking, $decision, $actor, $input['reason'], $close);
        } else {
            DB::transaction(fn () => $close());
        }

        return $game->refresh();
    }
}
