<?php

/**
 * The payment state every booking carries for the calendar line, the booking
 * lists and the booking popup.
 *
 * The mobile calendar used to colour its line from booking `status`, so a
 * booking whose deposit had arrived showed "confirmed" blue while most of its
 * money was still owed. The state is now decided once, on the server
 * (App\Support\BookingPaymentState), and every screen paints what it is sent.
 */

use App\Models\Booking;
use App\Models\Payment;
use App\Models\User;
use App\Support\BookingPaymentState;
use App\Support\Capabilities;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

/**
 * An in-memory booking with its receipts already loaded: the state is pure
 * arithmetic on what is there, so none of these touch the database.
 */
function paymentStateBooking(array $attributes = [], array $payments = []): Booking
{
    $booking = (new Booking)->forceFill($attributes + [
        'status'                => 'confirmed',
        'payment_status'        => 'pending',
        'payment_method'        => 'cash_on_arrival',
        'total_price'           => 200,
        'currency'              => 'QAR',
        'is_free'               => false,
        'full_payment_received' => false,
    ]);

    $booking->setRelation('payments', new Collection(array_map(
        fn (array $payment) => (new Payment)->forceFill($payment + ['type' => 'full', 'status' => 'pending']),
        $payments
    )));

    return $booking;
}

function paymentStateAdmin(): User
{
    $role = Role::findOrCreate('super_admin', 'web');
    $caps = Capabilities::roleMap()['super_admin'] ?? [];

    foreach ($caps as $cap) {
        Permission::findOrCreate($cap, 'web');
    }
    $role->syncPermissions($caps);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $admin = User::factory()->create(['status' => User::ACTIVE]);
    $admin->assignRole('super_admin');

    return $admin->fresh();
}

/* ---------------------------------------------------------------------------
 | The rule
 ---------------------------------------------------------------------------*/

it('is cancelled whichever side cancelled it', function () {
    expect(BookingPaymentState::keyFor(paymentStateBooking(['status' => 'cancelled'])))->toBe('cancelled')
        ->and(BookingPaymentState::keyFor(paymentStateBooking(['payment_status' => 'cancelled'])))->toBe('cancelled');

    // Nothing is owed on a cancelled booking, whatever the receipts say.
    expect(BookingPaymentState::for(paymentStateBooking(['status' => 'cancelled']))['due_amount'])->toBe(0.0);
});

it('needs no payment when the booking is free or the payment was skipped', function () {
    expect(BookingPaymentState::keyFor(paymentStateBooking(['is_free' => true])))->toBe('not_required')
        ->and(BookingPaymentState::keyFor(paymentStateBooking(['payment_status' => 'payment_skipped'])))->toBe('not_required')
        ->and(BookingPaymentState::keyFor(paymentStateBooking(['payment_method' => 'payment_skipped'])))->toBe('not_required');
});

it('is unpaid when nothing has come in yet', function () {
    $state = BookingPaymentState::for(paymentStateBooking([], [
        ['amount' => 200, 'status' => 'pending'],
    ]));

    expect($state['key'])->toBe('unpaid')
        ->and($state['tone'])->toBe('warning')
        ->and($state['due_amount'])->toBe(200.0)
        ->and($state['currency'])->toBe('QAR');
});

it('is deposit paid while a balance is still owed', function () {
    // The reported case: the deposit came in online, the booking was confirmed,
    // and the calendar painted it the "all good" blue.
    $state = BookingPaymentState::for(paymentStateBooking(['payment_status' => 'deposit_paid'], [
        ['type' => 'deposit', 'amount' => 50, 'status' => 'paid'],
        ['type' => 'remaining', 'amount' => 150, 'status' => 'pending', 'method' => 'cash'],
    ]));

    expect($state['key'])->toBe('deposit_paid')
        ->and($state['tone'])->toBe('warning')
        ->and($state['due_amount'])->toBe(150.0)
        ->and($state['label'])->toContain('Deposit paid');
});

