<?php

use App\Models\{GameJoinRequest, HostedGame, Payment, StripeSession, User};
use App\Services\{CustomerBookingCredit, CustomerGameService, EventJoinPaymentService, StripeProcessingFees, StripeService};
use App\Support\EventPaymentPolicy;
use App\Services\GamePlayerLinks;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema, Notification};
use Illuminate\Support\Str;

class EventCheckoutFixture extends EventJoinPaymentService
{
    public array $sessions = [];
    protected function startCheckout(User $user, HostedGame $game, GameJoinRequest $request, Payment $payment): \Stripe\Checkout\Session
    {
        $session = \Stripe\Checkout\Session::constructFrom(['id' => 'cs_event_'.$payment->id, 'url' => 'https://checkout.stripe.com/test',
            'payment_status' => 'paid', 'amount_total' => $request->payment_snapshot['online_minor'], 'currency' => strtolower($payment->currency),
            'metadata' => ['source' => 'event_join', 'hosted_game_uuid' => $game->uuid, 'event_join_request_id' => (string) $request->id, 'event_payment_id' => (string) $payment->id, 'user_id' => (string) $user->id]]);
        StripeSession::firstOrCreate(['session_id' => $session->id], ['source' => self::CHECKOUT_SOURCE, 'processed' => false, 'booking_ids' => [],
            'settlement' => ['source' => self::CHECKOUT_SOURCE, 'payment_id' => $payment->id, 'event_join_request_id' => $request->id,
                'amount_minor' => $request->payment_snapshot['online_minor'], 'currency' => $payment->currency]]);
        $this->sessions[$payment->id] = $session;
        return $session;
    }
}

class EventCheckoutApiFixture extends EventJoinPaymentService
{
    protected function client(): \Stripe\StripeClient { return new \Stripe\StripeClient('sk_test_event_fixture'); }
}

class EventGameCancellationFixture extends CustomerGameService
{
    protected function notifyParticipants(HostedGame $game, callable $make): void {}
}

beforeEach(function () {
    // Ledger behavior is exercised against the full schema in PaymentDetailsAndRefundTest.
    $credits=Mockery::mock(CustomerBookingCredit::class);
    $credits->shouldReceive('revokeEventCredit')->byDefault();
    app()->instance(CustomerBookingCredit::class,$credits);
    Notification::fake();
    \Illuminate\Support\Facades\Queue::fake();
    $fees = Mockery::mock(StripeProcessingFees::class);
    $fees->shouldReceive('sync')->byDefault();
    app()->instance(StripeProcessingFees::class, $fees);
    config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array', 'activitylog.enabled' => false,
        'payments.minimum_charge.QAR' => 2, 'app.timezone' => 'Asia/Qatar']);
    DB::purge('sqlite');
    (require database_path('migrations/2026_12_20_200000_create_platform_policies.php'))->up();
    (require database_path('migrations/2026_12_20_210000_create_policy_agreements.php'))->up();
    Schema::create('bookings', fn (Blueprint $t) => $t->id());
    (require database_path('migrations/2026_12_19_000004_create_notification_deliveries.php'))->up();
    Schema::drop('bookings');
    $this->events = Model::getEventDispatcher();
    Model::unsetEventDispatcher();
    Schema::create('bookboll_treasury_accounts', function (Blueprint $t) {
        $t->id();
        $t->string('mode')->unique();
        $t->string('currency', 3)->default('AUD');
        $t->timestamps();
    });
    DB::table('bookboll_treasury_accounts')->insert(['mode'=>'recorded']);
    Schema::create('users', function (Blueprint $t) { $t->id(); $t->string('uuid'); $t->string('name'); $t->string('email')->nullable(); $t->string('phone')->nullable(); });
    Schema::create('venues', function (Blueprint $t) { $t->id(); $t->string('timezone_override')->nullable(); });
    Schema::create('community_members', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('community_id'); $t->string('customer_id'); $t->string('status'); });
    Schema::create('hosted_games', function (Blueprint $t) {
        $t->id(); $t->string('uuid'); $t->string('host_customer_id'); $t->string('title'); $t->date('game_date'); $t->string('start_time'); $t->string('end_time');
        $t->unsignedBigInteger('location_id')->nullable(); $t->unsignedBigInteger('listing_id')->nullable(); $t->unsignedBigInteger('community_id')->nullable(); $t->unsignedBigInteger('booking_id')->nullable();
        $t->boolean('community_public')->default(true); $t->boolean('allow_waitlist')->default(false); $t->integer('max_players'); $t->integer('lock_minutes_before')->default(0);
        $t->string('approval_mode')->default('instant'); $t->string('status')->default('open'); $t->string('moderation_status')->default('active'); $t->timestamp('request_deadline')->nullable();
        $t->integer('payment_model_version')->default(2); $t->string('payment_mode'); $t->json('payment_policy'); $t->decimal('price_per_person'); $t->string('currency');
        $t->timestamp('published_at'); $t->timestamps();
    });
    (require database_path('migrations/2026_12_15_000002_add_private_player_links_to_hosted_games.php'))->up();
    Schema::create('game_join_requests', function (Blueprint $t) {
        $t->id(); $t->string('uuid')->nullable(); $t->unsignedBigInteger('game_id'); $t->string('joiner_customer_id')->nullable(); $t->boolean('host_added')->default(false); $t->string('joiner_email')->nullable(); $t->text('invitation_token')->nullable(); $t->timestamp('invitation_claimed_at')->nullable(); $t->json('invitation_delivery')->nullable(); $t->string('joiner_name')->nullable();
        $t->string('joiner_phone')->nullable(); $t->string('joiner_whatsapp')->nullable(); $t->text('joiner_message')->nullable(); $t->json('form_answers')->nullable();
        $t->string('status'); $t->string('payment_status')->nullable(); $t->unsignedBigInteger('payment_id')->nullable(); $t->json('payment_snapshot')->nullable();
        $t->timestamp('accepted_policy_at')->nullable(); $t->timestamp('seat_reserved_until')->nullable(); $t->string('refund_state')->nullable(); $t->boolean('attended')->default(false); $t->timestamps();
    });
    Schema::create('payments', function (Blueprint $t) {
        $t->string('payment_id')->unique();
        $t->id(); $t->unsignedBigInteger('user_id'); $t->string('source_type'); $t->string('type'); $t->date('date'); $t->decimal('amount', 12, 3); $t->string('currency');
        $t->string('method'); $t->string('recipient'); $t->string('status'); $t->text('notes')->nullable(); $t->json('financial_context'); $t->string('charge_id')->nullable();
        $t->string('payment_intent_id')->nullable(); $t->timestamp('paid_at')->nullable(); $t->unsignedBigInteger('payment_refund_id')->nullable(); $t->timestamps();
    });
    Schema::create('stripe_sessions', function (Blueprint $t) { $t->id(); $t->string('session_id'); $t->string('source'); $t->json('settlement'); $t->json('booking_ids'); $t->boolean('processed'); $t->timestamps(); });
    DB::table('users')->insert([['id' => 1, 'uuid' => 'host-uuid', 'name' => 'Host'], ['id' => 2, 'uuid' => 'joiner-uuid', 'name' => 'Joiner'], ['id' => 3, 'uuid' => 'other-uuid', 'name' => 'Other']]);
    $this->host = User::find(1); $this->joiner = User::find(2);
    $this->game = HostedGame::create(['uuid' => (string) Str::uuid(), 'host_customer_id' => 'host-uuid', 'title' => 'Test game', 'game_date' => now()->addWeek()->toDateString(),
        'start_time' => '18:00:00', 'end_time' => '19:00:00', 'max_players' => 1, 'price_per_person' => 100, 'currency' => 'QAR',
        'payment_model_version' => 2, 'payment_mode' => 'full_online', 'payment_policy' => EventPaymentPolicy::quote('full_online', 100, 'QAR', 500, false, null, 20), 'published_at' => now()]);
    $this->service = new EventCheckoutFixture;
    app()->instance(EventJoinPaymentService::class, $this->service);
});

