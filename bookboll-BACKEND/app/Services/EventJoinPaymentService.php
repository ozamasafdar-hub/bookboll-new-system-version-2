<?php

namespace App\Services;

use App\Models\{CommunityMember, GameJoinRequest, HostedGame, Payment, StripeSession, User, Venue};
use App\Support\{EventPaymentPolicy, Money, MobileAppReturn, StripeMinimumCharge, TenantOrigins};
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Stripe\StripeClient;

/** One paid spot, one immutable receipt, one non-withdrawable host-credit grant. */
class EventJoinPaymentService
{
    public const CREDIT_HOURS = 48;
    public const CHECKOUT_SOURCE = 'event_join';

    public static function uses(HostedGame $game): bool { return (int) $game->payment_model_version === 2; }

    // A paid spot takes precedence over its public offer. Older games without
    // recorded times use the original 48-hour rule until a new spot is reserved.
    public function times(HostedGame $game, ?GameJoinRequest $request = null): array
    {
        $terms = $request?->payment_snapshot['service_terms'] ?? $game->payment_policy['service_terms'] ?? [];
        if (isset($terms['starts_at'], $terms['credit_deadline'], $terms['timezone'])) return $terms;
        $zone = $game->location_id ? $game->eventVenue?->timezone_override : null;
        return \App\Support\TransactionTerms::eventTimes($game->game_date->format('Y-m-d'),
            $game->start_time, $zone ?: config('app.timezone'));
    }

    public function startsAt(HostedGame $game, ?GameJoinRequest $request = null): Carbon
    {
        $terms = $this->times($game, $request);
        return Carbon::parse($terms['starts_at'])->setTimezone($terms['timezone']);
    }

    public function creditDeadline(HostedGame $game, ?GameJoinRequest $request = null): Carbon
    {
        return Carbon::parse($this->times($game, $request)['credit_deadline'])->utc();
    }

    public function assertRemovable(GameJoinRequest $request): void
    {
        abort_if(in_array($request->payment_status, ['paid', 'refund_pending', 'refunded'], true)
            || ($request->payment_id && Payment::whereKey($request->payment_id)->whereIn('status', ['paid','refunded'])->exists()),
            403, 'Contact this player and ask them to leave the event from their account. Hosts cannot remove paid players.');
    }

    public function assertJoinable(HostedGame $game, User $user): void
    {
        abort_if($game->payment_policy['manual_only'] ?? false, 422, 'This game is for players already added by the host. Use your invitation to claim your place.');
        abort_if($game->host_customer_id === $user->uuid, 422, 'You cannot buy a spot in your own event.');
        abort_if($game->status === 'cancelled' || $game->moderation_status === 'removed', 422, 'This event is no longer available.');
        $start = $this->startsAt($game);
        abort_if($start->subMinutes(max(0, (int) $game->lock_minutes_before))->isPast(), 422, 'Joining has closed for this event.');
        abort_if($game->request_deadline?->isPast(), 422, 'Requests for this event have closed.');
        if ($game->community_id) {
            abort_unless(CommunityMember::where('community_id', $game->community_id)->where('customer_id', $user->uuid)->where('status', 'accepted')->exists(), 403, 'Join this community before joining its event.');
        }
    }

    public function occupied(HostedGame $game, ?int $except = null): int
    {
        return GameJoinRequest::where('game_id', $game->id)->whereIn('status', ['accepted','payment_pending'])
            ->when($except, fn ($q) => $q->where('id', '!=', $except))
            ->where(fn ($q) => $q->where('payment_status', 'paid')->orWhere('payment_status', 'not_required')->orWhere('seat_reserved_until', '>', now()))->count();
    }

