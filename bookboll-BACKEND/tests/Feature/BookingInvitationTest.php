<?php

use App\Http\Middleware\{RequirePaymentRelease, RequirePolicyAgreement};
use App\Models\{BusinessSupportSession, User};
use App\Services\BookingInvitations;
use App\Support\BookingPurpose;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{Auth, DB, Schema};
use Illuminate\Support\Str;

const INVITATIONS = '/api/customer/booking-invitations';

function invitationBooking(int $id, array $changes = []): array
{
    return array_replace([
        'id' => $id, 'booking_id' => "RES-$id", 'user_id' => 10,
        'checkout_reference' => 'CHK-01KH0000000000000000000001',
        'venue_id' => 20, 'listing_id' => 30, 'currency' => 'QAR',
        'date' => $id < 4 ? '2027-01-08' : '2027-01-09',
        'start_time' => $id % 3 ? '18:00:00' : '19:00:00',
        'end_time' => $id % 3 ? '19:00:00' : '20:00:00',
        'record_purpose' => BookingPurpose::SALE, 'status' => 'confirmed',
        'players' => $id % 2 ? 8 : null,
        'payment_method' => 'cash_on_arrival', 'payment_status' => 'pending',
        'financial_context' => json_encode(['operator' => 'provider', 'business_id' => 40, 'service_terms' => [
            'module' => 'booking', 'schema' => 1, 'timezone' => 'Asia/Qatar', 'version' => str_repeat('a', 64),
        ]]),
    ], $changes);
}

function privateBooking(int $id = 1): array
{
    return test()->postJson(INVITATIONS.'/free', ['booking_id' => $id])->assertOk()->json('data.link');
}

beforeEach(function () {
    config([
        'database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
        'database.connections.sqlite.foreign_key_constraints' => true,
        'cache.default' => 'array', 'activitylog.enabled' => false,
        'preview.enabled' => true, 'preview.workspace' => true, 'booking_events.invitations' => true,
        'app.key' => 'base64:'.base64_encode(random_bytes(32)),
    ]);
    DB::purge('sqlite');
    $this->travelTo(now('UTC')->setDate(2027, 1, 1)->startOfDay());
    Schema::create('users', function (Blueprint $table) {
        $table->id();
        $table->string('name')->default('Sam Booker');
        $table->string('status');
    });
    Schema::create('venues', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->integer('business_id');
        $table->decimal('latitude', 10, 7)->nullable();
        $table->decimal('longitude', 10, 7)->nullable();
    });
    Schema::create('listings', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->integer('venue_id');
    });
    Schema::create('businesses', function (Blueprint $table) {
        $table->id();
        $table->integer('owner_id');
        $table->string('status');
    });
    Schema::create('bookings', function (Blueprint $table) {
        $table->id();
        foreach (['user_id', 'venue_id', 'listing_id', 'players', 'program_id'] as $field) {
            $table->integer($field)->nullable();
        }
        foreach (['booking_id', 'checkout_reference', 'date', 'start_time', 'end_time', 'status', 'record_purpose',
            'payment_method', 'payment_status', 'currency', 'financial_context', 'creation_context', 'cancelled_at'] as $field) {
            $table->string($field)->nullable();
        }
    });
    Schema::create('payments', function (Blueprint $table) {
        $table->id();
        $table->integer('booking_id');
        $table->string('type');
        $table->string('status');
    });
    Schema::create('booking_histories', function (Blueprint $table) {
        $table->id();
        $table->integer('booking_id');
        $table->string('action');
    });
    (require database_path('migrations/2026_12_22_000003_create_booking_invitations.php'))->up();
    (require database_path('migrations/2026_12_22_000004_add_visit_identity_to_booking_guests.php'))->up();
    DB::table('users')->insert([['id' => 10, 'status' => 'active'], ['id' => 11, 'status' => 'active']]);
    DB::table('venues')->insert(['id' => 20, 'name' => 'Al Sadd', 'business_id' => 40]);
    DB::table('listings')->insert(['id' => 30, 'name' => 'Football', 'venue_id' => 20]);
    DB::table('businesses')->insert([
        ['id' => 40, 'owner_id' => 80, 'status' => 'active'],
        ['id' => 41, 'owner_id' => 81, 'status' => 'active'],
    ]);
    DB::table('bookings')->insert(array_map(fn ($id) => invitationBooking($id), range(1, 6)));
    $this->withoutMiddleware([RequirePaymentRelease::class, RequirePolicyAgreement::class])
        ->actingAs(User::findOrFail(10), 'sanctum');
});

