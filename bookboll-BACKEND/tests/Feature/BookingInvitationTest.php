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
