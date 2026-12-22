<?php

/**
 * The /api/customer/bookings/{confirm,create} payload contract.
 *
 * Both routes land on BookingService::createCustomerBooking(), which takes a LIST of
 * slots. The pre-rewrite flat shape (date + start_time + end_time + quantity) is
 * rejected with "Please pick at least one time slot." — the error the admin mobile
 * app hit — because normalizeCustomerSlots() reads only slots[] and blocks[].
 *
 * These tests pin the shape both mobile clients must send, and the two behaviours
 * that replaced recurring bookings: many slots in one call, and the same time on
 * several dates as nothing more than extra slots[] entries.
 */

use App\Models\Booking;
use App\Models\LoyaltyTier;
use App\Models\User;
use Database\Seeders\LoyaltyTierTableSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(LoyaltyTierTableSeeder::class);
    $bronze = (int) LoyaltyTier::where('slug', 'bronze')->value('id');

    Role::findOrCreate('customer', 'web');
    Role::findOrCreate('staff', 'web');

    ['listings' => $listings, 'venue' => $venue, 'date' => $date] =
        courtPool(4, ['court' => ['max' => 4]]);

    $this->listing = $listings['court'];
    $this->listing->update(['payment_options' => ['online_payment_enabled' => true, 'cash_on_arrival' => true]]);
    $this->venue   = $venue;
    $this->date    = $date;

    $this->customer = User::factory()->create([
        'email' => 'client@test.local', 'status' => User::ACTIVE, 'loyalty_tier_id' => $bronze,
    ]);
    $this->customer->assignRole('customer');

    $this->staff = User::factory()->create([
        'email' => 'staff@test.local', 'status' => User::ACTIVE, 'loyalty_tier_id' => $bronze,
    ]);
    $this->staff->assignRole('staff');
});

it('rejects the old flat payload the admin mobile app used to send', function () {
    // Exactly the payload from the bug report, bar the ids.
    $this->actingAs($this->staff)
        ->postJson('/api/customer/bookings/confirm', [
            'user_id'        => $this->customer->id,
            'venue_id'       => $this->venue->id,
            'listing_id'     => $this->listing->id,
            'date'           => $this->date,
            'start_time'     => '20:00',
            'end_time'       => '21:00',
            'quantity'       => 1,
            'add_ons'        => [],
            'payment_method' => 'cash_on_arrival',
            'price'          => 100,
        ])
        ->assertStatus(422)
        ->assertJsonPath('message', 'Please pick at least one time slot.');

    expect(Booking::count())->toBe(0);
});

it('accepts the slots[] payload the app now sends', function () {
    $this->actingAs($this->staff)
        ->postJson('/api/customer/bookings/confirm', [
            'user_id'        => $this->customer->id,
            'venue_id'       => $this->venue->id,
            'listing_id'     => $this->listing->id,
            'slots'          => [
                ['date' => $this->date, 'start_time' => '20:00', 'end_time' => '21:00', 'quantity' => 1],
            ],
            'payment_method' => 'cash_on_arrival',
        ])
        ->assertSuccessful();

    expect(Booking::count())->toBeGreaterThan(0);
});

it('books several slots on one date in a single call', function () {
    $this->actingAs($this->staff)
        ->postJson('/api/customer/bookings/confirm', [
            'user_id'        => $this->customer->id,
            'venue_id'       => $this->venue->id,
            'listing_id'     => $this->listing->id,
            'slots'          => [
                ['date' => $this->date, 'start_time' => '20:00', 'end_time' => '21:00', 'quantity' => 1],
                ['date' => $this->date, 'start_time' => '21:00', 'end_time' => '22:00', 'quantity' => 1],
            ],
            'payment_method' => 'cash_on_arrival',
        ])
        ->assertSuccessful();

    expect(Booking::where('user_id', $this->customer->id)->pluck('start_time')
        ->map(fn ($t) => substr((string) $t, 0, 5))->unique()->sort()->values()->all())
        ->toContain('20:00', '21:00');
});