it('shares exactly one booking directly, with no group, headcount or money', function () {
    $before = DB::table('bookings')->get()->toJson();
    $link = privateBooking();
    expect(privateBooking()['token'])->toBe($link['token'])
        ->and(privateBooking(2)['token'])->not->toBe($link['token'])
        ->and($link['booking_ids'])->toBe([1])
        ->and($link['paid_places'])->toBeNull()
        ->and(DB::table('bookings')->get()->toJson())->toBe($before);
    foreach (['places','label','approval','booking_ids','amount','owner_id'] as $key) {
        $this->postJson(INVITATIONS.'/free', ['booking_id'=>1,$key=>1])->assertUnprocessable();
    }
    $this->postJson(INVITATIONS.'/inspect', ['token'=>$link['token']])->assertOk()
        ->assertJsonPath('data.host','Sam')->assertJsonPath('data.windows.0.units',1)
        ->assertDontSee('RES-')->assertDontSee('booking_id')->assertDontSee('token')->assertDontSee('QAR');
    $this->postJson(INVITATIONS.'/inspect?token='.$link['token'])->assertNotFound();
});

it('keeps the paid draft separate from unlimited, immediate free membership', function () {
    $link = privateBooking();
    $this->postJson(INVITATIONS.'/paid-draft',['booking_id'=>1,'paid_places'=>0])->assertUnprocessable();
    $this->postJson(INVITATIONS.'/paid-draft',['booking_id'=>1,'paid_places'=>12])->assertOk()->assertJsonPath('data.paid_places',12);
    expect(privateBooking()['token'])->toBe($link['token']);
    $this->postJson(INVITATIONS.'/join',['token'=>$link['token']])->assertConflict();
    DB::table('users')->insert(array_map(fn ($id)=>['id'=>$id,'status'=>'active'],range(12,24)));
    foreach(range(11,24) as $id){
        $this->actingAs(User::findOrFail($id),'sanctum');
        $this->postJson(INVITATIONS.'/free',['booking_id'=>1])->assertNotFound();
        $this->postJson(INVITATIONS.'/join',['token'=>$link['token']])->assertOk();
    }
    $this->postJson(INVITATIONS.'/join',['token'=>$link['token']])->assertOk();
    $this->getJson(INVITATIONS.'/joined')->assertOk()->assertJsonCount(1,'data.visits')->assertDontSee('paid_places');
    $this->actingAs(User::findOrFail(10),'sanctum');
    expect(privateBooking()['claimed'])->toBe(14)->and(privateBooking()['paid_places'])->toBe(12);
    $this->postJson(INVITATIONS.'/'.$link['id'].'/pause',['version'=>1,'retry_key'=>(string)Str::uuid()])->assertOk();
    $this->actingAs(User::findOrFail(11),'sanctum');
    $this->postJson(INVITATIONS.'/join',['token'=>$link['token']])->assertNotFound();
    $this->getJson(INVITATIONS.'/joined')->assertOk()->assertJsonCount(1,'data.visits');
    DB::table('bookings')->delete();
    foreach(['booking_invitation_guests','booking_invitation_requests','booking_invitations','payments'] as $table)
        expect(DB::table($table)->count())->toBe(0);
});

it('gates private access by preview workspace, business, status and owner',function(){
    $this->postJson(INVITATIONS.'/free',['booking_id'=>1,'brand_owner'=>'81'])->assertNotFound();
    $this->postJson(INVITATIONS.'/free',['booking_id'=>1,'brand_owner'=>'80'])->assertOk();
    DB::table('bookings')->whereIn('id',[2,3])->update(['status'=>'pending']);
    DB::table('payments')->insert(['booking_id'=>3,'type'=>'deposit','status'=>'paid']);
    $this->postJson(INVITATIONS.'/free',['booking_id'=>2])->assertConflict();
    privateBooking(3);
    $link=privateBooking();
    request()->attributes->set('business_support_session',new BusinessSupportSession);
    expect(fn()=>app(BookingInvitations::class)->free(['booking_id'=>1]))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
    request()->attributes->remove('business_support_session');
    config(['booking_events.invitations'=>false]);
    $this->postJson(INVITATIONS.'/free',['booking_id'=>1])->assertNotFound();
    $this->postJson(INVITATIONS.'/inspect',['token'=>$link['token']])->assertNotFound();
});