afterEach(function () { Model::setEventDispatcher($this->events); DB::disconnect('sqlite'); });

it('counts live checkout holds separately from confirmed players and releases them on expiry', function () {
    $row = GameJoinRequest::create(['game_id'=>$this->game->id, 'joiner_customer_id'=>$this->joiner->uuid,
        'status'=>'payment_pending', 'payment_status'=>'pending', 'seat_reserved_until'=>now()->addMinutes(3)]);
    $holds = fn () => GameJoinRequest::activeHold()->where('game_id', $this->game->id)->count();
    expect($holds())->toBe(1)->and($this->service->occupied($this->game))->toBe(1);
    $this->travel(4)->minutes();
    expect($holds())->toBe(0)->and($this->service->occupied($this->game))->toBe(0);
    $row->update(['status'=>'accepted', 'payment_status'=>'paid', 'seat_reserved_until'=>null]);
    expect($holds())->toBe(0)->and($this->service->occupied($this->game))->toBe(1);
});

it('lets signed-out preview visitors inspect a private invitation but requires sign-in to join', function () {
    $this->withoutMiddleware(\App\Http\Middleware\RequirePaymentRelease::class);
    config(['preview.enabled'=>true, 'preview.workspace'=>true]);
    $id = $this->game->uuid;
    $token = app(GamePlayerLinks::class)->settings($this->host, $id)->getData(true)['data']['token'];
    $this->postJson("/api/marketplace/games/$id/check-player-link", ['token'=>$token])
        ->assertOk()->assertJsonPath('data.auto_approve', false)->assertJsonMissing(['token'=>$token]);
    $this->postJson("/api/customer/games/$id/join-by-link", ['token'=>$token, 'auto_approve'=>false])->assertUnauthorized();
    $this->postJson("/api/customer/games/$id/player-link")->assertUnauthorized();
    expect(GameJoinRequest::count())->toBe(0);
});

it('checks the authenticated private invitation endpoints and keeps credentials out of public responses', function () {
    // The in-memory event fixture has no deployment approval documents.
    $this->withoutMiddleware(\App\Http\Middleware\RequirePaymentRelease::class);
    $id = $this->game->uuid;
    $base = "/api/customer/games/$id";
    $this->postJson("$base/player-link")->assertUnauthorized();
    $this->postJson("$base/join-by-link")->assertUnauthorized();
    $token = $this->actingAs($this->host, 'sanctum')->postJson("$base/player-link")
        ->assertOk()->assertJsonPath('data.auto_approve', false)->json('data.token');
    $this->actingAs($this->joiner, 'sanctum')->postJson("$base/player-link", ['auto_approve'=>true])->assertForbidden();
    $this->postJson("/api/marketplace/games/$id/check-player-link", ['token'=>$token])
        ->assertOk()->assertJsonMissing(['token'=>$token]);
    $this->postJson("$base/join-by-link", ['token'=>$token, 'auto_approve'=>false])
        ->assertOk()->assertJsonPath('data.request.status', 'pending')->assertJsonPath('data.request.checkout_required', false);
    $row = GameJoinRequest::sole();
    $row->update(['uuid'=>(string) Str::uuid()]);
    $this->actingAs($this->host, 'sanctum')->patchJson("/api/customer/game-requests/$row->uuid", ['status'=>'accepted'])
        ->assertOk()->assertJsonPath('data.request.status', 'accepted');
    expect(Payment::count())->toBe(0);
});

