<?php

use App\Models\{Business, BusinessSupportSession, GameJoinRequest, HostedGame, User};
use App\Services\{BookingEventSchedules, EventJoinPaymentService};
use App\Support\{BookingPurpose, EventPaymentAllocation};
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};
use Symfony\Component\HttpKernel\Exception\HttpException;

function bookingEventUnit(int $id, string $date = '2027-01-08', int $start = 18): array
{
    return [
        'id' => $id,
        'checkout_reference' => 'CHK-01KH0000000000000000000001',
        'venue_id' => 21, 'listing_id' => 31, 'user_id' => 11,
        'date' => $date, 'start_time' => "$start:00:00", 'end_time' => ($start + 1).':00:00',
        'status' => 'confirmed', 'record_purpose' => BookingPurpose::SALE,
        'payment_status' => 'deposit_paid', 'players' => 1, 'currency' => 'QAR',
        'financial_context' => json_encode(['operator' => 'provider', 'business_id' => 41, 'service_terms' => [
            'module' => 'booking', 'schema' => 1, 'timezone' => 'Asia/Qatar', 'version' => str_repeat('a', 64),
        ]]),
    ];
}

function bookingEventDenied(Closure $action, int $status): void
{
    expect($action)->toThrow(function (HttpException $error) use ($status) {
        expect($error->getStatusCode())->toBe($status);
    });
}

beforeEach(function () {
    config([
        'database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
        'cache.default' => 'array', 'activitylog.enabled' => false,
        'preview.enabled' => true, 'preview.workspace' => true,
        'booking_events.review' => true, 'booking_events.capture' => true,
    ]);
    DB::purge('sqlite');
    $this->travelTo(now('UTC')->setDate(2027, 1, 1)->startOfDay());
    Schema::create('users', function (Blueprint $table) {
        $table->id();
        $table->string('status');
    });
    Schema::create('venues', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('business_id');
    });
    Schema::create('bookings', function (Blueprint $table) {
        $table->id();
        foreach (['user_id', 'venue_id', 'listing_id', 'players', 'program_id'] as $field) {
            $table->unsignedBigInteger($field)->nullable();
        }
        foreach (['checkout_reference', 'date', 'start_time', 'end_time', 'status', 'record_purpose',
            'payment_status', 'currency', 'financial_context', 'creation_context', 'cancelled_at'] as $field) {
            $table->string($field)->nullable();
        }
    });
    (require database_path('migrations/2026_12_22_000001_create_booking_event_schedules.php'))->up();
    DB::table('users')->insert([['id' => 11, 'status' => 'active'], ['id' => 12, 'status' => 'active']]);
    DB::table('venues')->insert(['id' => 21, 'business_id' => 41]);
    DB::table('bookings')->insert([
        bookingEventUnit(101), bookingEventUnit(103), bookingEventUnit(102, '2027-01-08', 19),
        bookingEventUnit(104, '2027-01-09'), bookingEventUnit(105, '2027-01-09'), bookingEventUnit(106, '2027-01-09', 19),
    ]);
    $this->actingAs(User::findOrFail(11));
    $this->schedules = app(BookingEventSchedules::class);
});

it('resolves A to F from any owned unit and saves the exact reviewed terms once', function () {
    DB::table('bookings')->where('id', 103)->update(['players' => 7]);
    $before = DB::table('bookings')->get()->toJson();
    $review = $this->schedules->review(106, null);
    expect($review)->toEqual($this->schedules->review(101, null))
        ->and($review['owner_id'])->toBe(11)
        ->and(array_map(fn ($w) => array_column($w['units'], 'booking_id'), $review['windows']))
        ->toBe([[101, 103], [102], [104, 105], [106]])
        ->and($review['windows'][0]['units'][1]['players'])->toBe(7)
        ->and($review['windows'][0]['units'][0]['booking_terms_version'])->toBe(str_repeat('a', 64))
        ->and($review['policy'])->toMatchArray([
            'event_policy_version' => 3, 'paid_mode' => 'full_online', 'event_fee_rate' => 10,
            'processing_fee_payer' => 'bookboll', 'joiner_cancellation_refundable' => false,
            'imposed_cancellation_refundable' => true,
        ]);
    expect(DB::table('booking_event_schedules')->count())->toBe(0);
    foreach ([101, 102] as $bookingId) {
        expect($this->schedules->capture($bookingId, null, $review['revision']))->toBe($review);
    }
    $stored = DB::table('booking_event_schedules')->sole();
    expect(json_decode($stored->snapshot, true))->toBe($review)
        ->and($stored->policy_version)->toBe(3)
        ->and(DB::table('bookings')->get()->toJson())->toBe($before);
});