it('preserves event attendance and sibling links when one credential is paused, resumed or replaced', function () {
    $link = privateBooking(1);
    $sibling = privateBooking(2);
    DB::table('booking_invitations')->where('id', $link['id'])->update(['claimed' => 7]);
    $path = INVITATIONS.'/'.$link['id'];
    $inspect = INVITATIONS.'/inspect';
    $key = ['version' => 1, 'retry_key' => (string) Str::uuid()];
    $this->postJson("$path/pause", $key)->assertOk()->assertJsonPath('data.link.status', 'paused')
        ->assertJsonPath('data.link.token', null)->assertJsonPath('data.link.version', 2);
    $this->postJson("$path/pause", $key)->assertOk()->assertJsonPath('data.link.version', 2);
    $this->postJson($inspect, ['token' => $link['token']])->assertNotFound();
    $this->postJson("$path/resume", $key)->assertConflict();
    $this->postJson("$path/resume", ['version' => 2, 'retry_key' => (string) Str::uuid()])->assertOk()
        ->assertJsonPath('data.link.version', 3)->assertJsonPath('data.link.token', $link['token']);
    $this->postJson($inspect, ['token' => $link['token']])->assertOk();
    $request = ['version' => 3, 'retry_key' => (string) Str::uuid()];
    $current = $this->postJson("$path/replace", $request)->assertOk()
        ->assertJsonPath('data.link.version', 4)->assertJsonPath('data.link.claimed', 7)->json('data.link');
    $this->postJson("$path/replace", $request)->assertOk()->assertJsonPath('data.link', $current);
    $this->postJson("$path/replace", ['version' => 3, 'retry_key' => (string) Str::uuid()])->assertConflict();
    expect($current['id'])->toBe($link['id'])->and($current['token'])->not->toBe($link['token'])
        ->and(DB::table('booking_invitations')->sum('claimed'))->toBe(7);
    $this->postJson($inspect, ['token' => $link['token']])->assertNotFound();
    foreach ([$sibling, $current] as $active) {
        $this->postJson($inspect, ['token' => $active['token']])->assertOk()
            ->assertJsonPath('data.windows', $active['windows']);
    }
});

it('closes the full offer after any selected visit changes without breaking unrelated visits', function (array $changes) {
    $link = privateBooking(1);
    $other = privateBooking(5);
    DB::table('bookings')->where('id', 1)->update($changes);
    $this->postJson(INVITATIONS.'/inspect', ['token' => $link['token']])->assertNotFound()
        ->assertDontSee('Al Sadd')->assertDontSee('Private team');
    $this->postJson(INVITATIONS.'/inspect', ['token' => $other['token']])->assertOk();
    $this->postJson(INVITATIONS.'/'.$link['id'].'/replace', [
        'version' => 1, 'retry_key' => (string) Str::uuid(),
    ])->assertStatus(isset($changes['user_id']) ? 404 : 409);
})->with([
    'transfer' => [['user_id' => 11]],
    'cancellation' => [['status' => 'cancelled']],
    'changed day' => [['date' => '2027-01-10']],
    'changed window' => [['end_time' => '22:00:00']],
    'blocked' => [['record_purpose' => BookingPurpose::BLOCK]],
]);