it('rechecks membership, cancellation and deadlines before a free player joins', function () {
    $links = app(GamePlayerLinks::class);
    $id = $this->game->uuid;
    $token = $links->settings($this->host, $id, ['auto_approve'=>true])->getData(true)['data']['token'];
    $join = fn () => $links->join($this->joiner, $id, $token, true);
    $this->game->update(['community_id'=>42]);
    expect($join)->toThrow(HttpException::class);
    $this->game->update(['community_id'=>null, 'request_deadline'=>now()->subMinute()]);
    expect($join)->toThrow(HttpException::class);
    $this->game->update(['request_deadline'=>null, 'status'=>'cancelled']);
    expect($join)->toThrow(HttpException::class)->and(GameJoinRequest::count())->toBe(0);
});

it('keeps the private link host-only, scoped to one event and replaceable', function () {
    $links = app(GamePlayerLinks::class);
    $id = $this->game->uuid;
    expect(fn () => $links->settings($this->joiner, $id, ['auto_approve'=>true]))->toThrow(HttpException::class);
    $settings = $links->settings($this->host, $id)->getData(true)['data'];
    $token = $settings['token'];
    expect($settings['auto_approve'])->toBeFalse()
        ->and($links->preview($id, $token)->getData(true)['data'])->toBe(['auto_approve'=>false,'full'=>false])
        ->and(json_encode($this->game->fresh()))->not->toContain($token);
    $other = $this->game->replicate();
    $other->uuid = (string)Str::uuid();
    $other->save();
    expect(fn () => $links->join($this->joiner, $other->uuid, $token, false))->toThrow(HttpException::class);
    $links->settings($this->host, $id, ['reset'=>true]);
    expect(fn () => $links->join($this->joiner, $id, $token, false))->toThrow(HttpException::class)
        ->and(GameJoinRequest::count())->toBe(0);
});

it('requires individual approval without payment and never auto-approves earlier requests', function () {
    $links = app(GamePlayerLinks::class);
    $id = $this->game->uuid;
    $token = $links->settings($this->host, $id)->getData(true)['data']['token'];
    expect(fn () => $links->join($this->joiner, $id, $token, true))->toThrow(HttpException::class);
    $links->join($this->joiner, $id, $token, false);
    $links->join($this->joiner, $id, $token, false);
    $links->settings($this->host, $id, ['auto_approve'=>true]);
    $row = GameJoinRequest::sole();
    expect($row->status)->toBe('pending')->and($this->service->occupied($this->game))->toBe(0)
        ->and(fn () => $this->service->respond($this->joiner, $row, 'accepted'))->toThrow(HttpException::class);
    $this->service->respond($this->host, $row, 'accepted');
    expect($row->fresh()->status)->toBe('accepted')->and($this->service->occupied($this->game))->toBe(1)
        ->and(Payment::count())->toBe(0)->and($this->service->sessions)->toBeEmpty();
    expect(fn () => $this->service->checkout($this->joiner, $id, true))->toThrow(HttpException::class);
});

it('accepts multiple invited players for free up to capacity and blocks reuse after host removal', function () {
    $this->game->update(['max_players'=>2]);
    $links = app(GamePlayerLinks::class);
    $id = $this->game->uuid;
    $token = $links->settings($this->host, $id, ['auto_approve'=>true])->getData(true)['data']['token'];
    expect(fn () => $links->join($this->host, $id, $token, true))->toThrow(HttpException::class);
    $join = $links->join($this->joiner, $id, $token, true)->getData(true)['data']['request'];
    expect($join)->toMatchArray(['status'=>'accepted','private_invite'=>true,'checkout_required'=>false,
        'payment_status'=>'not_required','arrival_due'=>0,'online_due'=>0]);
    $links->join(User::find(3), $id, $token, true);
    expect($this->service->occupied($this->game))->toBe(2)->and(Payment::count())->toBe(0);
    $this->service->respond($this->host, GameJoinRequest::first(), 'rejected');
    expect(fn () => $links->join($this->joiner, $id, $token, true))->toThrow(HttpException::class);
});

it('protects a public checkout hold from free joins and late approvals', function () {
    $links = app(GamePlayerLinks::class);
    $id = $this->game->uuid;
    $token = $links->settings($this->host, $id)->getData(true)['data']['token'];
    $links->join($this->joiner, $id, $token, false);
    $row = GameJoinRequest::sole();
    $this->service->join(User::find(3), $this->game, ['non_refundable_accepted'=>true,'host_added'=>true]);
    expect(Payment::count())->toBe(1)->and($this->service->sessions)->toHaveCount(1)
        ->and(fn () => $links->join(User::find(3), $id, $token, false))->toThrow(HttpException::class)
        ->and(fn () => $this->service->respond($this->host, $row, 'accepted'))->toThrow(HttpException::class)
        ->and($row->fresh()->status)->toBe('pending');
    $this->service->respond($this->host, $row, 'rejected');
    expect($row->fresh()->status)->toBe('rejected')->and(Payment::count())->toBe(1);
});

it('uses ten percent for new events in both modes and accepts an explicit market override',function(){
 foreach(['full_online','deposit'] as $mode){
  $p=EventPaymentPolicy::quote($mode,100,'CAD',0,false,$mode==='deposit'?50:null);
  expect($p['platform_fee_minor'])->toBe(1000)->and($p['host_credit_minor'])->toBe($mode==='deposit'?4000:9000);
  $override=EventPaymentPolicy::quote($mode,100,'CAD',0,false,null,12.5);
  expect($override['platform_fee_minor'])->toBe(1250);
 }
});