it('scopes missing and noncanonical checkout references to one booking without inventing older terms', function () {
    foreach ([null, '', 'BKN_2027_01_00001', 'PAY-009', 'CHK-unknown'] as $reference) {
        DB::table('bookings')->update([
            'checkout_reference' => $reference, 'financial_context' => null,
            'creation_context' => json_encode(['refundable_window' => ['timezone' => 'Asia/Qatar']]),
        ]);
        $review = $this->schedules->review(101, null);
        expect($review['checkout_reference'])->toBeNull()
            ->and($review['windows'])->toHaveCount(1)
            ->and($review['windows'][0]['units'])->toBe([
                ['booking_id' => 101, 'players' => 1, 'booking_terms_version' => null],
            ]);
    }
});

it('excludes cancelled, pending, blocked and uncertain rows with reasons across 100 units', function () {
    DB::table('bookings')->insert(array_map(fn ($id) => bookingEventUnit($id), range(107, 200)));
    DB::table('bookings')->where('id', 107)->update(['status' => 'cancelled']);
    DB::table('bookings')->where('id', 108)->update(['status' => 'pending']);
    DB::table('bookings')->where('id', 109)->update(['record_purpose' => BookingPurpose::BLOCK]);
    DB::table('bookings')->where('id', 110)->update(['financial_context' => null]);
    $review = $this->schedules->review(101, null);
    expect(array_column($review['excluded'], 'reason', 'booking_id'))->toBe([
        107 => 'cancelled', 108 => 'pending', 109 => 'not_reservation', 110 => 'needs_review',
    ])->and(collect($review['windows'])->sum(fn ($window) => count($window['units'])))->toBe(96);
    DB::table('bookings')->insert(bookingEventUnit(201));
    bookingEventDenied(fn () => $this->schedules->review(101, null), 409);
});

it('rejects a stale review without saving a partial schedule', function (array $change) {
    $review = $this->schedules->review(101, null);
    DB::table('bookings')->where('id', 103)->update($change);
    bookingEventDenied(fn () => $this->schedules->capture(101, null, $review['revision']), 409);
    expect(DB::table('booking_event_schedules')->count())->toBe(0);
})->with([
    'owner transfer' => [['user_id' => 12]],
    'reschedule' => [['date' => '2027-01-15']],
    'unknown policy schema' => [['financial_context' => '{"service_terms":{"schema":99}}']],
    'wrong venue evidence' => [['financial_context' => '{"venue_id":99}']],
    'wrong currency evidence' => [['financial_context' => '{"currency":"AUD"}']],
    'cancellation' => [['status' => 'cancelled']],
    'malformed local date' => [['date' => '2027-02-29']],
    'midnight change' => [['end_time' => '01:00:00']],
    'membership session' => [['record_purpose' => BookingPurpose::SESSION]],
]);

it('respects venue time, overnight boundaries and a passed start time', function () {
    DB::table('bookings')->where('id', 103)->update(['end_time' => '02:00:00']);
    $review = $this->schedules->review(103, null);
    $late = collect($review['windows'])->firstWhere('end_time', '02:00:00');
    expect($late['end_date'])->toBe('2027-01-09');
    $this->travelTo(now('UTC')->setDate(2027, 1, 8)->setTime(15, 0));
    $next = $this->schedules->review(103, null);
    expect(array_column($next['excluded'], 'reason', 'booking_id'))->toBe([101 => 'past', 103 => 'past']);
    bookingEventDenied(fn () => $this->schedules->capture(103, null, $review['revision']), 409);
});