it('prices one booking for every uninterrupted court, applying each extension independently', function (array $counts, array $totals) {
    Schema::create('special_days', function(Blueprint $t) {
        $t->id(); $t->integer('venue_id'); $t->integer('listing_id'); $t->string('status'); $t->date('date');
    });
    $listing=(new \App\Models\Listing)->forceFill(['id'=>30,'venue_id'=>20,'listing_type'=>'per_space',
        'base_price'=>100,'extension_pricing'=>'percent','extension_value'=>20]);
    $listing->setRelation('pricingGroups',new \Illuminate\Database\Eloquent\Collection());
    $windows=[];
    foreach($counts as $hour=>$count) if($count) $windows[]=['date'=>'2027-01-08','start_time'=>(10+$hour).':00',
        'end_time'=>(11+$hour).':00','slot_count'=>$count];
    $quote=app(\App\Services\CustomerBookingQuoteService::class)->quoteSlots($listing,$windows);
    expect(array_column($quote['slots'],'subtotal'))->toEqual($totals)
        ->and($quote['booking_count'])->toBe(count($totals));
    foreach ($quote['slots'] as $slot) {
        if($slot['subtotal']>100)expect($slot['session_pricing']['saved'])->toEqual(20)
            ->and($slot['session_pricing']['percent'])->toEqual(20)
            ->and($slot['session_pricing']['after'])->toEqual($slot['subtotal']);
    }
})->with([
    [[2,2],[180,180]], [[2,1],[180,100]], [[1,2],[180,100]], [[1,1,1],[280]], [[1,0,1],[100,100]],
]);

it('keeps the joined visit in the guest account at the door and after play, but closes new joins', function () {
    $link = privateBooking();
    $this->actingAs(User::findOrFail(11), 'sanctum');
    $this->postJson(INVITATIONS.'/join', ['token' => $link['token']])->assertOk();
    $this->travelTo(now('Asia/Qatar')->setDate(2027, 1, 8)->setTime(18, 5));
    $this->postJson(INVITATIONS.'/inspect', ['token' => $link['token']])->assertNotFound();
    $this->getJson(INVITATIONS.'/joined')->assertOk()->assertJsonCount(1, 'data.visits');
    $this->travelTo(now('Asia/Qatar')->setDate(2027, 1, 9)->startOfDay());
    DB::table('bookings')->where('id', 1)->update(['status' => 'completed']);
    $this->getJson(INVITATIONS.'/joined')->assertOk()->assertJsonCount(1, 'data.visits');
    DB::table('bookings')->where('id', 1)->update(['status' => 'cancelled']);
    $this->getJson(INVITATIONS.'/joined')->assertOk()->assertJsonCount(0, 'data.visits');
});

it('keeps guests who joined before visit identifiers were introduced', function () {
    $migration = require database_path('migrations/2026_12_22_000004_add_visit_identity_to_booking_guests.php');
    $migration->down();
    $link = privateBooking();
    DB::table('booking_invitation_guests')->insert([
        'invitation_id' => $link['id'], 'user_id' => 11, 'joined_at' => now(),
    ]);
    DB::table('booking_invitations')->where('id', $link['id'])->update(['claimed' => 1]);
    $migration->up();
    $this->actingAs(User::findOrFail(11), 'sanctum');
    $visit = $this->getJson(INVITATIONS.'/joined')->assertOk()->assertJsonCount(1, 'data.visits')
        ->assertJsonPath('data.visits.0.admission', 'free')->json('data.visits.0.visit_id');
    expect(Str::isUuid($visit))->toBeTrue();
    $this->postJson(INVITATIONS.'/status', ['token' => $link['token']])->assertJsonPath('data.visit_id', $visit);
    $this->postJson(INVITATIONS.'/leave', ['visit_id' => $visit])->assertOk();
    $this->getJson(INVITATIONS.'/joined')->assertOk()->assertJsonCount(0, 'data.visits');
});