it('lets only the host add free players after publication without duplicate or oversold seats',function(){
 \Illuminate\Support\Facades\Queue::fake();
 $invites=app(\App\Services\GameParticipantInvitations::class);$key=(string)Str::uuid();
 expect(fn()=>$invites->addToPublished($this->joiner,$this->game->uuid,['name'=>'Guest'],$key))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
 $invites->addToPublished($this->host,$this->game->uuid,['name'=>'Guest','email'=>'invite@example.com'],$key);
 $invites->addToPublished($this->host,$this->game->uuid,['name'=>'Guest','email'=>'invite@example.com'],$key);
 expect(GameJoinRequest::count())->toBe(1)->and(Payment::count())->toBe(0)->and(GameJoinRequest::first()->payment_status)->toBe('not_required');
 expect(fn()=>$invites->addToPublished($this->host,$this->game->uuid,['name'=>'Extra'],(string)Str::uuid()))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
});

it('previews the captured player deposit separately from unpaid arrival money and ignores forfeits and returns', function () {
    $this->game->update(['payment_mode'=>'deposit', 'payment_policy'=>EventPaymentPolicy::quote('deposit',100,'QAR',500,false,40,10)]);
    $this->service->join($this->joiner, $this->game, ['non_refundable_accepted'=>true]);
    $request = GameJoinRequest::firstOrFail();
    $preview = fn () => app(\App\Services\EventCancellation::class)->players($this->game);
    $hold = $preview();
    expect($hold['rows'])->toBeEmpty();
    $request->payment->update(['status'=>'paid']);
    $request->update(['payment_status'=>'paid', 'status'=>'accepted']);
    $paid = $preview();
    expect($paid['revision'])->not->toBe($hold['revision'])
        ->and($paid['rows'][0])->toMatchArray(['refund_minor'=>4000,'arrival_minor'=>6000,'earnings_minor'=>3000]);
    $request->update(['refund_state'=>'non_refundable']);
    expect($preview()['rows'])->toBeEmpty();
    $request->update(['refund_state'=>'succeeded', 'payment_status'=>'refunded']);
    expect($preview()['rows'])->toBeEmpty();
});

it('conserves full online and deposit allocations without charging the host upfront', function () {
    $full = EventPaymentPolicy::quote('full_online', 100, 'QAR', 500, false, null, 20);
    $deposit = EventPaymentPolicy::quote('deposit', 100, 'QAR', 500, false, null, 30);
    expect($full)->toMatchArray(['online_minor' => 10000, 'platform_fee_minor' => 2000, 'host_credit_minor' => 8000, 'arrival_due_minor' => 0]);
    expect($deposit)->toMatchArray(['online_minor' => 3000, 'platform_fee_minor' => 3000, 'host_credit_minor' => 0, 'arrival_due_minor' => 7000]);
    foreach ([$full, $deposit] as $p) expect($p['platform_fee_minor'] + $p['host_credit_minor'])->toBe($p['online_minor']);
});

it('rounds the minimum spot price up and rejects an unchargeable deposit', function () {
    expect(fn () => EventPaymentPolicy::quote('full_online', 3, 'QAR', 30.01))->toThrow(RuntimeException::class);
    expect(EventPaymentPolicy::quote('full_online', 3.01, 'QAR', 30.01)['minimumSpotPrice'])->toBe(3.01);
    expect(fn () => EventPaymentPolicy::quote('deposit', 3.01, 'QAR', 30.01))->toThrow(RuntimeException::class);
});

it('requires acknowledgement and refuses self-purchase and non-member community guests', function () {
    expect(fn () => $this->service->join($this->joiner, $this->game, []))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
    expect(fn () => $this->service->join($this->host, $this->game, ['non_refundable_accepted' => true]))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
    $this->game->update(['community_id' => 5, 'community_public' => true]);
    expect(fn () => $this->service->join($this->joiner, $this->game, ['non_refundable_accepted' => true]))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
    expect(Payment::count())->toBe(0);
});

it('holds the last spot and grants the host credit only once after verified payment', function () {
    $this->service->join($this->joiner, $this->game, ['non_refundable_accepted' => true]);
    $request = GameJoinRequest::first(); $payment = Payment::first();
    expect($request->status)->toBe('payment_pending')->and($payment->status)->toBe('pending');
    expect(fn () => $this->service->join(User::find(3), $this->game, ['non_refundable_accepted' => true]))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
    $credit = Mockery::mock(CustomerBookingCredit::class);
    $credit->shouldReceive('grantEventCredit')->once()->withArgs(fn ($p,$g,$r,$minor,$currency) => $p->id === $payment->id && $minor === 8000 && $currency === 'QAR');
    app()->instance(CustomerBookingCredit::class, $credit);
    $session = $this->service->sessions[$payment->id];
    $this->service->settleCheckout($session, 'ch_test', 'pi_test');
    $this->service->settleCheckout($session, 'ch_test', 'pi_test');
    expect($request->refresh()->status)->toBe('accepted')->and($payment->refresh()->status)->toBe('paid')->and(Payment::count())->toBe(1);
});

it('rejects mismatched payment evidence before confirming or crediting a spot', function () {
    $this->service->join($this->joiner, $this->game, ['non_refundable_accepted' => true]);
    $session = $this->service->sessions[Payment::first()->id]; $session->amount_total = 9999;
    expect(fn () => $this->service->settleCheckout($session, 'ch_bad', 'pi_bad'))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
    expect(Payment::first()->status)->toBe('pending')->and(GameJoinRequest::first()->status)->toBe('payment_pending');
});