    public function join(User $user, HostedGame $game, array $data)
    {
        $request = DB::transaction(function () use ($user, $game, $data) {
            $game = HostedGame::whereKey($game->id)->lockForUpdate()->firstOrFail();
            $this->assertJoinable($game, $user);
            $existing = GameJoinRequest::where('game_id', $game->id)->where('joiner_customer_id', $user->uuid)->orderByDesc('id')->lockForUpdate()->first();
            if ($existing && !in_array($existing->status, ['cancelled','rejected'], true)) return $existing;
            $policy = $game->payment_policy;
            abort_unless($policy, 409, 'This event needs its payment terms reviewed.');
            $policy['service_terms'] ??= $this->times($game);
            $full = $this->occupied($game) >= (int) $game->max_players;
            abort_if($full && !$game->allow_waitlist, 422, 'This event is full.');
            $paid = (int) ($policy['online_minor'] ?? 0) > 0;
            $status = $full ? 'waitlisted' : ($paid ? 'payment_pending' : 'accepted');
            abort_if($paid && !$full && empty($data['non_refundable_accepted']), 422, 'Accept the event cancellation policy before joining.');
            // A new attempt retains any earlier cancelled request and its receipt.
            return GameJoinRequest::create([
                'game_id' => $game->id, 'joiner_customer_id' => $user->uuid,
                'joiner_name' => $data['joiner_name'] ?? $user->name,
                'joiner_phone' => $data['joiner_phone'] ?? $user->phone,
                'joiner_whatsapp' => $data['joiner_whatsapp'] ?? '',
                'joiner_message' => $data['joiner_message'] ?? '', 'form_answers' => $data['form_answers'] ?? [],
                'status' => $status, 'payment_status' => $paid ? 'awaiting_payment' : 'not_required',
                'payment_snapshot' => $policy, 'accepted_policy_at' => $paid && !$full ? now() : null,
                'seat_reserved_until' => $status === 'payment_pending' ? now()->addMinutes(30) : null,
            ]);
        });
        if (in_array($request->status, ['accepted','payment_pending'], true) && in_array($request->payment_status, ['awaiting_payment','pending'], true)) {
            return $this->checkout($user, $game->uuid, !empty($data['non_refundable_accepted']), !empty($data['credit_refund_preferred']), $data['credit_quote_id'] ?? null);
        }
        return sendSuccess('Request sent', ['request' => app(CustomerGameService::class)->mapRequest($request)]);
    }