it('serves one private roster per booking only to its owner and never creates a link on read', function () {
    $roster = INVITATIONS.'/roster';
    $this->postJson($roster, ['booking_id' => 1])->assertOk()
        ->assertJsonCount(0, 'data.players')->assertJsonPath('data.counts.total', 0);
    expect(DB::table('booking_invitations')->count())->toBe(0);
    $link = privateBooking();
    $this->postJson(INVITATIONS.'/status', ['token' => $link['token']])->assertJsonPath('data.status', 'owner')
        ->assertDontSee('players')->assertDontSee('RES-1');
    $this->postJson($roster, ['booking_id' => 1, 'brand_owner' => '81'])->assertNotFound();
    $this->postJson($roster, ['booking_id' => 1, 'user_id' => 10])->assertUnprocessable();
    DB::table('users')->where('id', 11)->update(['name' => 'Maya Guest']);
    $this->actingAs(User::findOrFail(11), 'sanctum');
    $this->postJson($roster, ['booking_id' => 1])->assertNotFound();
    $this->postJson(INVITATIONS.'/join', ['token' => $link['token']])->assertOk();
    $this->postJson($roster, ['booking_id' => 1])->assertNotFound()->assertDontSee('Maya');
    $this->actingAs(User::findOrFail(10), 'sanctum');
    $this->postJson($roster, ['booking_id' => 2])->assertOk()->assertJsonCount(0, 'data.players');
    $payload = $this->postJson($roster, ['booking_id' => 1, 'brand_owner' => '80'])->assertOk()
        ->assertJsonPath('data.players.0.name', 'Maya Guest')->assertJsonPath('data.players.0.admission', 'free')
        ->assertJsonPath('data.counts.free', 1)->assertJsonPath('data.counts.paid', 0)
        ->assertDontSee('QAR')->assertDontSee('token')->assertDontSee('RES-1')->json('data');
    expect(array_keys($payload['players'][0]))->toBe(['name', 'admission', 'joined_at']);
    DB::table('users')->where('id', 11)->update(['name' => 'player@example.org']);
    $this->postJson($roster, ['booking_id' => 1])->assertOk()->assertJsonPath('data.players.0.name', '');
    DB::table('users')->where('id', 11)->update(['status' => 'inactive']);
    $this->postJson($roster, ['booking_id' => 1])->assertOk()->assertJsonCount(0, 'data.players');
    DB::table('bookings')->where('id', 1)->update(['user_id' => 11]);
    $this->postJson($roster, ['booking_id' => 1])->assertNotFound();
    DB::table('users')->where('id', 11)->update(['status' => 'active']);
    $this->actingAs(User::findOrFail(11), 'sanctum');
    $this->postJson($roster, ['booking_id' => 1])->assertConflict();
    $this->getJson(INVITATIONS.'/joined')->assertJsonCount(0, 'data.visits');
});