it('expires an unpaid checkout without deleting its receipt and preserves paid cancellations', function () {
    $this->game->update(['game_date'=>now()->addDay()->toDateString()]);
    $this->service->join($this->joiner, $this->game, ['non_refundable_accepted' => true]);
    $payment = Payment::first(); $request = GameJoinRequest::first();
    $this->service->expireCheckout('cs_event_'.$payment->id);
    expect($payment->refresh()->status)->toBe('cancelled')->and($request->refresh()->payment_status)->toBe('awaiting_payment');
    $payment->update(['status' => 'paid']); $request->update(['status' => 'accepted', 'payment_status' => 'paid']);
    $this->service->cancelRequest($this->joiner, $request);
    expect($request->refresh()->status)->toBe('cancelled')->and($request->refund_state)->toBe('non_refundable')->and($payment->refresh()->status)->toBe('paid')->and(Payment::count())->toBe(1);
});

it('recovers a webhook arriving before the checkout response persisted its allocation', function () {
    $this->service->join($this->joiner, $this->game, ['non_refundable_accepted' => true]);
    $payment = Payment::first();
    StripeSession::first()->update(['settlement' => []]);
    $credit = Mockery::mock(CustomerBookingCredit::class);
    $credit->shouldReceive('grantEventCredit')->once();
    app()->instance(CustomerBookingCredit::class, $credit);
    $this->service->settleCheckout($this->service->sessions[$payment->id], 'ch_early', 'pi_early');
    expect($payment->refresh()->status)->toBe('paid')
        ->and(StripeSession::first()->settlement['payment_id'])->toBe($payment->id);
});

it('reserves an opened waitlist spot but never confirms it without payment', function () {
    $this->game->update(['allow_waitlist' => true]);
    $this->service->join($this->joiner, $this->game, ['non_refundable_accepted' => true]);
    $this->service->join(User::find(3), $this->game, []);
    $queued = GameJoinRequest::where('joiner_customer_id', 'other-uuid')->first();
    expect($queued->status)->toBe('waitlisted')->and(Payment::count())->toBe(1);
    expect($queued->accepted_policy_at)->toBeNull()
        ->and(app(CustomerGameService::class)->mapRequest($queued)['checkout_required'])->toBeFalse();
    expect(fn() => $this->service->checkout(User::find(3), $this->game->uuid, true))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
    $this->service->cancelRequest($this->joiner, GameJoinRequest::first());
    expect($queued->refresh()->status)->toBe('payment_pending')->and($queued->payment_status)->toBe('awaiting_payment')
        ->and($queued->payment_id)->toBeNull()->and(Payment::count())->toBe(1);
    expect(DB::table('notification_deliveries')->where('event','event_offer')->where('recipient_id',3)->count())->toBe(1);
});

it('expires unpaid waitlist offers once and offers the place to the next person without charging', function () {
    $this->game->update(['allow_waitlist'=>true]);
    $this->service->join($this->joiner, $this->game, ['non_refundable_accepted'=>true]);
    $this->service->join(User::find(3), $this->game, []);
    User::insert(['uuid'=>'fourth-uuid','name'=>'Fourth','email'=>'fourth@example.com']);
    $fourth = User::where('uuid','fourth-uuid')->first();
    $this->service->join($fourth, $this->game, []);
    $this->service->cancelRequest($this->joiner, GameJoinRequest::first());
    $offer = GameJoinRequest::where('joiner_customer_id','other-uuid')->first();
    $offer->update(['seat_reserved_until'=>now()->subSecond()]);
    expect(fn() => $this->service->checkout(User::find(3), $this->game->uuid, true))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
    expect($this->service->expireWaitlistOffers())->toBe(1)->and($this->service->expireWaitlistOffers())->toBe(0);
    expect($offer->fresh()->status)->toBe('cancelled')->and(Payment::count())->toBe(1);
    $next = GameJoinRequest::where('joiner_customer_id','fourth-uuid')->first();
    expect($next->status)->toBe('payment_pending')->and($next->payment_id)->toBeNull()->and($next->payment_status)->toBe('awaiting_payment');
    expect(DB::table('notification_deliveries')->where('event','event_offer')->where('recipient_id',$fourth->id)->count())->toBe(1);
});

it('allows an unnamed placeholder and validates contacts when supplied', function () {
    $invites = app(\App\Services\GameParticipantInvitations::class);
    expect(fn() => $invites->add($this->game, [['email'=>'broken']]))->toThrow(\Illuminate\Validation\ValidationException::class);
    expect(GameJoinRequest::count())->toBe(0);
    $invites->add($this->game, [['phone'=>'+97455001234']]);
    expect(GameJoinRequest::first()->joiner_name)->toBe('Host-added participant 1')->and(Payment::count())->toBe(0);
    $guest = GameJoinRequest::first();
    $invites->claim($this->joiner, $this->game->uuid, $guest->invitation_token);
    expect($guest->fresh()->joiner_name)->toBe($this->joiner->name);
});

it('offers newly added capacity without auto-confirming a paid waitlisted player', function () {
    $this->game->update(['allow_waitlist'=>true]);
    $this->service->join($this->joiner, $this->game, ['non_refundable_accepted'=>true]);
    $this->service->join(User::find(3), $this->game, []);
    app(CustomerGameService::class)->updateGame($this->host, $this->game->uuid, ['max_players'=>2]);
    $next = GameJoinRequest::where('joiner_customer_id','other-uuid')->first();
    expect($next->status)->toBe('payment_pending')->and($next->payment_id)->toBeNull()->and(Payment::count())->toBe(1);
});