    public function checkout(User $user, string $uuid, bool $acknowledged, bool $preferCredit = false, ?string $creditQuoteId = null)
    {
        abort_unless($acknowledged, 422, 'Confirm the event cancellation policy before paying.');
        [$game, $request, $payment] = DB::transaction(function () use ($user, $uuid, $preferCredit, $creditQuoteId) {
            $game = HostedGame::where('uuid', $uuid)->lockForUpdate()->firstOrFail();
            abort_unless(self::uses($game), 422, 'This event uses its original payment arrangement.');
            $this->assertJoinable($game, $user);
            $request = GameJoinRequest::where('game_id', $game->id)->where('joiner_customer_id', $user->uuid)->whereIn('status', ['accepted','payment_pending','waitlisted'])->orderByDesc('id')->lockForUpdate()->first();
            abort_unless($request, 422, 'Join this event before paying for a spot.');
            abort_if($request->status === 'waitlisted', 409, 'You are on the waitlist. We will notify you when a spot is offered. No payment was taken.');
            abort_if(!empty($request->payment_snapshot['waitlist_offer']) && $request->seat_reserved_until?->isPast(), 409, 'Your spot offer has expired. Join the waitlist again. No payment was taken.');
            abort_unless(in_array($request->payment_status, ['awaiting_payment','pending'], true), 409, 'This spot does not need another payment.');
            abort_if($this->occupied($game, $request->id) >= (int) $game->max_players, 409, 'This event is full. No payment was taken.');
            $policy = $request->payment_snapshot;
            if (!isset($policy['service_terms'])) {
                $policy['service_terms'] = $this->times($game);
                $request->update(['payment_snapshot' => $policy]);
            }
            $mode = $policy['paymentMode'] ?? $game->payment_mode;
            abort_unless((int) ($policy['online_minor'] ?? 0) > 0, 422, 'This event has no online payment.');
            abort_if(!$creditQuoteId && StripeMinimumCharge::isBelowFloor($policy['onlineDue'], $policy['currency']), 422, 'This spot price is too low for online payment. Contact the host.');
            $payment = $request->payment_id ? Payment::find($request->payment_id) : null;
            if (!$payment || $payment->status === 'cancelled') {
                $hostId = User::where('uuid', $game->host_customer_id)->value('id');
                $payment = Payment::create([
                    'payment_id'=>'EVENT-'.\Illuminate\Support\Str::uuid(),
                    'user_id' => $user->id, 'source_type' => self::CHECKOUT_SOURCE,
                    'type' => $mode === 'deposit' ? 'deposit' : 'full', 'date' => today(),
                    'amount' => $policy['onlineDue'], 'currency' => $policy['currency'], 'method' => 'online',
                    'recipient' => 'bookboll', 'status' => 'pending',
                    'notes' => 'Event spot: '.$game->title,
                    'financial_context' => [
                        'operator' => 'event_host', 'channel' => 'marketplace', 'event_policy_version' => 2,
                        'hosted_game_id' => $game->id, 'hosted_game_uuid' => $game->uuid,
                        'event_join_request_id' => $request->id, 'host_customer_id' => $hostId,
                        'event_title' => $game->title, 'event_payment_mode' => $mode,
                        'terms_version' => $policy['service_terms']['version'] ?? null,
                        'event_credit_deadline' => $mode === 'full_online' ? $policy['service_terms']['credit_deadline'] : null,
                        'fee_source' => $policy['eventFeeSource'] ?? null,
                'leaving_terms' => \App\Support\CustomerServiceTerms::event($game, $mode, $request),
                        'event_fee_rate' => $policy['eventFeeRate'],
                        'currency' => $policy['currency'], 'total_minor' => $policy['online_minor'],
                        'net_fee_minor' => $policy['platform_fee_minor'], 'platform_fee_minor' => $policy['platform_fee_minor'],
                        'host_credit_minor' => $policy['host_credit_minor'], 'arrival_due_minor' => $policy['arrival_due_minor'],
                        'processing_fee_payer' => 'bookboll', 'processing_fee_policy' => StripeProcessingFees::POLICY,
                        'non_refundable_accepted_at' => now()->toIso8601String(),
                    ],
                ]);
            }
            // The checkout acknowledgement includes the host-removal credit policy.
            $payment->forceFill(['financial_context'=>array_merge($payment->financial_context??[],[
                'cancellation_refund_preference'=>$preferCredit?'bookboll_credit':'online',
                'credit_refund_consented_by'=>$preferCredit?$user->id:null,
                'credit_refund_consented_at'=>$preferCredit?now()->toIso8601String():null,
                'host_removal_refund_method'=>'bookboll_credit',
                'event_cancellation_policy_version'=>3,
            ])])->saveQuietly();
            if ($creditQuoteId && empty($payment->financial_context['booking_credit_tender_id'])) {
                abort_if(StripeSession::where('source',self::CHECKOUT_SOURCE)->where('settlement->payment_id',$payment->id)->exists(),409,'Finish or close your existing checkout before changing the payment method.');
                app(CustomerBookingCredit::class)->reserveSale($user,$payment,$creditQuoteId);
                $payment->refresh();
            }
            $request->update(['status' => 'payment_pending', 'payment_id' => $payment->id, 'payment_status' => 'pending', 'accepted_policy_at' => now(), 'seat_reserved_until' => $payment->created_at->copy()->addMinutes(36)]);
            if ((float)$payment->amount===0.0 && ($id=$payment->financial_context['booking_credit_tender_id']??null)) {
                app(CustomerBookingCredit::class)->consumePayments([$id]);
                $tender=Payment::findOrFail($id);
                $request->update(['payment_id'=>$id,'status'=>'accepted','payment_status'=>'paid','seat_reserved_until'=>null]);
                app(CustomerBookingCredit::class)->grantEventCredit($tender,$game,$request,(int)$tender->financial_context['host_credit_minor'],$tender->currency);
                return [$game,$request,$tender];
            }
            return [$game, $request, $payment];
        });
        if ($payment->method==='account_credit') return sendSuccess('Your spot is confirmed', ['request'=>app(CustomerGameService::class)->mapRequest($request),'requires_payment'=>false]);
        $session = $this->startCheckout($user, $game, $request, $payment);
        return sendSuccess('Pay to confirm your spot', ['request' => app(CustomerGameService::class)->mapRequest($request->fresh()), 'requires_payment' => true, 'checkout_url' => $session->url, 'session_id' => $session->id]);
    }