it('is paid once nothing is owed, however the money arrived', function () {
    // Two receipts that add up.
    expect(BookingPaymentState::keyFor(paymentStateBooking(['payment_status' => 'deposit_paid'], [
        ['type' => 'deposit', 'amount' => 50, 'status' => 'paid'],
        ['type' => 'remaining', 'amount' => 150, 'status' => 'paid'],
    ])))->toBe('paid');

    // One full payment.
    expect(BookingPaymentState::keyFor(paymentStateBooking(['payment_status' => 'fully_paid'], [
        ['amount' => 200, 'status' => 'paid'],
    ])))->toBe('paid');

    // Marked received by staff with no receipt rows at all (older records).
    expect(BookingPaymentState::keyFor(paymentStateBooking(['full_payment_received' => true])))->toBe('paid');

    // Overpaid is still paid, not a negative balance.
    $state = BookingPaymentState::for(paymentStateBooking([], [['amount' => 250, 'status' => 'paid']]));
    expect($state['key'])->toBe('paid')->and($state['due_amount'])->toBe(0.0);
});

it('trusts the deposit flag for an older booking that has no receipt rows', function () {
    $state = BookingPaymentState::for(paymentStateBooking([
        'payment_status'    => 'deposit_paid',
        'payment_breakdown' => ['deposit_amount' => 80, 'remaining_amount' => 120],
    ]));

    expect($state['key'])->toBe('deposit_paid')
        ->and($state['due_amount'])->toBe(120.0);
});

it('does not count the commission split as the customer paying', function () {
    expect(BookingPaymentState::keyFor(paymentStateBooking([], [
        ['type' => 'booking_commission', 'amount' => 20, 'status' => 'paid'],
        ['amount' => 200, 'status' => 'pending'],
    ])))->toBe('unpaid');
});

it('runs no query when the receipts are already loaded', function () {
    $booking = paymentStateBooking(['payment_status' => 'deposit_paid'], [
        ['type' => 'deposit', 'amount' => 50, 'status' => 'paid'],
    ]);

    DB::enableQueryLog();
    BookingPaymentState::for($booking);

    expect(DB::getQueryLog())->toBe([]);
});

it('describes every state in config, with a tone the app can map', function () {
    foreach (['cancelled', 'not_required', 'unpaid', 'deposit_paid', 'paid'] as $key) {
        $look = config("payment_states.states.{$key}");

        expect($look)->toHaveKeys(['label', 'tone', 'color'], "state {$key}")
            ->and($look['tone'])->toBeIn(['brand', 'danger', 'warning', 'attention', 'muted'])
            ->and($look['color'])->toMatch('/^#[0-9A-Fa-f]{6}$/');
    }

    // The client's ask: anything still owed is the one yellow, only a fully
    // paid booking gets the brand blue, cancelled is red.
    expect(config('payment_states.states.unpaid.tone'))->toBe('warning')
        ->and(config('payment_states.states.deposit_paid.tone'))->toBe('warning')
        ->and(config('payment_states.states.unpaid.color'))->toBe(config('payment_states.states.deposit_paid.color'))
        ->and(config('payment_states.states.paid.tone'))->toBe('brand')
        ->and(config('payment_states.states.cancelled.tone'))->toBe('danger');
});

/* ---------------------------------------------------------------------------
 | The endpoints the apps read it from
 ---------------------------------------------------------------------------*/

it('sends payment_state with the calendar, the list and the booking detail', function () {
    $pool = courtPool(2, ['a' => ['max' => 2]]);
    bookCourt($pool['listings']['a'], $pool['date'], '20:00', '21:00');

    $booking = Booking::firstOrFail();

    // A deposit against the 45 booked: 25 still owed.
    Payment::withoutEvents(fn () => Payment::create([
        'booking_id' => $booking->id,
        'user_id'    => $booking->user_id,
        'type'       => 'deposit',
        'status'     => 'paid',
        'method'     => 'online',
        'amount'     => 20,
        'currency'   => 'QAR',
        'payment_id' => 'PAY-TEST-DEPOSIT',
    ]));

    $admin = paymentStateAdmin();

    $calendar = $this->actingAs($admin)
        ->getJson('/api/admin/bookings/calendar?date='.$pool['date'])
        ->assertOk()
        ->json('data.bookings');

    expect($calendar)->toHaveCount(1)
        ->and($calendar[0]['payment_state'])->toMatchArray([
            'key'        => 'deposit_paid',
            'tone'       => 'warning',
            'due_amount' => 25,
        ]);

    expect($this->actingAs($admin)
        ->getJson("/api/admin/bookings/{$booking->id}")
        ->assertOk()
        ->json('data.booking.payment_state.key'))->toBe('deposit_paid');

    expect($this->actingAs($admin)
        ->getJson('/api/admin/bookings/list?type=all&page=1&records_per_page=5')
        ->assertOk()
        ->json('data.bookings.0.payment_state.key'))->toBe('deposit_paid');
});