it('requires one local day for a customer checkout before reserving any court', function (string $surface) {
    config(['preview.workspace' => true, 'preview.enabled' => true]);
    $this->withoutMiddleware([App\Http\Middleware\RequirePaymentRelease::class, App\Http\Middleware\RequirePolicyAgreement::class]);
    $slot = ['date' => $this->date, 'start_time' => '20:00', 'end_time' => '21:00', 'quantity' => 1];
    $base = [
        'venue_id' => $this->venue->id, 'listing_id' => $this->listing->id,
        'payment_method' => 'cash_on_arrival', 'surface' => $surface,
    ];
    $nextWeek = \Carbon\Carbon::parse($this->date)->addWeek()->toDateString();
    $this->actingAs($this->customer, 'sanctum');
    foreach ([
        ['slots' => [$slot, array_replace($slot, ['date' => $nextWeek])]],
        ['blocks' => [array_replace($slot, ['start_time' => '23:00', 'end_time' => '01:00'])]],
    ] as $times) {
        $this->postJson('/api/customer/bookings/create', $base + $times)
            ->assertUnprocessable()->assertSee('Choose times on one date');
    }
    expect(Booking::count())->toBe(0);
})->with(['marketplace', 'site']);

it('allows staff to reserve the same time on another date', function () {
    config(['preview.workspace' => true, 'preview.enabled' => true]);
    $this->withoutMiddleware([App\Http\Middleware\RequirePaymentRelease::class, App\Http\Middleware\RequirePolicyAgreement::class]);
    $second = \Carbon\Carbon::parse($this->date)->addWeek()->toDateString();

    // The listing is only open on the weekday courtPool built, so a week later is
    // the same weekday -- the schedule applies and no recurring_bookings key exists.
    $this->actingAs($this->staff)
        ->postJson('/api/customer/bookings/confirm', [
            'user_id'        => $this->customer->id,
            'venue_id'       => $this->venue->id,
            'listing_id'     => $this->listing->id,
            'slots'          => [
                ['date' => $this->date, 'start_time' => '20:00', 'end_time' => '21:00', 'quantity' => 1],
                ['date' => $second,     'start_time' => '20:00', 'end_time' => '21:00', 'quantity' => 1],
            ],
            'payment_method' => 'cash_on_arrival',
        ])
        ->assertSuccessful();

    expect(Booking::where('user_id', $this->customer->id)->pluck('date')
        ->map(fn ($d) => substr((string) $d, 0, 10))->unique()->sort()->values()->all())
        ->toEqualCanonicalizing([$this->date, $second]);
});

it('books on behalf of the customer in user_id, not the signed-in staff member', function () {
    $this->actingAs($this->staff)
        ->postJson('/api/customer/bookings/confirm', [
            'user_id'        => $this->customer->id,
            'venue_id'       => $this->venue->id,
            'listing_id'     => $this->listing->id,
            'slots'          => [
                ['date' => $this->date, 'start_time' => '20:00', 'end_time' => '21:00', 'quantity' => 1],
            ],
            'payment_method' => 'cash_on_arrival',
        ])
        ->assertSuccessful();

    expect(Booking::where('user_id', $this->customer->id)->exists())->toBeTrue();
    expect(Booking::where('user_id', $this->staff->id)->exists())->toBeFalse();
});

it('still rejects an empty slots array', function () {
    $this->actingAs($this->staff)
        ->postJson('/api/customer/bookings/confirm', [
            'user_id'        => $this->customer->id,
            'venue_id'       => $this->venue->id,
            'listing_id'     => $this->listing->id,
            'slots'          => [],
            'payment_method' => 'cash_on_arrival',
        ])
        ->assertStatus(422)
        ->assertJsonPath('message', 'Please pick at least one time slot.');
});