    protected function client(): StripeClient
    {
        abort_if(config('preview.enabled') && !\App\Support\WorkspaceStripeSandbox::enabled(), 409, 'Event payments require the isolated Stripe test workspace.');
        app(\App\Support\PaymentReleaseGate::class)->assertReady('writes');
        $secret = trim((string) config('services.stripe.secret'));
        abort_if($secret === '', 409, 'Online payments are not connected.');
        return new StripeClient($secret);
    }

    protected function startCheckout(User $user, HostedGame $game, GameJoinRequest $request, Payment $payment): \Stripe\Checkout\Session
    {
        $existing = StripeSession::where('source', self::CHECKOUT_SOURCE)->where('settlement->payment_id', $payment->id)->first();
        if ($existing) {
            $session = $this->client()->checkout->sessions->retrieve($existing->session_id);
            if ($session->status === 'open') return $session;
            if ($session->status === 'complete') {
                app(StripeService::class)->fulfillPaidCheckoutSession($session->id, $session);
                abort(409, 'Your payment is being confirmed. Refresh the event to see your spot.');
            }
            if ($session->status === 'expired') {
                $this->expireCheckout($session->id);
                abort(409, 'This checkout expired. Tap Pay now to open a new checkout.');
            }
        }
        // A timeout may have created a session. Its stable idempotency key is
        // retried only while its original parameters are still valid.
        abort_if($payment->created_at->lt(now()->subMinutes(5)), 409, 'This payment attempt needs confirmation. Refresh the event or contact Bookboll support.');
        $urls = app(StripeService::class)->checkoutReturnUrls();
        $policy = $request->payment_snapshot;
        $session = $this->client()->checkout->sessions->create([
            'mode' => 'payment', 'customer_email' => $user->email,
            'success_url' => $urls['success_url'], 'cancel_url' => $urls['cancel_url'],
            'expires_at' => $payment->created_at->copy()->addMinutes(35)->timestamp,
            'metadata' => [
                'source' => self::CHECKOUT_SOURCE, 'hosted_game_uuid' => $game->uuid,
                'event_join_request_id' => (string) $request->id, 'event_payment_id' => (string) $payment->id,
                'user_id' => (string) $user->id, 'payment_type' => 'event_join',
                'return_origin' => (string) TenantOrigins::storefrontOriginFromRequest(request()),
                MobileAppReturn::METADATA_KEY => MobileAppReturn::targetFromRequest(request()),
            ],
            'line_items' => [['quantity' => 1, 'price_data' => ['currency' => strtolower($policy['currency']), 'unit_amount' => Money::toMinor($payment->amount,$payment->currency),
                'product_data' => ['name' => 'Spot: '.$game->title, 'description' => $payment->type === 'deposit'
                    ? 'Deposit is non-refundable if you leave. Pay '.$policy['currency'].' '.$policy['arrivalDue'].' directly to the host on arrival.'
                    : ($payment->financial_context['leaving_terms'] ?? \App\Support\CustomerServiceTerms::event($game, 'full_online', $request))]]]],
        ], ['idempotency_key' => 'event-spot-'.$payment->id]);
        StripeSession::firstOrCreate(['session_id' => $session->id], ['source' => self::CHECKOUT_SOURCE, 'booking_ids' => [], 'processed' => false,
            'settlement' => ['source' => self::CHECKOUT_SOURCE, 'event_join_request_id' => $request->id, 'payment_id' => $payment->id, 'amount_minor' => Money::toMinor($payment->amount,$payment->currency), 'currency' => $policy['currency']]]);
        return $session;
    }