it('returns the signed-in guest to the same visit and hides unavailable details', function () {
    $link = privateBooking();
    $inspect = INVITATIONS.'/inspect';
    $status = INVITATIONS.'/status';
    $join = INVITATIONS.'/join';
    $credential = ['token' => $link['token']];
    $guest = User::findOrFail(11);
    DB::table('venues')->where('id', 20)->update(['latitude' => 25.28, 'longitude' => 51.52]);
    $this->postJson($inspect, $credential)->assertOk()->assertDontSee('directions_url');
    $this->postJson($status.'?token='.$link['token'])->assertUnprocessable();
    $this->postJson($status, $credential + ['user_id' => 11])->assertUnprocessable();
    $this->actingAs($guest, 'sanctum');
    $this->postJson($status, $credential)->assertOk()->assertJsonPath('data.status', 'open')
        ->assertDontSee('directions_url')->assertDontSee('visit_id')->assertDontSee('players');
    $visit = $this->postJson($join, $credential)->assertOk()->assertJsonPath('data.can_leave', true)
        ->assertJsonPath('data.directions_url', 'https://www.google.com/maps/search/?api=1&query=25.2800000,51.5200000')
        ->assertDontSee('booking_id')->assertDontSee('RES-1')->assertDontSee('token')->json('data.visit_id');
    expect(Str::isUuid($visit))->toBeTrue();
    $this->postJson($join, $credential)->assertOk()->assertJsonPath('data.visit_id', $visit);
    $this->postJson($status, $credential)->assertOk()->assertJsonPath('data.status', 'joined')
        ->assertJsonPath('data.visit_id', $visit);
    $this->actingAs(User::findOrFail(10), 'sanctum');
    $path = INVITATIONS.'/'.$link['id'];
    $this->postJson($path.'/pause', ['version' => 1, 'retry_key' => (string) Str::uuid()])->assertOk();
    $this->postJson($inspect, $credential)->assertNotFound()->assertJsonPath('data.reason', 'paused')
        ->assertDontSee('Sam')->assertDontSee('Al Sadd');
    $this->actingAs($guest, 'sanctum');
    $this->postJson($status, $credential)->assertOk()->assertJsonPath('data.status', 'joined')
        ->assertJsonPath('data.visit_id', $visit);
    DB::table('users')->insert(['id' => 12, 'status' => 'active']);
    $this->actingAs(User::findOrFail(12), 'sanctum');
    $this->postJson($status, $credential)->assertJsonPath('data.status', 'paused')
        ->assertDontSee('Sam')->assertDontSee('Al Sadd')->assertDontSee($visit);
    $this->actingAs(User::findOrFail(10), 'sanctum');
    $this->postJson($path.'/resume', ['version' => 2, 'retry_key' => (string) Str::uuid()])->assertOk();
    $next = $this->postJson($path.'/replace', ['version' => 3, 'retry_key' => (string) Str::uuid()])
        ->assertOk()->json('data.link.token');
    $this->actingAs($guest, 'sanctum');
    $this->postJson($status, $credential)->assertJsonPath('data.status', 'unavailable')
        ->assertDontSee('Sam')->assertDontSee('Al Sadd')->assertDontSee($visit);
    $this->postJson($status, ['token' => $next])->assertJsonPath('data.visit_id', $visit);
    $this->getJson(INVITATIONS.'/joined')->assertJsonPath('data.visits.0.visit_id', $visit);
    $this->travelTo(now('Asia/Qatar')->setDate(2027, 1, 8)->setTime(18, 0));
    $this->postJson($inspect, ['token' => $next])->assertNotFound()->assertJsonPath('data.reason', 'expired')
        ->assertDontSee('Sam')->assertDontSee('Al Sadd');
    $this->postJson($status, ['token' => $next])->assertJsonPath('data.status', 'joined')
        ->assertJsonPath('data.can_leave', false);
    $this->postJson(INVITATIONS.'/leave', ['visit_id' => $visit])->assertConflict();
    $this->actingAs(User::findOrFail(12), 'sanctum');
    $this->postJson($status, ['token' => $next])->assertJsonPath('data.status', 'expired')->assertDontSee('Sam');
    $this->actingAs(User::findOrFail(10), 'sanctum');
    $this->postJson(INVITATIONS.'/roster', ['booking_id' => 1])->assertOk()->assertJsonPath('data.counts.free', 1);
    $this->postJson(INVITATIONS.'/free', ['booking_id' => 1])->assertConflict();
});

it('withdraws only the signed-in free participant and protects a subsequent rejoin against stale retries', function () {
    $link = privateBooking();
    $secondCourt = privateBooking(2);
    $join = INVITATIONS.'/join';
    $leave = INVITATIONS.'/leave';
    $guest = User::findOrFail(11);
    $host = User::findOrFail(10);
    $this->actingAs($guest, 'sanctum');
    $first = $this->postJson($join, ['token' => $link['token']])->json('data.visit_id');
    $other = $this->postJson($join, ['token' => $secondCourt['token']])->json('data.visit_id');
    expect($first)->not->toBe($other);
    $data = ['visit_id' => $first];
    $this->actingAs($host, 'sanctum');
    $this->postJson($leave, $data)->assertNotFound();
    $this->actingAs($guest, 'sanctum');
    $this->postJson($leave, $data + ['user_id' => 10])->assertUnprocessable();
    $this->postJson($leave, $data)->assertOk()->assertJsonPath('data.left', true);
    $this->postJson($leave, $data)->assertOk();
    $this->getJson(INVITATIONS.'/joined')->assertJsonCount(1, 'data.visits')->assertJsonPath('data.visits.0.visit_id', $other);
    $this->actingAs($host, 'sanctum');
    expect(privateBooking()['claimed'])->toBe(0)->and(privateBooking(2)['claimed'])->toBe(1);
    $this->postJson(INVITATIONS.'/roster', ['booking_id' => 1])->assertJsonCount(0, 'data.players');
    $this->actingAs($guest, 'sanctum');
    $new = $this->postJson($join, ['token' => $link['token']])->assertOk()->json('data.visit_id');
    expect($new)->not->toBe($first);
    $this->postJson($leave, $data)->assertNotFound();
    $this->getJson(INVITATIONS.'/joined')->assertJsonCount(2, 'data.visits');
    expect(DB::table('booking_invitation_guests')->count())->toBe(2)
        ->and(DB::table('payments')->count())->toBe(0);
});