it('rejects slots[] at the pre-flight validate endpoint — which is why the app skips it', function () {
    // /bookings/validate still validates the FLAT shape, so sending the new payload
    // through it would fail even though the booking itself is valid.
    $this->actingAs($this->staff)
        ->postJson('/api/customer/bookings/validate', [
            'venue_id'   => $this->venue->id,
            'listing_id' => $this->listing->id,
            'slots'      => [
                ['date' => $this->date, 'start_time' => '20:00', 'end_time' => '21:00', 'quantity' => 1],
            ],
        ])
        ->assertStatus(422);
});

/* ─────────── editing: PUT /customer/bookings/{id}/update ─────────── */

it('moves an existing booking to a new time instead of creating another', function () {
    $this->actingAs($this->staff)
        ->postJson('/api/customer/bookings/confirm', [
            'user_id'        => $this->customer->id,
            'venue_id'       => $this->venue->id,
            'listing_id'     => $this->listing->id,
            'slots'          => [
                ['date' => $this->date, 'start_time' => '20:00', 'end_time' => '21:00', 'quantity' => 1],
            ],
            'payment_method' => 'cash_on_arrival',
        ])->assertSuccessful();

    $booking     = Booking::where('user_id', $this->customer->id)->sole();
    $countBefore = Booking::count();

    // Exactly what the edit screen sends: flat, one slot, no slots[] and no quantity.
    $this->actingAs($this->staff)
        ->putJson("/api/customer/bookings/{$booking->id}/update", [
            'user_id'        => $this->customer->id,
            'venue_id'       => $this->venue->id,
            'listing_id'     => $this->listing->id,
            'date'           => $this->date,
            'start_time'     => '21:00',
            'end_time'       => '22:00',
            'payment_method' => 'cash_on_arrival',
        ])
        ->assertSuccessful();

    expect(Booking::count())->toBe($countBefore);

    $booking->refresh();
    expect(substr((string) $booking->start_time, 0, 5))->toBe('21:00');
    expect(substr((string) $booking->end_time, 0, 5))->toBe('22:00');
});

it('moves an existing booking to another date in place', function () {
    $this->actingAs($this->staff)
        ->postJson('/api/customer/bookings/confirm', [
            'user_id'        => $this->customer->id,
            'venue_id'       => $this->venue->id,
            'listing_id'     => $this->listing->id,
            'slots'          => [
                ['date' => $this->date, 'start_time' => '20:00', 'end_time' => '21:00', 'quantity' => 1],
            ],
            'payment_method' => 'cash_on_arrival',
        ])->assertSuccessful();

    $booking     = Booking::where('user_id', $this->customer->id)->sole();
    $countBefore = Booking::count();
    $nextWeek    = \Carbon\Carbon::parse($this->date)->addWeek()->toDateString();

    $this->actingAs($this->staff)
        ->putJson("/api/customer/bookings/{$booking->id}/update", [
            'user_id'    => $this->customer->id,
            'venue_id'   => $this->venue->id,
            'listing_id' => $this->listing->id,
            'date'       => $nextWeek,
            'start_time' => '20:00',
            'end_time'   => '21:00',
        ])
        ->assertSuccessful();

    expect(Booking::count())->toBe($countBefore);
    expect(substr((string) $booking->refresh()->date, 0, 10))->toBe($nextWeek);
});