    public function settleCheckout(\Stripe\Checkout\Session $session, string $chargeId, string $paymentIntentId, ?CarbonInterface $paidAt = null): void
    {
        $saved = StripeSession::where('session_id', $session->id)->firstOrFail();
        // Stripe can deliver the signed webhook before the checkout API response
        // has saved its session row. Recover only from our immutable receipt,
        // then verify all the external evidence below before changing ownership.
        $receipt = Payment::findOrFail($saved->settlement['payment_id'] ?? $session->metadata['event_payment_id'] ?? 0);
        $context = $receipt->financial_context ?? [];
        abort_unless($receipt->source_type === self::CHECKOUT_SOURCE
            && (int) ($context['event_join_request_id'] ?? 0) === (int) ($session->metadata['event_join_request_id'] ?? 0)
            && ($session->metadata['source'] ?? '') === self::CHECKOUT_SOURCE
            && ($session->metadata['hosted_game_uuid'] ?? '') === ($context['hosted_game_uuid'] ?? ''), 409, 'The event receipt does not match this checkout.');
        $savedRequest = GameJoinRequest::findOrFail($context['event_join_request_id'] ?? 0);
        DB::transaction(function () use ($session, $chargeId, $paymentIntentId, $paidAt, $savedRequest) {
            $game = HostedGame::withUnpublished()->whereKey($savedRequest->game_id)->lockForUpdate()->firstOrFail();
            $request = GameJoinRequest::whereKey($savedRequest->id)->lockForUpdate()->firstOrFail();
            $stored = StripeSession::where('session_id', $session->id)->lockForUpdate()->firstOrFail();
            if (empty($stored->settlement['payment_id'])) {
                $receipt = Payment::findOrFail($session->metadata['event_payment_id'] ?? 0);
                $context = $receipt->financial_context;
                $stored->update(['source' => self::CHECKOUT_SOURCE, 'settlement' => [
                    'source' => self::CHECKOUT_SOURCE, 'event_join_request_id' => $savedRequest->id,
                    'payment_id' => $receipt->id, 'amount_minor' => $context['total_minor'], 'currency' => $receipt->currency,
                ]]);
            }
            $id = (int) $stored->settlement['payment_id'];
            $payment = Payment::whereKey($id)->lockForUpdate()->firstOrFail();
            if ($payment->status === 'paid' || $payment->status === 'refunded') return;
            abort_unless($session->payment_status === 'paid' && (int) $session->amount_total === (int) $stored->settlement['amount_minor']
                && strtoupper($session->currency) === $stored->settlement['currency']
                && (int) ($session->metadata['event_payment_id'] ?? 0) === $payment->id
                && (int) ($session->metadata['user_id'] ?? 0) === (int) $payment->user_id, 409, 'The event payment does not match its recorded terms.');
            $payment->update(['status' => 'paid', 'charge_id' => $chargeId, 'payment_intent_id' => $paymentIntentId, 'paid_at' => $paidAt ?? now()]);
            DB::afterCommit(function () use ($chargeId) {
                try { app(StripeProcessingFees::class)->sync($chargeId); }
                catch (\Throwable $e) { report($e); }
            });
            $invalid = $game->status === 'cancelled' || $game->moderation_status === 'removed' || !in_array($request->status, ['accepted','payment_pending'], true)
                || (int) $request->payment_id !== (int) $payment->id
                || $this->occupied($game, $request->id) >= (int) $game->max_players;
            if ($invalid) {
                if ($id=$payment->financial_context['booking_credit_tender_id']??null) app(CustomerBookingCredit::class)->returnPayments([$id]);
                $payment->update(['financial_context' => array_merge($payment->financial_context, ['event_refund_required' => 'event_unavailable'])]);
                if ((int) $request->payment_id === (int) $payment->id) $request->update(['status' => 'cancelled', 'payment_status' => 'refund_pending', 'seat_reserved_until' => null, 'refund_state' => 'event_cancelled']);
                DB::afterCommit(function () use ($payment, $request) {
                    try { app(PaymentRefundService::class)->refundCancelledEvent($payment, (int) $payment->user_id, 'event_unavailable'); }
                    catch (\Throwable $e) { report($e); $request->update(['refund_state' => 'needs_review']); }
                });
            } else {
                $request->update(['status' => 'accepted', 'payment_status' => 'paid', 'seat_reserved_until' => null]);
                if ($id=$payment->financial_context['booking_credit_tender_id']??null) {
                    app(CustomerBookingCredit::class)->consumePayments([$id]);
                    $tender=Payment::findOrFail($id);
                    app(CustomerBookingCredit::class)->grantEventCredit($tender,$game,$request,(int)$tender->financial_context['host_credit_minor'],$tender->currency);
                }
                app(CustomerBookingCredit::class)->grantEventCredit($payment, $game, $request, (int) $payment->financial_context['host_credit_minor'], $payment->currency);
            }
        });
    }

