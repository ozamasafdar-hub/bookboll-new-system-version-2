<?php

/**
 * A listing's deposit follows its country until an admin overrides it.
 *
 * The admin form used to post the RESOLVED rate on every save — so merely
 * opening a listing and pressing Save froze today's country percentage into
 * it, and a later change to that country's rate silently never reached the
 * listing. Nobody had set an override; the listing behaved as if someone had.
 *
 * The rule: only a value a person actually entered is stored. Blank stays
 * blank, and blank means "follow the country, live".
 */

use App\Models\Listing;
use App\Models\Venue;
use App\Services\ListingDashboardService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/** mapPaymentIn/Out are the round trip the editor makes; drive them directly. */
function payIn(array $payment): array
{
    $svc = app(ListingDashboardService::class);
    $map = (new ReflectionClass($svc))->getMethod('mapPaymentIn');
    $map->setAccessible(true);

    return $map->invoke($svc, $payment)['payment_options'];
}

function payOut(Listing $listing): array
{
    $svc = app(ListingDashboardService::class);
    $map = (new ReflectionClass($svc))->getMethod('mapPaymentOut');
    $map->setAccessible(true);

    return $map->invoke($svc, $listing);
}

function overrideListing(array $paymentOptions = []): Listing
{
    $venue = Venue::create([
        'name' => 'Abu Hamor', 'status' => Venue::ACTIVE, 'operator_type' => 'bookboll',
        'min_advance_booking' => 0, 'max_bookings_per_slot' => 1,
    ]);

    return Listing::create([
        'name' => 'Court', 'venue_id' => $venue->id, 'status' => 'active', 'base_price' => 200,
        'capacity' => 2, 'slot_duration' => 60, 'max_bookings_per_slot' => 1,
        'payment_options' => $paymentOptions + ['deposit_enabled' => true],
    ]);
}

it('stores nothing when the admin leaves the deposit blank', function () {
    foreach ([null, '', 0, '0'] as $blank) {
        $po = payIn(['deposit_enabled' => true, 'deposit_amount' => $blank, 'deposit_percentage' => $blank]);

        expect($po['deposit_amount'])->toBeNull()
            ->and($po['deposit_percentage'])->toBeNull()
            ->and($po['deposit']['amount'])->toBeNull()
            ->and($po['deposit']['percentage'])->toBeNull();
    }
});

it('stores nothing when the fields are absent altogether', function () {
    // The old code defaulted these to 0 and 20 — inventing an override from a
    // payload that never mentioned one.
    $po = payIn(['deposit_enabled' => true]);

    expect($po['deposit_amount'])->toBeNull()
        ->and($po['deposit_percentage'])->toBeNull();
});

it('stores a real amount the admin typed, in both shapes the readers use', function () {
    $po = payIn(['deposit_enabled' => true, 'deposit_amount' => '50']);

    expect($po['deposit_amount'])->toBe(50.0)
        ->and($po['deposit']['amount'])->toBe(50.0)
        // A fixed amount is not a percentage; nothing is invented alongside it.
        ->and($po['deposit_percentage'])->toBeNull();
});

it('stores a percentage the admin typed', function () {
    $po = payIn(['deposit_enabled' => true, 'deposit_percentage' => '35']);

    expect($po['deposit_percentage'])->toBe(35.0)
        ->and($po['deposit']['percentage'])->toBe(35.0)
        ->and($po['deposit_amount'])->toBeNull();
});

it('hands the editor a blank percentage, never a resolved number dressed as an override', function () {
    // This is what made the bug self-perpetuating: the form loaded the resolved
    // rate as if it were the stored value, then posted it straight back.
    $listing = overrideListing();

    $out = payOut($listing);

    expect($out['deposit_percentage'])->toBeNull()
        // The amount comes from CommissionPolicy::fixedDeposit(), whose contract
        // is 0 = "no fixed amount, use the percentage". 0 is never posted back
        // as an override, so it cannot freeze anything.
        ->and($out['deposit_amount'])->toBe(0.0);
});

it('treats a legacy zero as no override', function () {
    $listing = overrideListing(['deposit_amount' => 0, 'deposit_percentage' => 0]);

    $out = payOut($listing);

    expect($out['deposit_percentage'])->toBeNull()
        ->and($out['deposit_amount'])->toBe(0.0);
});

it('gives back an override that was really set', function () {
    $listing = overrideListing(['deposit_amount' => 50, 'deposit_percentage' => 35]);

    $out = payOut($listing);

    expect($out['deposit_amount'])->toBe(50.0)
        ->and($out['deposit_percentage'])->toBe(35.0);
});

it('survives the round trip: saving an untouched listing never invents an override', function () {
    // Open a listing, change nothing about the deposit, save. The listing must
    // come back exactly as blank as it went in.
    $listing = overrideListing();

    $loaded = payOut($listing);
    $listing->update(['payment_options' => payIn($loaded)]);

    $after = payOut($listing->fresh());

    expect($after['deposit_percentage'])->toBeNull()
        ->and($after['deposit_amount'])->toBe(0.0);
});

it('survives the round trip: an override the admin set is not lost by a later save', function () {
    $listing = overrideListing(['deposit_amount' => 50]);

    // Someone edits the listing's name and saves; the deposit box is untouched,
    // so the form posts back what it loaded.
    $listing->update(['payment_options' => payIn(payOut($listing))]);

    expect(payOut($listing->fresh())['deposit_amount'])->toBe(50.0);
});