it('does not downgrade a protected paid participant or disclose the roster to a paid player', function () {
    $link = privateBooking();
    // This is the handoff from a verified rehearsal. The guest cannot supply admission.
    $visit = DB::transaction(fn () => app(BookingInvitations::class)->admitLocked(
        \App\Models\BookingInvitation::lockForUpdate()->findOrFail($link['id']), 11, 'paid'
    ));
    expect($visit['admission'])->toBe('paid')->and($visit['can_leave'])->toBeFalse()
        ->and(privateBooking()['claimed'])->toBe(0);
    $this->postJson(INVITATIONS.'/roster', ['booking_id' => 1])->assertOk()
        ->assertJsonPath('data.counts.paid', 1)->assertJsonPath('data.counts.free', 0);
    $data = ['visit_id' => $visit['visit_id']];
    $this->postJson(INVITATIONS.'/leave', $data)->assertNotFound();
    $this->actingAs(User::findOrFail(11), 'sanctum');
    $this->postJson(INVITATIONS.'/leave', $data)->assertConflict();
    $this->postJson(INVITATIONS.'/roster', ['booking_id' => 1])->assertNotFound();
    $this->postJson(INVITATIONS.'/join', ['token' => $link['token'], 'admission' => 'paid'])->assertUnprocessable();
    $this->postJson(INVITATIONS.'/join', ['token' => $link['token']])->assertConflict();
    $this->postJson(INVITATIONS.'/status', ['token' => $link['token']])
        ->assertJsonPath('data.status', 'joined')->assertJsonPath('data.admission', 'paid');
    $this->getJson(INVITATIONS.'/joined')->assertJsonCount(1, 'data.visits')
        ->assertJsonPath('data.visits.0.admission', 'paid')->assertJsonPath('data.visits.0.can_leave', false);
});

it('preserves paid places when a host edits the draft after admission', function () {
    DB::table('users')->insert(['id' => 12, 'status' => 'active']);
    $this->postJson(INVITATIONS.'/paid-draft', ['booking_id' => 1, 'paid_places' => 3])->assertOk();
    $link = privateBooking();
    DB::transaction(function () use ($link) {
        $locked = \App\Models\BookingInvitation::lockForUpdate()->findOrFail($link['id']);
        foreach ([11, 12] as $id) {
            app(BookingInvitations::class)->admitLocked($locked, $id, 'paid');
        }
    });
    $this->postJson(INVITATIONS.'/paid-draft', ['booking_id' => 1, 'paid_places' => 1])->assertConflict();
    expect(privateBooking()['paid_places'])->toBe(3);
    $this->postJson(INVITATIONS.'/paid-draft', ['booking_id' => 1, 'paid_places' => 2])->assertOk();
    $this->postJson(INVITATIONS.'/roster', ['booking_id' => 1])->assertJsonPath('data.counts.paid', 2);
});