it('honours a listing exception through slot selection, checkout pricing and booking confirmation', function (bool $venueFirst) {
    $this->listing->schedules()->delete();
    $this->venue->schedules()->delete();
    $day = ['date' => $this->date, 'venue_id' => $this->venue->id, 'status' => 'active'];
    $close = fn () => \App\Models\SpecialDay::create($day + ['type' => 'holiday']);
    if ($venueFirst) {
        $close();
    }
    $exception = \App\Models\SpecialDay::create($day + [
        'listing_id' => $this->listing->id, 'type' => 'special', 'price' => 137.50,
    ]);
    $exception->timeBlocks()->create(['start_time' => '15:00', 'end_time' => '17:00']);
    if (! $venueFirst) {
        $close();
    }

    $this->actingAs($this->customer);
    $slots = $this->getJson('/api/fetch-time-slots?'.http_build_query([
        'listing_id' => $this->listing->id, 'date' => $this->date,
    ]))->assertSuccessful()->json('data.timeSlots');
    expect(array_column($slots, 'start_time'))->toBe(['15:00', '16:00']);
    foreach ($slots as $slot) {
        expect((float) $slot['price'])->toBe(137.50);
    }

    $payload = [
        'venue_id' => $this->venue->id, 'listing_id' => $this->listing->id,
        'payment_method' => 'cash_on_arrival',
        'slots' => [['date' => $this->date, 'start_time' => '14:00', 'end_time' => '15:00', 'quantity' => 1]],
    ];
    $this->postJson('/api/customer/bookings/confirm', $payload)->assertUnprocessable()
        ->assertJsonPath('message', 'Outside special day blocks');
    $payload['slots'][0]['start_time'] = '15:00';
    $payload['slots'][0]['end_time'] = '16:00';
    $this->postJson('/api/customer/bookings/confirm', $payload)->assertSuccessful();
    $booked = Booking::where('user_id', $this->customer->id)->sole();
    expect((float) $booked->subtotal)->toBe(137.50);
})->with([true, false]);

it('books and prices overnight exception slots on the actual start date while preserving the next day', function () {
    $this->actingAs($this->customer);
    $next = \Carbon\Carbon::parse($this->date)->addDay();
    $day = \App\Models\SpecialDay::create([
        'date'=>$this->date, 'venue_id'=>$this->venue->id, 'status'=>'active', 'type'=>'special',
    ]);
    $day->timeBlocks()->create(['start_time'=>'10:00', 'end_time'=>'02:00', 'price_per_hour'=>137.50]);
    $regular = ['day'=>strtolower($next->format('l')), 'venue_id'=>$this->venue->id, 'is_open'=>true, 'start_time'=>'00:00', 'end_time'=>'04:00'];
    \App\Models\Schedule::create($regular);
    \App\Models\Schedule::create($regular + ['listing_id'=>$this->listing->id, 'inherit_from_location'=>true]);

    $slots = fn ($date) => $this->getJson('/api/fetch-time-slots?'.http_build_query([
        'listing_id'=>$this->listing->id, 'date'=>$date,
    ]))->assertSuccessful()->json('data.timeSlots');
    $today = $slots($this->date);
    expect(array_column($today, 'start_time'))->toBe(array_map(fn ($hour) => "$hour:00", range(10,23)));
    expect((float) $today[13]['price'])->toBe(137.50);
    $tomorrow = $slots($next->toDateString());
    expect(array_column($tomorrow, 'start_time'))->toBe(['00:00','01:00','02:00','03:00']);
    expect(array_map('floatval', array_column($tomorrow, 'price')))->toBe([137.5,137.5,45.0,45.0]);
    $payload = [
        'venue_id'=>$this->venue->id,'listing_id'=>$this->listing->id,'payment_method'=>'cash_on_arrival',
        'slots'=>[['date'=>$this->date,'start_time'=>'01:00','end_time'=>'02:00','quantity'=>1]],
    ];
    $this->postJson('/api/customer/bookings/confirm', $payload)->assertUnprocessable()
        ->assertJsonPath('message', 'Outside special day blocks');
    $payload['slots'][0]['date'] = $next->toDateString();
    $this->postJson('/api/customer/bookings/confirm', $payload)->assertSuccessful();
    $booked = Booking::where('user_id', $this->customer->id)->sole();
    expect(substr((string)$booked->date,0,10))->toBe($next->toDateString());
    expect((float)$booked->subtotal)->toBe(137.50);
    expect($slots($next->toDateString())[1]['booked'])->toBe(1);

    $day->timeBlocks()->delete();
    $day->delete();
    expect((float)$slots($next->toDateString())[1]['price'])->toBe(45.0);
});