it('records only the deposit as online funds and grants no host credit', function () {
    $this->game->update(['payment_mode' => 'deposit', 'payment_policy' => EventPaymentPolicy::quote('deposit', 100, 'QAR', 500, false, null, 30)]);
    $this->service->join($this->joiner, $this->game, ['non_refundable_accepted' => true]);
    $payment = Payment::first();
    expect((float)$payment->amount)->toBe(30.0)->and($payment->financial_context)->toMatchArray([
        'total_minor' => 3000, 'platform_fee_minor' => 3000, 'host_credit_minor' => 0, 'arrival_due_minor' => 7000, 'processing_fee_payer' => 'bookboll',
    ]);
    $credit = Mockery::mock(CustomerBookingCredit::class);
    $credit->shouldReceive('grantEventCredit')->once()->withArgs(fn($p,$g,$r,$minor) => $minor === 0);
    app()->instance(CustomerBookingCredit::class, $credit);
    $this->service->settleCheckout($this->service->sessions[$payment->id], 'ch_deposit', 'pi_deposit');
    expect(GameJoinRequest::first()->status)->toBe('accepted');
});

it('returns joiners to the same event after success or cancellation', function () {
    config(['app.frontend_url' => 'https://bookboll.example']);
    $controller = (new ReflectionClass(\App\Http\Controllers\PaymentController::class))->newInstanceWithoutConstructor();
    $session = \Stripe\Checkout\Session::constructFrom(['id' => 'cs_return', 'metadata' => ['source' => 'event_join', 'hosted_game_uuid' => $this->game->uuid]]);
    foreach (['Success' => 'success', 'Cancelled' => 'cancelled'] as $method => $status) {
        $response = (new ReflectionMethod($controller, 'renderPaymentReturn'.$method))->invoke($controller, ['source' => 'event_join', 'session' => $session, 'booking_ids' => []]);
        expect($response->getTargetUrl())->toBe('https://bookboll.example/games/'.$this->game->uuid.'?payment='.$status.'&checkout=cs_return');
    }
});

it('creates and reuses a real Checkout API request with frozen totals and an idempotency key', function () {
    $stripe = Mockery::mock(StripeService::class);
    $stripe->shouldReceive('checkoutReturnUrls')->once()->andReturn(['success_url' => 'https://api.bookboll.example/paid', 'cancel_url' => 'https://api.bookboll.example/cancel']);
    app()->instance(StripeService::class, $stripe);
    $http = Mockery::mock(\Stripe\HttpClient\ClientInterface::class);
    $record = null;
    $http->shouldReceive('request')->twice()->andReturnUsing(function ($method, $url, $headers, $params) use (&$record) {
        if ($method === 'post') {
            expect($url)->toEndWith('/v1/checkout/sessions')
                ->and($params['line_items'][0]['price_data']['unit_amount'])->toBe(10000)
                ->and($params['metadata']['source'])->toBe('event_join')
                ->and($params['metadata']['event_payment_id'])->toBe((string) Payment::first()->id)
                ->and(implode(' ', $headers))->toContain('event-spot-'.Payment::first()->id);
            $record = ['object' => 'checkout.session', 'id' => 'cs_mocked_api', 'url' => 'https://checkout.stripe.com/test', 'status' => 'open',
                'payment_status' => 'unpaid', 'metadata' => $params['metadata']];
        } else expect($url)->toEndWith('/v1/checkout/sessions/cs_mocked_api');
        return [json_encode($record), 200, []];
    });
    \Stripe\ApiRequestor::setHttpClient($http);
    try {
        $service = new EventCheckoutApiFixture;
        $service->join($this->joiner, $this->game, ['non_refundable_accepted' => true]);
        $service->checkout($this->joiner, $this->game->uuid, true);
        expect(Payment::count())->toBe(1)->and(StripeSession::count())->toBe(1)
            ->and(Payment::first()->status)->toBe('pending')->and(GameJoinRequest::first()->status)->toBe('payment_pending');
    } finally { \Stripe\ApiRequestor::setHttpClient(\Stripe\HttpClient\CurlClient::instance()); }
});

it('records an explicit joiner credit-refund preference and defaults to the bank method', function () {
    $this->service->join($this->joiner,$this->game,['non_refundable_accepted'=>true,'credit_refund_preferred'=>true]);
    $p=Payment::first();
    expect($p->financial_context['cancellation_refund_preference'])->toBe('bookboll_credit')
        ->and($p->financial_context['credit_refund_consented_by'])->toBe($this->joiner->id);
    $this->service->checkout($this->joiner,$this->game->uuid,true,false);
    expect($p->fresh()->financial_context['cancellation_refund_preference'])->toBe('online')
        ->and($p->fresh()->financial_context['credit_refund_consented_at'])->toBeNull();
});

it('denies both host removal routes and credits a full payment exactly 48 hours before play once', function () {
    $this->service->join($this->joiner, $this->game, ['non_refundable_accepted'=>true]);
    $request=GameJoinRequest::first();
    $payment=Payment::first();
    $request->update(['status'=>'accepted','payment_status'=>'paid']);
    $payment->update(['status'=>'paid']);
    foreach ([
        fn()=>$this->service->respond($this->host,$request,'rejected'),
        fn()=>$this->service->cancelRequest($this->host,$request),
    ] as $attempt) expect($attempt)->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class, 'Contact this player');
    expect($request->fresh()->status)->toBe('accepted');
    $refunds=Mockery::mock();
    $refunds->shouldReceive('refundCancelledEvent')->once()->withArgs(fn($p,$id,$reason)=>$id===$this->joiner->id && $reason==='player_cancelled')->andReturn('succeeded');
    app()->instance(\App\Services\PaymentRefundService::class,$refunds);
    $this->travelTo($this->game->game_date->copy()->setTime(18,0)->subHours(48));
    $this->service->cancelRequest($this->joiner,$request);
    $this->service->cancelRequest($this->joiner,$request);
    expect($request->fresh()->payment_status)->toBe('refunded')->and($this->service->occupied($this->game))->toBe(0);
    $this->travelBack();
});