    public function expireCheckout(string $sessionId): void
    {
        $gameId = DB::transaction(function () use ($sessionId) {
            $stored = StripeSession::where('session_id', $sessionId)->lockForUpdate()->first();
            if (!$stored || $stored->processed || ($stored->settlement['source'] ?? '') !== self::CHECKOUT_SOURCE) return;
            $payment = Payment::whereKey($stored->settlement['payment_id'])->lockForUpdate()->first();
            if (!$payment || $payment->status !== 'pending') return;
            $payment->update(['status' => 'cancelled']);
            if ($id=$payment->financial_context['booking_credit_tender_id']??null) app(CustomerBookingCredit::class)->returnPayments([$id],false);
            GameJoinRequest::whereKey($stored->settlement['event_join_request_id'])->where('payment_id', $payment->id)
                ->first()?->update(['payment_status' => 'awaiting_payment', 'seat_reserved_until' => null]);
            return GameJoinRequest::find($stored->settlement['event_join_request_id'])?->game_id;
        });
        if ($gameId) $this->promoteWaitlist($gameId);
    }

    public function refundRequest(int $id, string $reason = 'event_cancelled'): string
    {
        $request = GameJoinRequest::findOrFail($id);
        $payment = $request->payment_id ? Payment::find($request->payment_id) : null;
        if (!$payment || !in_array($payment->status, ['paid','refunded'], true)) return 'not_required';
        $actorId = $reason === 'player_cancelled' ? (int) $payment->user_id : (int) User::where('uuid', HostedGame::withUnpublished()->find($request->game_id)?->host_customer_id)->value('id');
        DB::transaction(function()use($payment,$reason){
            $id=$payment->method==='account_credit'?$payment->id:($payment->financial_context['booking_credit_tender_id']??null);
            if ($id) {
                app(CustomerBookingCredit::class)->revokeEventCredit(Payment::findOrFail($id),$reason);
                app(CustomerBookingCredit::class)->returnPayments([$id]);
            }
        });
        $result = $payment->method==='account_credit'?'succeeded':app(PaymentRefundService::class)->refundCancelledEvent($payment, $actorId, $reason);
        $request->update(['payment_status' => $result === 'succeeded' ? 'refunded' : 'refund_pending', 'refund_state' => $result]);
        return $result;
    }