it('charges only isolated test funds, protects paid places and admits exactly one winner independently of free visits', function () {
    (require database_path('migrations/2026_12_22_000005_create_invitation_rehearsal_payments.php'))->up();
    DB::table('listings')->update(['name' => 'QA Invitation Courts abcdef12']);
    DB::table('users')->insert([['id'=>12, 'status'=>'active'], ['id'=>13, 'status'=>'active']]);
    $api = INVITATIONS.'/rehearsal/';
    $this->postJson($api.'offer',['booking_id'=>1])->assertNotFound();
    $this->postJson(INVITATIONS.'/paid-draft',['booking_id'=>1,'paid_places'=>1])->assertOk();
    $private = privateBooking();
    $offer = $this->postJson($api.'offer',['booking_id'=>1])->assertOk()->json('data.offer');
    $this->actingAs(User::find(11), 'sanctum');
    $this->postJson($api.'review', compact('offer'))->assertNotFound();
    $this->postJson(INVITATIONS.'/join',['token'=>$private['token']])->assertOk();
    $qa = function ($id) {
        $player = User::find($id);
        $player->email = 'qa-b05-'.str_repeat('a', 24).'@example.org';
        $this->actingAs($player, 'sanctum');
    };
    $charge = ['offer'=>$offer, 'accepted'=>true,'amount_minor'=>5000,'currency'=>'QAR'];
    foreach ([12,13] as $id) {
        $qa($id);
        $this->postJson($api.'pay',$charge)->assertConflict();
        $this->postJson($api.'review', compact('offer'))->assertOk()->assertJsonPath('data.balance_minor',5000);
    }
    foreach ([['accepted'=>false],['amount_minor'=>10],['currency'=>'AUD'],['user_id'=>10]] as $change) {
        $this->postJson($api.'pay',$change+$charge)->assertUnprocessable();
    }
    $paid = $this->postJson($api.'pay',$charge)->assertOk()->assertJsonPath('data.admission','paid')
        ->assertJsonPath('data.balance_minor',0)->json('data');
    $this->postJson($api.'pay',$charge)->assertOk()->assertJsonPath('data.receipt',$paid['receipt']);
    $this->postJson(INVITATIONS.'/leave',['visit_id'=>$paid['visit_id']])->assertConflict();
    $qa(12);
    $this->postJson($api.'pay',$charge)->assertConflict();
    expect(DB::table('invitation_test_receipts')->count())->toBe(1)
        ->and((int)DB::table('invitation_test_funds')->sum('balance_minor'))->toBe(5000)
        ->and(DB::table('payments')->count())->toBe(0);
    $this->actingAs(User::find(10), 'sanctum');
    $this->postJson(INVITATIONS.'/roster',['booking_id'=>1])->assertJsonPath('data.counts',['free'=>1,'paid'=>1,'total'=>2]);
    DB::table('bookings')->where('id',1)->delete();
    expect(DB::table('invitation_test_receipts')->count())->toBe(0)
        ->and(DB::table('invitation_test_funds')->count())->toBe(0);
});

it('uses one immutable, same-day game for all the courts in a new checkout', function(){
    DB::table('bookings')->whereIn('id',[1,2,3])->update(['creation_context'=>json_encode(['game_size'=>3])]);
    DB::table('bookings')->whereIn('id',[4,5,6])->update(['checkout_reference'=>null]);
    $link=privateBooking(3);
    expect($link['booking_ids'])->toBe([1,2,3])->and(array_column($link['windows'],'units'))->toBe([2,1])
        ->and(privateBooking(2)['token'])->toBe($link['token']);
    $this->postJson(INVITATIONS.'/free',['booking_id'=>1,'booking_ids'=>[1,2]])->assertUnprocessable();
    $this->postJson(INVITATIONS.'/paid-draft',['booking_id'=>2,'paid_places'=>20])->assertOk();
    expect(privateBooking(1)['paid_places'])->toBe(20);
    $this->actingAs(User::find(11),'sanctum');
    $this->postJson(INVITATIONS.'/join',['token'=>$link['token']])->assertOk();
    $this->postJson(INVITATIONS.'/join',['token'=>$link['token']])->assertOk();
    $this->getJson(INVITATIONS.'/joined')->assertJsonCount(1,'data.visits')->assertJsonCount(2,'data.visits.0.windows');
    $this->actingAs(User::find(10),'sanctum');
    $this->postJson(INVITATIONS.'/roster',['booking_id'=>2])->assertOk()->assertJsonPath('data.counts.total',1);
    DB::table('bookings')->where('id',3)->update(['date'=>'2027-01-09']);
    $this->postJson(INVITATIONS.'/free',['booking_id'=>1])->assertConflict();
    $this->actingAs(User::find(11),'sanctum');
    $this->postJson(INVITATIONS.'/join',['token'=>$link['token']])->assertNotFound();
    $this->getJson(INVITATIONS.'/joined')->assertJsonCount(0,'data.visits');
});

it('refuses partial or mixed-date games before creating invitations',function(){
    DB::table('bookings')->update(['creation_context'=>json_encode(['game_size'=>6])]);
    $this->postJson(INVITATIONS.'/free',['booking_id'=>1])->assertConflict();
    DB::table('bookings')->where('id',6)->update(['user_id'=>11]);
    $this->postJson(INVITATIONS.'/free',['booking_id'=>1])->assertConflict();
    $this->postJson(INVITATIONS.'/free',['booking_id'=>6])->assertNotFound();
    expect(DB::table('booking_invitations')->count())->toBe(0);
});