it('aligns slots across midnight and never sells a continuation through a next-day closure', function () {
    $this->actingAs($this->customer);
    $next = \Carbon\Carbon::parse($this->date)->addDay()->toDateString();
    $base = ['listing_id'=>$this->listing->id,'venue_id'=>$this->venue->id,'status'=>'active'];
    $day = \App\Models\SpecialDay::create($base + ['date'=>$this->date, 'type'=>'special']);
    $day->timeBlocks()->create(['start_time'=>'21:30', 'end_time'=>'02:00', 'price_per_hour'=>90]);
    $slots = fn ($date) => $this->getJson('/api/fetch-time-slots?'.http_build_query([
        'listing_id'=>$this->listing->id, 'date'=>$date,
    ]))->assertSuccessful()->json('data.timeSlots');
    expect(array_column($slots($this->date),'start_time'))->toBe(['21:30','22:30','23:30']);
    expect(array_column($slots($next),'start_time'))->toBe(['00:30']);
    \App\Models\SpecialDay::create($base + ['date'=>$next, 'type'=>'holiday']);
    expect(array_column($slots($this->date),'start_time'))->toBe(['21:30','22:30']);
    expect($slots($next))->toBe([]);
    $this->postJson('/api/customer/bookings/confirm', [
        'venue_id'=>$this->venue->id,'listing_id'=>$this->listing->id,'payment_method'=>'cash_on_arrival',
        'slots'=>[['date'=>$this->date,'start_time'=>'23:30','end_time'=>'00:30','quantity'=>1]],
    ])->assertUnprocessable();
});

it('persists one bill and one booking reference per continuing court on preview', function () {
    config(['preview.enabled' => true, 'preview.workspace' => true, 'booking_events.invitations' => true]);
    $this->venue->forceFill(['currency_override' => 'QAR'])->saveQuietly();
    $this->listing->update(['base_price' => 100, 'extension_pricing' => 'percent', 'extension_value' => 20, 'listing_type' => 'per_space']);
    $days = [$this->date, \Carbon\Carbon::parse($this->date)->addWeek()->toDateString()];
    $slots = [];
    foreach ($days as $i => $day) {
        $slots[] = ['date' => $day, 'start_time' => '20:00', 'end_time' => '21:00', 'quantity' => 1, 'slot_count' => 2];
        $slots[] = ['date' => $day, 'start_time' => '21:00', 'end_time' => '22:00', 'quantity' => 1, 'slot_count' => 2 - $i];
    }
    $this->actingAs($this->customer)
        ->postJson('/api/customer/bookings/create', [
            'venue_id' => $this->venue->id, 'listing_id' => $this->listing->id, 'slots' => $slots,
            'payment_method' => 'cash_on_arrival',
            'request_id' => (string) \Illuminate\Support\Str::uuid(),
        ])->assertSuccessful();
    $rows = Booking::where('user_id', $this->customer->id)->get();
    expect($rows->count())->toBe(4);
    expect($rows->pluck('booking_id')->unique()->count())->toBe(4);
    expect((float) $rows->sum('total_price'))->toEqual(640);
    $saved = 0;
    foreach ($rows as $row) {
        expect($row->currency)->toBe('QAR');
        expect($row->payments()->count())->toBe(1);
        expect(substr($row->start_time, 0, 5))->toBe('20:00');
        if (substr($row->end_time, 0, 5) === '22:00') {
            expect((float) $row->total_price)->toEqual(180);
            expect($row->payment_breakdown['session_pricing']['saved'])->toEqual(20);
            $saved += 20;
        } else {
            expect(substr($row->end_time, 0, 5))->toBe('21:00');
            expect((float) $row->total_price)->toEqual(100);
        }
    }
    expect($saved)->toBe(60);
});
