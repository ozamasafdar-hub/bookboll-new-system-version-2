<?php

/**
 * bookings:confirm-paid repairs bookings left pending after their money landed.
 *
 * The live rule is fixed, but ~1,100 rows were already stuck: payment reading
 * "Deposit paid" beside a booking reading "Pending". This backfills them, and
 * deliberately sends no email — a wave of confirmations weeks after the fact
 * would confuse customers more than the wrong status did.
 */

use App\Models\Booking;
use App\Models\Listing;
use App\Models\Payment;
use App\Models\User;
use App\Models\Venue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

beforeEach(fn () => Notification::fake());

function stuckBooking(string $status, string $paymentStatus, float $total = 150): Booking
{
    $user  = User::factory()->create();
    $venue = Venue::create([
        'name' => 'Abu Hamor', 'status' => Venue::ACTIVE, 'operator_type' => 'bookboll',
        'min_advance_booking' => 0, 'max_bookings_per_slot' => 1,
    ]);
    $listing = Listing::create([
        'name' => 'Indoor Basketball Court', 'venue_id' => $venue->id, 'status' => 'active',
        'base_price' => $total, 'capacity' => 10, 'slot_duration' => 60, 'max_bookings_per_slot' => 1,
        'payment_options' => ['deposit_enabled' => true],
    ]);

    return Booking::create([
        'user_id' => $user->id, 'venue_id' => $venue->id, 'listing_id' => $listing->id,
        'date' => now()->addDays(4)->toDateString(), 'start_time' => '19:00', 'end_time' => '20:00',
        'subtotal' => $total, 'total_price' => $total, 'status' => $status, 'payment_status' => $paymentStatus,
    ]);
}

/** A paid row written quietly, so the observer does not fix the booking for us. */
function paidRow(Booking $booking, string $type, float $amount, string $ref): void
{
    (new Payment([
        'booking_id' => $booking->id, 'user_id' => $booking->user_id, 'type' => $type,
        'amount' => $amount, 'status' => PaymentStatus::PAID, 'method' => PaymentMethod::CASH,
        'date' => now()->toDateString(), 'paid_at' => now(), 'payment_id' => $ref,
    ]))->saveQuietly();
}

it('reports without writing, and says so', function () {
    $booking = stuckBooking('pending', BookingPaymentStatus::DEPOSIT_PAID);
    paidRow($booking, PaymentType::DEPOSIT, 25, 'P1');

    $this->artisan('bookings:confirm-paid')
        ->expectsOutputToContain('1 of 1 pending booking(s) have money behind them')
        ->expectsOutputToContain('Re-run with')
        ->assertSuccessful();

    expect($booking->fresh()->status)->toBe('pending');
});

it('confirms a deposit-paid booking and keeps the balance owed', function () {
    $booking = stuckBooking('pending', BookingPaymentStatus::DEPOSIT_PAID);
    paidRow($booking, PaymentType::DEPOSIT, 25, 'P1');

    $this->artisan('bookings:confirm-paid --apply')->assertSuccessful();

    $booking->refresh();
    expect($booking->status)->toBe(BookingStatus::CONFIRMED)
        ->and($booking->payment_status)->toBe(BookingPaymentStatus::DEPOSIT_PAID)
        ->and($booking->full_payment_received)->toBeFalse();
});

it('confirms a fully paid booking that was left pending', function () {
    $booking = stuckBooking('pending', BookingPaymentStatus::PENDING);
    paidRow($booking, PaymentType::FULL, 150, 'P1');

    $this->artisan('bookings:confirm-paid --apply')->assertSuccessful();

    $booking->refresh();
    expect($booking->status)->toBe(BookingStatus::CONFIRMED)
        ->and($booking->payment_status)->toBe(BookingPaymentStatus::FULLY_PAID)
        ->and($booking->full_payment_received)->toBeTrue();
});

it('never emails the customer', function () {
    $booking = stuckBooking('pending', BookingPaymentStatus::DEPOSIT_PAID);
    paidRow($booking, PaymentType::DEPOSIT, 25, 'P1');

    $this->artisan('bookings:confirm-paid --apply')->assertSuccessful();

    Notification::assertNothingSent();
});

it('leaves a booking with no money alone', function () {
    $booking = stuckBooking('pending', BookingPaymentStatus::PENDING);

    $this->artisan('bookings:confirm-paid --apply')->assertSuccessful();

    expect($booking->fresh()->status)->toBe('pending');
});

it('never touches a skipped, cancelled or refunded booking', function () {
    $skipped = stuckBooking('pending', BookingPaymentStatus::PAYMENT_SKIPPED);
    $cancelled = stuckBooking('pending', BookingPaymentStatus::CANCELLED);
    $refunded = stuckBooking('pending', BookingPaymentStatus::DEPOSIT_PAID);
    $refunded->forceFill(['refunded_at' => now(), 'refunded_amount' => 25])->save();
    foreach ([$skipped, $cancelled, $refunded] as $i => $b) {
        paidRow($b, PaymentType::DEPOSIT, 25, 'PX' . $i);
    }

    $this->artisan('bookings:confirm-paid --apply')->assertSuccessful();

    foreach ([$skipped, $cancelled, $refunded] as $b) {
        expect($b->fresh()->status)->toBe('pending');
    }
});

it('writes a history row explaining why it changed', function () {
    $booking = stuckBooking('pending', BookingPaymentStatus::DEPOSIT_PAID);
    paidRow($booking, PaymentType::DEPOSIT, 25, 'P1');

    $this->artisan('bookings:confirm-paid --apply')->assertSuccessful();

    expect($booking->history()->where('action', 'booking_confirmed')->value('description'))
        ->toContain('backfill')
        ->toContain('deposit');
});

it('restricts to the bookings named', function () {
    $a = stuckBooking('pending', BookingPaymentStatus::DEPOSIT_PAID);
    $b = stuckBooking('pending', BookingPaymentStatus::DEPOSIT_PAID);
    paidRow($a, PaymentType::DEPOSIT, 25, 'PA');
    paidRow($b, PaymentType::DEPOSIT, 25, 'PB');

    $this->artisan("bookings:confirm-paid --booking={$a->id} --apply")->assertSuccessful();

    expect($a->fresh()->status)->toBe(BookingStatus::CONFIRMED)
        ->and($b->fresh()->status)->toBe('pending');
});
