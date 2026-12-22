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

function invitationReview(array $changes = []): array
{
    $id = $changes['booking_id'] ?? 1;
    $revision = test()->getJson(INVITATIONS."?booking_id=$id")->assertOk()->json('data.revision');
    $draft = array_replace([
        'booking_id' => $id, 'revision' => $revision, 'booking_ids' => range(1, 6),
        'grouping' => 'together', 'places' => 12, 'approval' => 'manual', 'label' => 'Private team',
    ], $changes);
    $review = test()->postJson(INVITATIONS.'/review', $draft)->assertOk()
        ->assertDontSee('"token"', false)->json('data');
    $draft['revision'] = $review['revision'];
    $draft['retry_key'] = (string) Str::uuid();

    return $draft;
}

function invitationCreate(array $changes = []): array
{
    return test()->postJson(INVITATIONS, invitationReview($changes))->assertOk()->json('data.links');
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

it('creates one, two or six offers for the same six units without multiplying shared places', function () {
    $before = DB::table('bookings')->get()->toJson();
    $draft = invitationReview();
    expect(DB::table('booking_invitations')->count())->toBe(0);
    $result = $this->postJson(INVITATIONS, $draft)->assertOk()->assertJsonCount(1, 'data.links')
        ->assertJsonPath('data.links.0.places', 12)->assertJsonPath('data.links.0.status', 'active')
        ->assertJsonPath('data.links.0.booking_ids', range(1, 6))->json('data');
    expect(array_column($result['links'][0]['windows'], 'units'))->toBe([2, 1, 2, 1]);
    $this->postJson(INVITATIONS, $draft)->assertOk()->assertJsonPath('data', $result);
    $this->postJson(INVITATIONS, array_replace($draft, ['places' => 20]))->assertConflict();
    expect(invitationCreate(['grouping' => 'date']))->toHaveCount(2);
    $six = invitationCreate(['grouping' => 'booking', 'approval' => 'automatic']);
    expect(array_unique(array_column($six, 'token')))->toHaveCount(6)
        ->and(array_unique(array_column($six, 'label')))->toHaveCount(6)
        ->and(DB::table('booking_invitations')->count())->toBe(9)
        ->and(DB::table('booking_invitation_windows')->count())->toBe(4)
        ->and(DB::table('booking_invitation_windows')->pluck('places')->unique()->all())->toBe([12])
        ->and(DB::table('bookings')->get()->toJson())->toBe($before);
    $this->getJson(INVITATIONS.'?booking_id=6')->assertOk()->assertJsonCount(9, 'data.links')
        ->assertJsonPath('data.bookings.0.places', 12);
    DB::table('bookings')->delete();
    foreach (['booking_invitations', 'booking_invitation_requests', 'booking_invitation_windows'] as $table) {
        expect(DB::table($table)->count())->toBe(0);
    }
});

it('permits anonymous body-only inspection of the exact selected windows without private fields or booking controls', function () {
    $link = invitationCreate(['booking_ids' => [1, 2, 6]])[0];
    $token = $link['token'];
    expect(DB::table('booking_invitations')->value('token'))->not->toBe($token);
    DB::table('bookings')->insert(invitationBooking(7));
    DB::table('bookings')->where('id', 3)->update(['status' => 'cancelled']);
    Auth::forgetGuards();
    $this->getJson(INVITATIONS.'?booking_id=1')->assertUnauthorized();
    $this->postJson(INVITATIONS, [])->assertUnauthorized();
    $this->postJson(INVITATIONS.'/inspect', compact('token'))->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonPath('data', ['host' => 'Sam', 'approval' => 'manual', 'windows' => [
            ['date' => '2027-01-08', 'start_time' => '18:00:00', 'end_time' => '19:00:00',
                'end_date' => '2027-01-08', 'timezone' => 'Asia/Qatar', 'venue' => 'Al Sadd', 'listing' => 'Football', 'units' => 2],
            ['date' => '2027-01-09', 'start_time' => '19:00:00', 'end_time' => '20:00:00',
                'end_date' => '2027-01-09', 'timezone' => 'Asia/Qatar', 'venue' => 'Al Sadd', 'listing' => 'Football', 'units' => 1],
        ]])->assertDontSee($token)->assertDontSee('Private team')->assertDontSee('RES-');
    $this->postJson(INVITATIONS.'/inspect?token='.$token)->assertNotFound();
    $this->postJson(INVITATIONS.'/inspect', compact('token') + ['booking_ids' => [1]])->assertNotFound();
    $this->postJson(INVITATIONS.'/inspect', ['token' => str_repeat('1', 64)])->assertNotFound();
});

it('explains 100 mixed units, accepts a settled deposit and never exposes a foreign booking', function () {
    DB::table('bookings')->insert(array_map(fn ($id) => invitationBooking($id), range(7, 100)));
    DB::table('bookings')->insert(invitationBooking(101, ['user_id' => 11]));
    DB::table('bookings')->where('id', 5)->update(['status' => 'cancelled']);
    DB::table('bookings')->whereIn('id', [20, 21])->update(['status' => 'pending']);
    DB::table('payments')->insert(['booking_id' => 21, 'type' => 'deposit', 'status' => 'paid']);
    DB::table('bookings')->where('id', 50)->update(['record_purpose' => BookingPurpose::BLOCK]);
    DB::table('booking_histories')->insert(['booking_id' => 75, 'action' => 'user_changed']);
    $order = $this->getJson(INVITATIONS.'?booking_id=100')->assertOk()->assertJsonCount(100, 'data.bookings')
        ->assertDontSee('RES-101')->assertDontSee('financial_context')->assertDontSee('checkout_reference')->json('data');
    expect(array_filter(array_column($order['bookings'], 'reason', 'id')))->toEqual([
        5 => 'cancelled', 20 => 'pending', 50 => 'not_reservation', 75 => 'transferred',
    ]);
    $ids = array_column(array_filter($order['bookings'], fn ($row) => ! $row['reason']), 'id');
    $draft = invitationReview(['booking_ids' => $ids, 'grouping' => 'booking']);
    $this->postJson(INVITATIONS, $draft)->assertOk()->assertJsonCount(96, 'data.links');
    $this->getJson(INVITATIONS.'?booking_id=101')->assertNotFound();
    $review = $draft;
    unset($review['retry_key']);
    $review['revision'] = $this->getJson(INVITATIONS.'?booking_id=1')->json('data.revision');
    foreach ([5, 20, 50, 75, 101] as $id) {
        $this->postJson(INVITATIONS.'/review', array_replace($review, ['booking_ids' => [1, $id]]))->assertConflict();
    }
    DB::table('payments')->update(['status' => 'refunded']);
    $current = $this->getJson(INVITATIONS.'?booking_id=21')->assertOk()->json('data.bookings');
    expect(array_column($current, 'reason', 'id')[21])->toBe('pending');
});

it('rejects stale reviews, changed scope, payment parameters and partial schedules atomically', function () {
    $draft = invitationReview(['grouping' => 'booking']);
    foreach ([
        ['booking_ids' => [1, 2]], ['approval' => 'automatic'], ['label' => 'Changed'],
        ['grouping' => 'date'], ['places' => 20], ['brand_owner' => '80'],
    ] as $changes) {
        $this->postJson(INVITATIONS, array_replace($draft, $changes))->assertConflict();
    }
    foreach ([
        ['booking_ids' => [1, 1]], ['places' => 0], ['price' => 1], ['access' => 'paid'],
        ['owner_id' => 11], ['approval' => 'paid'], ['grouping' => 'unknown'], ['retry_key' => 'a'],
    ] as $changes) {
        $this->postJson(INVITATIONS, array_replace($draft, $changes))->assertUnprocessable();
    }
    DB::table('bookings')->where('id', 6)->update(['date' => '2027-01-10']);
    $this->postJson(INVITATIONS, $draft)->assertConflict();
    foreach (['booking_invitations', 'booking_invitation_requests', 'booking_invitation_windows'] as $table) {
        expect(DB::table($table)->count())->toBe(0);
    }
});

it('enforces the authenticated booking owner, provider scope, support restrictions and preview switches', function () {
    $link = invitationCreate()[0];
    $path = INVITATIONS.'/'.$link['id'].'/replace';
    $request = ['version' => 1, 'retry_key' => (string) Str::uuid()];
    $this->getJson(INVITATIONS.'?booking_id=1&brand_owner=80')->assertOk();
    $this->getJson(INVITATIONS.'?booking_id=1&brand_owner=81')->assertNotFound();
    $this->postJson($path, $request + ['brand_owner' => '81'])->assertNotFound();
    $this->actingAs(User::findOrFail(11), 'sanctum');
    $this->getJson(INVITATIONS.'?booking_id=1')->assertNotFound();
    $this->postJson($path, $request)->assertNotFound();
    $this->actingAs(User::findOrFail(10), 'sanctum');
    request()->attributes->set('business_support_session', new BusinessSupportSession);
    expect(fn () => app(BookingInvitations::class)->index(['booking_id' => 1]))
        ->toThrow(fn (\Symfony\Component\HttpKernel\Exception\HttpException $e) => expect($e->getStatusCode())->toBe(403));
    request()->attributes->remove('business_support_session');
    foreach (['booking_events.invitations', 'preview.workspace', 'preview.enabled'] as $flag) {
        config([$flag => false]);
        // The existing read-only snapshot middleware only allows its dedicated administrator.
        $status = $flag === 'preview.workspace' ? 401 : 404;
        $this->getJson(INVITATIONS.'?booking_id=1')->assertStatus($status);
        $this->postJson(INVITATIONS.'/inspect', ['token' => $link['token']])->assertStatus($status);
        config([$flag => true]);
    }
    $this->postJson(INVITATIONS.'/inspect', ['token' => $link['token']])->assertOk();
    DB::table('users')->where('id', 10)->update(['status' => 'blocked']);
    $this->postJson(INVITATIONS.'/inspect', ['token' => $link['token']])->assertNotFound();
});

it('preserves shared use and sibling links when one credential is paused, resumed or replaced', function () {
    $link = invitationCreate(['booking_ids' => [1, 3, 6]])[0];
    $sibling = invitationCreate(['booking_ids' => [2]])[0];
    $duplicate = invitationCreate(['booking_ids' => [1, 3, 6], 'approval' => 'automatic'])[0];
    expect($duplicate['token'])->not->toBe($link['token']);
    DB::table('booking_invitation_windows')->where('anchor_booking_id', 1)->update(['claimed' => 7]);
    $order = $this->getJson(INVITATIONS.'?booking_id=2')->assertOk()->json('data');
    expect(array_column($order['links'], 'claimed'))->toBe([7, 7, 7]);
    $this->postJson(INVITATIONS.'/review', [
        'booking_id' => 1, 'booking_ids' => [1, 2], 'revision' => $order['revision'],
        'grouping' => 'together', 'places' => 20, 'approval' => 'automatic', 'label' => 'Players',
    ])->assertConflict();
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
        ->and(DB::table('booking_invitation_windows')->sum('claimed'))->toBe(7);
    $this->postJson($inspect, ['token' => $link['token']])->assertNotFound();
    foreach ([$sibling, $duplicate, $current] as $active) {
        $this->postJson($inspect, ['token' => $active['token']])->assertOk()
            ->assertJsonPath('data.windows', $active['windows']);
    }
});

it('closes the full offer after any selected visit changes without breaking unrelated visits', function (array $changes) {
    $link = invitationCreate(['booking_ids' => [1, 6]])[0];
    $other = invitationCreate(['booking_ids' => [5]])[0];
    DB::table('bookings')->where('id', 6)->update($changes);
    $this->postJson(INVITATIONS.'/inspect', ['token' => $link['token']])->assertNotFound()
        ->assertDontSee('Al Sadd')->assertDontSee('Private team');
    $this->postJson(INVITATIONS.'/inspect', ['token' => $other['token']])->assertOk();
    $this->getJson(INVITATIONS.'?booking_id=1')->assertOk()->assertDontSee($link['token']);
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

it('keeps legacy rows individual and uses venue-local start for expiration', function () {
    DB::table('bookings')->update(['checkout_reference' => null]);
    $this->getJson(INVITATIONS.'?booking_id=1')->assertOk()->assertJsonCount(1, 'data.bookings');
    $link = invitationCreate(['booking_ids' => [1]])[0];
    $this->travelTo(now('UTC')->setDate(2027, 1, 8)->setTime(15, 0));
    $this->postJson(INVITATIONS.'/inspect', ['token' => $link['token']])->assertNotFound();
    $this->getJson(INVITATIONS.'?booking_id=1')->assertOk()->assertJsonPath('data.bookings.0.reason', 'past')
        ->assertJsonPath('data.links.0.status', 'unavailable')->assertJsonPath('data.links.0.token', null);
});