it('keeps the original spot, fee and refund cutoff after a venue changes its time zone', function () {
    DB::table('venues')->insert(['id'=>8, 'timezone_override'=>'Asia/Qatar']);
    $this->game->update(['location_id'=>8]);
    $this->service->join($this->joiner, $this->game, ['non_refundable_accepted'=>true]);
    $request = GameJoinRequest::sole();
    $payment = Payment::sole();
    $request->update(['status'=>'accepted','payment_status'=>'paid']);
    $payment->update(['status'=>'paid']);
    $deadline = $this->service->creditDeadline($this->game, $request);
    DB::table('venues')->where('id',8)->update(['timezone_override'=>'America/Toronto']);
    $this->game->update(['payment_policy'=>EventPaymentPolicy::quote('full_online', 150, 'QAR', 500, false, null, 15)]);
    expect($this->service->creditDeadline($this->game->fresh(), $request)->equalTo($deadline))->toBeTrue()
        ->and($payment->financial_context['event_credit_deadline'])->toBe($deadline->toIso8601String())
        ->and($payment->financial_context['platform_fee_minor'])->toBe(2000)
        ->and($payment->financial_context['host_credit_minor'])->toBe(8000)
        ->and($payment->financial_context['leaving_terms'])->toContain('Asia/Qatar');
    $this->travelTo($deadline->copy()->addSecond());
    $this->service->cancelRequest($this->joiner, $request);
    expect($request->fresh()->refund_state)->toBe('non_refundable');
    $this->travelBack();
});

it('keeps deposits on voluntary cancellation even a week early', function () {
    $this->game->update(['payment_mode'=>'deposit','payment_policy'=>EventPaymentPolicy::quote('deposit',100,'QAR',500,false,40,10)]);
    $this->service->join($this->joiner, $this->game, ['non_refundable_accepted' => true]);
    $request = GameJoinRequest::first(); $payment = Payment::first();
    $request->update(['status' => 'accepted', 'payment_status' => 'paid']); $payment->update(['status' => 'paid']);
    $this->service->cancelRequest($this->joiner, $request);
    expect($request->fresh()->refund_state)->toBe('non_refundable');
    $refunds = (new ReflectionClass(\App\Services\PaymentRefundService::class))->newInstanceWithoutConstructor();
    expect(fn () => $refunds->refundCancelledEvent($payment->fresh(), $this->joiner->id, 'changed_mind'))
        ->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class, 'Voluntary event cancellation is non-refundable.');
});

it('keeps event payment terms and venue times stable after a guest joins', function () {
    $this->service->join($this->joiner, $this->game, ['non_refundable_accepted' => true]);
    $games = app(CustomerGameService::class);
    expect($games->updateGame($this->host, $this->game->uuid, ['payment_mode' => 'deposit'])->getStatusCode())->toBe(422)
        ->and($games->updateGame($this->host, $this->game->uuid, ['start_time' => '19:00'])->getStatusCode())->toBe(422)
        ->and($this->game->refresh()->payment_mode)->toBe('full_online')->and($this->game->start_time)->toBe('18:00:00');
});

it('cancels the host court through its normal reviewed cancellation policy', function () {
    Schema::create('bookings', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('user_id'); $t->string('status'); $t->timestamps(); });
    DB::table('bookings')->insert(['id' => 15, 'user_id' => $this->host->id, 'status' => 'confirmed']);
    $this->game->update(['booking_id' => 15]);
    $normal = Mockery::mock();
    $normal->shouldReceive('preview')->once()->withArgs(fn ($r) => $r->user()->id === $this->host->id && $r->input('booking_id') === 15)
        ->andReturn(sendSuccess('Estimate', ['fingerprint' => str_repeat('a', 64), 'refund_amount' => 0, 'deposit_paid' => true]));
    $normal->shouldReceive('cancel')->once()->withArgs(function ($r) {
        expect($r->input('fingerprint'))->toBe(str_repeat('a', 64))->and($r->input('cancel_reason'))->toContain($this->game->uuid);
        DB::table('bookings')->where('id', 15)->update(['status' => 'cancelled']);
        return true;
    })->andReturn(sendSuccess('Cancelled', ['cancellation' => ['refund_amount' => 0, 'deposit_paid' => true, 'state' => 'none']]));
    app()->instance(\App\Services\CustomerBookingCancellation::class, $normal);
    $response = app(EventGameCancellationFixture::class)->cancelGame($this->host, $this->game->uuid);
    expect($response->getStatusCode())->toBe(200)->and($response->getData(true)['data']['court_cancellation']['refund_amount'])->toBe(0)
        ->and($this->game->refresh()->status)->toBe('cancelled')->and(DB::table('bookings')->value('status'))->toBe('cancelled');
});


it('splits a custom deposit into the exact fee, credit and arrival balance', function () {
    $policy=EventPaymentPolicy::quote('deposit',100,'QAR',500,false,50,30);
    expect($policy)->toMatchArray(['online_minor'=>5000,'platform_fee_minor'=>3000,'host_credit_minor'=>2000,'arrival_due_minor'=>5000]);
    foreach ([29.99,100.01,-1] as $amount) expect(fn()=>EventPaymentPolicy::quote('deposit',100,'QAR',500,false,$amount,30))->toThrow(RuntimeException::class);
    expect(EventPaymentPolicy::quote('deposit',100,'QAR',500,false,100,30)['host_credit_minor'])->toBe(7000);
    $this->game->update(['payment_mode'=>'deposit','payment_policy'=>$policy]);
    $this->service->join($this->joiner,$this->game,['non_refundable_accepted'=>true]);
    $payment=Payment::first();
    expect((float)$payment->amount)->toBe(50.0)->and($payment->financial_context['host_credit_minor'])->toBe(2000);
    expect(\App\Services\SettlementWalletLedger::bookingFee($payment))->toBe(3000);
    $credit=Mockery::mock(CustomerBookingCredit::class);
    $credit->shouldReceive('grantEventCredit')->once()->withArgs(fn($p,$g,$r,$minor,$cur)=>$minor===2000 && $cur==='QAR');
    app()->instance(CustomerBookingCredit::class,$credit);
    $session=$this->service->sessions[$payment->id];
    $this->service->settleCheckout($session,'ch_custom','pi_custom');
    $this->service->settleCheckout($session,'ch_custom','pi_custom');
    expect(Payment::count())->toBe(1)->and($payment->fresh()->status)->toBe('paid');
});