    public function respond(User $host, GameJoinRequest $request, string $status)
    {
        if (($request->payment_snapshot['source'] ?? null) === 'player_link') {
            return app(GamePlayerLinks::class)->decide($host, $request, $status);
        }
        abort_unless($status === 'rejected', 422, 'Spots are confirmed automatically after payment; no host approval is needed.');
        $request = DB::transaction(function () use ($host, $request, $status) {
            $game = HostedGame::whereKey($request->game_id)->lockForUpdate()->firstOrFail();
            abort_unless($game->host_customer_id === $host->uuid, 403, 'Only the host can decide this.');
            abort_if($game->status === 'cancelled' || $game->moderation_status === 'removed', 422, 'This event is no longer available.');
            $request = GameJoinRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
            $this->assertRemovable($request);
            abort_if($request->refund_state==='non_refundable',409,'This player already left voluntarily. Their payment is retained.');
            $request->update(['status' => 'rejected', 'seat_reserved_until' => null, 'refund_state' => 'host_removed']);
            return $request;
        });
        $this->promoteWaitlist($request->game_id);
        return sendSuccess('Request updated', ['request' => app(CustomerGameService::class)->mapRequest($request->fresh())]);
    }

    public function acceptAll(User $host, HostedGame $game)
    {
        abort(422, 'Spots are confirmed automatically after payment; no host approval is needed.');
    }

    public function cancelRequest(User $user, GameJoinRequest $request)
    {
        DB::transaction(function () use ($user, $request) {
            $game = HostedGame::whereKey($request->game_id)->lockForUpdate()->firstOrFail();
            $isHost = $game->host_customer_id === $user->uuid;
            abort_unless($isHost || $request->joiner_customer_id === $user->uuid, 403, 'You cannot cancel this request.');
            $request = GameJoinRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
            if ($isHost) $this->assertRemovable($request);
            if (in_array($request->status, ['cancelled','rejected'], true)) return;
            abort_if($game->status === 'cancelled' || $game->moderation_status === 'removed', 409, 'This event was already cancelled.');
            if (!$isHost && $request->payment_id) {
                app(FinancialHandoverAccounting::class)->lockPayoutOwner();
                $payment=Payment::whereKey($request->payment_id)->lockForUpdate()->first();
                if ($payment?->status==='paid' && !$payment->payment_refund_id) {
                    $mode = $payment->financial_context['event_payment_mode'] ?? $request->payment_snapshot['paymentMode'] ?? $game->payment_mode;
                    if ($mode === 'full_online' && $payment->type !== 'deposit'
                        && now()->lte(isset($payment->financial_context['event_credit_deadline'])
                            ? Carbon::parse($payment->financial_context['event_credit_deadline'])
                            : $this->creditDeadline($game, $request))) {
                        // A failed credit must leave both the seat and the original tenders intact.
                        $request->update(['status'=>'cancelled', 'seat_reserved_until'=>null, 'refund_state'=>'player_cancelled']);
                        abort_unless($this->refundRequest($request->id, 'player_cancelled') === 'succeeded',
                            409, 'We could not return your payment. Your spot is still reserved. Contact Bookboll.');
                        return;
                    }
                    $payment->update(['financial_context'=>array_merge($payment->financial_context??[],[
                        'event_join_forfeited_at'=>now()->toIso8601String(),'event_join_forfeited_by'=>$user->id,
                    ])]);
                    app(CustomerBookingCredit::class)->revokeEventCredit($payment,'joiner_cancelled_non_refundable');
                    if ($id=$payment->financial_context['booking_credit_tender_id']??null) app(CustomerBookingCredit::class)->revokeEventCredit(Payment::findOrFail($id),'joiner_cancelled_non_refundable');
                }
            }
            $request->update(['status' => 'cancelled', 'seat_reserved_until' => null, 'refund_state' => $isHost ? 'host_removed' : 'non_refundable']);
        });
        $this->promoteWaitlist($request->game_id);
        return sendSuccess('Request cancelled', ['ok' => true]);
    }