it('never accepts another owner, site or business support session as the booking owner', function () {
    $site = new Business;
    $site->exists = true;
    $site->id = 41;
    $review = $this->schedules->review(101, $site);
    expect($review['site_business_id'])->toBe(41);
    bookingEventDenied(fn () => $this->schedules->capture(101, null, $review['revision']), 409);
    $site->id = 42;
    expect(fn () => $this->schedules->review(101, $site))->toThrow(ModelNotFoundException::class);
    DB::table('venues')->where('id', 21)->update(['business_id' => 42]);
    expect(fn () => $this->schedules->review(101, $site))->toThrow(ModelNotFoundException::class);
    request()->attributes->set('business_support_session', new BusinessSupportSession);
    bookingEventDenied(fn () => $this->schedules->review(101, null), 403);
    request()->attributes->remove('business_support_session');
    DB::table('bookings')->where('id', 103)->update(['user_id' => 12]);
    $this->actingAs(User::findOrFail(12));
    expect(fn () => $this->schedules->review(101, null))->toThrow(ModelNotFoundException::class);
    expect(array_column($this->schedules->review(103, null)['windows'][0]['units'], 'booking_id'))->toBe([103]);
});

it('rechecks the original owner and every unit when reopening a stored review', function () {
    $revision = $this->schedules->review(101, null)['revision'];
    bookingEventDenied(fn () => $this->schedules->reopen(101, null, $revision), 409);
    $original = $this->schedules->capture(101, null, $revision);
    expect($this->schedules->reopen(103, null, $revision))->toBe($original);
    DB::table('bookings')->where('id', 103)->update(['user_id' => 12]);
    bookingEventDenied(fn () => $this->schedules->reopen(101, null, $revision), 409);
    $this->actingAs(User::findOrFail(12));
    bookingEventDenied(fn () => $this->schedules->reopen(103, null, $revision), 409);
    expect(json_decode(DB::table('booking_event_schedules')->value('snapshot'), true))->toBe($original);
});

it('rejects an empty schedule and an unverified timezone, including reconstructed legacy evidence', function () {
    DB::table('bookings')->update(['financial_context' => null, 'creation_context' => json_encode([
        'refundable_window' => ['timezone' => 'Asia/Qatar', 'source' => 'preview_recovery_2026_12_20'],
    ])]);
    $review = $this->schedules->review(101, null);
    expect($review['windows'])->toBeEmpty()
        ->and(array_unique(array_column($review['excluded'], 'reason')))->toBe(['needs_review']);
    bookingEventDenied(fn () => $this->schedules->capture(101, null, $review['revision']), 409);
    expect(DB::table('booking_event_schedules')->count())->toBe(0);
});

it('switches off captures and reviews independently without deleting the snapshot', function () {
    $review = $this->schedules->review(101, null);
    $this->schedules->capture(101, null, $review['revision']);
    config(['booking_events.capture' => false]);
    expect($this->schedules->reopen(101, null, $review['revision']))->toBe($review);
    bookingEventDenied(fn () => $this->schedules->capture(101, null, $review['revision']), 404);
    expect($this->schedules->review(101, null))->toBe($review);
    foreach (['booking_events.review', 'preview.workspace', 'preview.enabled'] as $flag) {
        config([$flag => false, 'booking_events.capture' => true]);
        bookingEventDenied(fn () => $this->schedules->review(101, null), 404);
        bookingEventDenied(fn () => $this->schedules->capture(101, null, $review['revision']), 404);
        config([$flag => true]);
    }
    expect($this->schedules->capture(101, null, $review['revision']))->toBe($review)
        ->and(DB::table('booking_event_schedules')->count())->toBe(1);
});

it('replays an older player’s saved deadline and receipt split without applying new policy', function () {
    $game = new HostedGame(['payment_model_version' => 2, 'payment_mode' => 'full_online']);
    $original = [
        'timezone' => 'Asia/Qatar', 'starts_at' => '2027-01-08T15:00:00Z', 'credit_deadline' => '2027-01-07T15:00:00Z',
    ];
    $request = new GameJoinRequest(['payment_snapshot' => ['service_terms' => $original]]);
    $receipt = [
        'id' => 8, 'source_type' => 'event_join', 'amount' => 50, 'currency' => 'QAR',
        'financial_context' => ['event_policy_version' => 2, 'platform_fee_minor' => 1000,
            'host_credit_minor' => 4000, 'event_fee_rate' => 20],
    ];
    $before = EventPaymentAllocation::expand($receipt);
    $review = $this->schedules->review(101, null);
    $this->schedules->capture(101, null, $review['revision']);
    expect(app(EventJoinPaymentService::class)->times($game, $request))->toBe($original)
        ->and(EventPaymentAllocation::expand($receipt))->toBe($before)
        ->and(array_column($before, 'amount'))->toEqual([10, 40]);
});