it('reserves host-added players without payments, fees or credit and prevents overbooking', function () {
    $invites=app(\App\Services\GameParticipantInvitations::class);
    expect(fn()=>$invites->add($this->game,[['name'=>'One'],['name'=>'Two']]))->toThrow(RuntimeException::class);
    expect(GameJoinRequest::count())->toBe(0);
    $invites->add($this->game,[['name'=>'Invited player','email'=>'guest@example.com']]);
    $guest=GameJoinRequest::first();
    expect($guest->payment_status)->toBe('not_required')->and($guest->payment_id)->toBeNull()
        ->and($guest->payment_snapshot['platformFee'])->toBe(0)->and($this->service->occupied($this->game))->toBe(1)
        ->and(Payment::count())->toBe(0)->and($guest->toArray())->not->toHaveKey('invitation_token');
    expect(fn()=>$this->service->join($this->joiner,$this->game,['non_refundable_accepted'=>true]))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
    expect(Payment::count())->toBe(0);
    $token=$guest->invitation_token;
    $invites->claim($this->joiner,$this->game->uuid,$token);
    $invites->claim($this->joiner,$this->game->uuid,$token);
    expect(GameJoinRequest::count())->toBe(1)->and($guest->fresh()->joiner_customer_id)->toBe($this->joiner->uuid)->and(Payment::count())->toBe(0);
    expect(fn()=>$invites->claim(User::find(3),$this->game->uuid,$token))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
});

it('keeps invitation delivery behind publication and marks preview delivery without sending',function(){
    config(['preview.enabled'=>true]);
    $invites=app(\App\Services\GameParticipantInvitations::class);
    $invites->add($this->game,[['name'=>'Guest','email'=>'guest@example.com','phone'=>'+97455001234']]);
    $guest=GameJoinRequest::first();
    (new \App\Jobs\DeliverGameInvitation($guest->id))->handle();
    (new \App\Jobs\DeliverGameInvitation($guest->id))->handle();
    expect($guest->fresh()->invitation_delivery)->toBe(['email'=>'preview','whatsapp'=>'preview']);
    Notification::assertNothingSent();
    expect(Payment::count())->toBe(0);
});

it('reserves unnamed places then invites and claims the same seat exactly once',function(){
    \Illuminate\Support\Facades\Queue::fake();
    $invites=app(\App\Services\GameParticipantInvitations::class);
    $invites->addToPublished($this->host,$this->game->uuid,[],(string)Str::uuid());
    $guest=GameJoinRequest::first(); $guest->update(['uuid'=>(string)Str::uuid()]);
    expect($guest->joiner_name)->toBe('Host-added participant 1')->and($guest->invitation_token)->toBeNull()
        ->and($this->service->occupied($this->game))->toBe(1)->and(Payment::count())->toBe(0);
    expect(fn()=>$invites->invite($this->joiner,$this->game->uuid,$guest->uuid,['email'=>'invite@example.com']))
        ->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
    $invites->invite($this->host,$this->game->uuid,$guest->uuid,['email'=>'invite@example.com']);
    $code=$guest->fresh()->invitation_token;
    expect(strlen($code))->toBe(16)->and(GameJoinRequest::count())->toBe(1);
    expect(fn()=>$invites->invite($this->host,$this->game->uuid,$guest->uuid,['email'=>'replacement@example.com']))
        ->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
    $invites->claim($this->joiner,$this->game->uuid,$code);
    $invites->claim($this->joiner,$this->game->uuid,$code);
    expect($guest->fresh()->joiner_name)->toBe('Joiner')->and(Payment::count())->toBe(0)->and(GameJoinRequest::count())->toBe(1);
    $this->service->respond($this->host,$guest->fresh(),'rejected');
    expect(fn()=>$invites->claim($this->joiner,$this->game->uuid,$code))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
    expect($this->service->occupied($this->game))->toBe(0);
});

it('does not send a waitlist WhatsApp twice or charge for the offer',function(){
    config(['preview.enabled'=>true]);
    $this->game->update(['allow_waitlist'=>true]);
    $this->service->join($this->joiner,$this->game,['non_refundable_accepted'=>true]);
    $this->service->join(User::find(3),$this->game,['joiner_whatsapp'=>'+97455001234']);
    $this->service->cancelRequest($this->joiner,GameJoinRequest::first());
    $offer=GameJoinRequest::where('joiner_customer_id','other-uuid')->first();
    (new \App\Jobs\DeliverWaitlistWhatsapp($offer->id))->handle();
    (new \App\Jobs\DeliverWaitlistWhatsapp($offer->id))->handle();
    expect($offer->fresh()->invitation_delivery['whatsapp'])->toBe('preview')
        ->and($offer->payment_id)->toBeNull()->and($offer->status)->toBe('payment_pending')->and(Payment::count())->toBe(1);
});

it('does not open free public spots when a manually filled game loses a player',function(){
 $this->game->update(['payment_policy'=>array_merge(EventPaymentPolicy::quote('full_online',0,'QAR',0,true),['manual_only'=>true])]);
 expect(fn()=>$this->service->join($this->joiner,$this->game,[]))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
 expect(Payment::count())->toBe(0)->and(GameJoinRequest::count())->toBe(0);
});