    /** A waitlist invitation reserves time to pay; it never confirms a paid spot. */
    /** Release unanswered offers; a checkout in progress is owned by its Stripe expiry flow. */
    public function expireWaitlistOffers(): int
    {
        $count = 0;
        $gameIds = GameJoinRequest::where('status', 'payment_pending')->where('payment_status', 'awaiting_payment')
            ->where('seat_reserved_until', '<=', now())->where('payment_snapshot->waitlist_offer', true)->distinct()->pluck('game_id');
        foreach ($gameIds as $gameId) {
            $count += DB::transaction(function () use ($gameId) {
                // Same lock order as join/checkout/refund: game, then its participant rows.
                $game = HostedGame::whereKey($gameId)->lockForUpdate()->first();
                if (!$game) return 0;
                $expired = GameJoinRequest::where('game_id', $gameId)->where('status', 'payment_pending')
                    ->where('payment_status', 'awaiting_payment')->where('seat_reserved_until', '<=', now())
                    ->where('payment_snapshot->waitlist_offer', true)->lockForUpdate()->get();
                foreach ($expired as $request) $request->update(['status'=>'cancelled', 'seat_reserved_until'=>null, 'refund_state'=>'waitlist_offer_expired']);
                $this->promoteWaitlist($gameId);
                return $expired->count();
            });
        }
        return $count;
    }

    public function promoteWaitlist(int $gameId): void
    {
        DB::transaction(function () use ($gameId) {
            $game = HostedGame::whereKey($gameId)->lockForUpdate()->first();
            if (!$game || $game->status === 'cancelled' || $game->moderation_status === 'removed') return;
            $remaining = max(0, (int) $game->max_players - $this->occupied($game));
            if (!$remaining) return;
            foreach (GameJoinRequest::where('game_id', $gameId)->where('status', 'waitlisted')->orderBy('id')->lockForUpdate()->get() as $request) {
                $user = User::where('uuid', $request->joiner_customer_id)->first();
                if (!$user) continue;
                try { $this->assertJoinable($game, $user); } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) { continue; }
                $request->update(['status' => 'payment_pending', 'payment_status' => 'awaiting_payment', 'seat_reserved_until' => now()->addMinutes(30), 'payment_snapshot' => array_merge($request->payment_snapshot ?? [], ['waitlist_offer' => true])]);
                EventNotices::offer($request);
                DB::afterCommit(fn () => \App\Jobs\DeliverWaitlistWhatsapp::dispatch($request->id));
                if (--$remaining <= 0) break;
            }
        });
    }

    public function cancelEvent(HostedGame $game, string $reason = 'event_cancelled'): array
    {
        $ids = DB::transaction(function () use ($game) {
            $game = HostedGame::withUnpublished()->whereKey($game->id)->lockForUpdate()->firstOrFail();
            abort_unless($game->status === 'cancelled' || $game->moderation_status === 'removed', 409, 'Cancel the event before refunding its spots.');
            $requests = GameJoinRequest::where('game_id', $game->id)
                ->where(fn($q)=>$q->whereNull('refund_state')->orWhere('refund_state','!=','non_refundable'))
                ->where(fn($q)=>$q->whereNull('payment_status')->orWhere('payment_status','!=','refunded'))
                ->lockForUpdate()->get();
            foreach ($requests as $request) $request->update(['status' => 'cancelled', 'seat_reserved_until' => null, 'refund_state' => 'event_cancelled']);
            return $requests->pluck('id')->all();
        });
        $results = [];
        foreach ($ids as $id) {
            try { $results[$id] = $this->refundRequest($id, $reason); }
            catch (\Throwable $e) { report($e); $results[$id] = 'needs_review'; GameJoinRequest::whereKey($id)->update(['refund_state' => 'needs_review']); }
        }
        return $results;
    }
}
