<?php

use App\Models\Business;
use App\Models\ClassProgram;
use App\Models\Listing;
use App\Models\User;
use App\Models\Venue;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function makeVenue(array $attributes = []): Venue
{
    return Venue::create(array_merge([
        'name'   => 'Test Venue',
        'status' => Venue::ACTIVE,
    ], $attributes));
}

function makeCourt(Venue $venue, array $attributes = []): Listing
{
    return Listing::create(array_merge([
        'name'                  => 'Court 1',
        'venue_id'              => $venue->id,
        'status'                => 'active',
        'base_price'            => 45,
        'capacity'              => 4,
        'slot_duration'         => 1,
        'payment_options'       => ['cash_on_arrival' => '0'],
        'max_bookings_per_slot' => 1,
    ], $attributes));
}

function makeVenueMembership(Venue $venue, array $attributes = []): ClassProgram
{
    return ClassProgram::create(array_merge([
        'venue_id' => $venue->id,
        'name' => 'Club membership',
        'monthly_price' => 90,
        'currency' => 'QAR',
        'status' => 'active',
        'is_draft' => false,
        'approval_status' => 'approved',
        'show_on_marketplace' => true,
        'show_on_provider_site' => true,
        'photo_url' => 'memberships/cover.jpg',
    ], $attributes));
}

/** The venue cards /facilities renders, keyed by venue id. */
function venueCards(): array
{
    $res = test()->withHeader('from', 'frontend-web')
        ->getJson('/api/marketplace/venues')
        ->assertOk();

    return collect($res->json('data.venues') ?? [])->keyBy('id')->all();
}

it('shows a court photo on a venue that has none of its own', function () {
    $venue = makeVenue();
    makeCourt($venue, ['name' => 'Court A', 'photos' => ['listings/court-a.jpg']]);

    $card = venueCards()[$venue->id];

    expect($card['photo'])->toEndWith('/storage/listings/court-a.jpg');
});

it('uses listing photos without replacing the original saved venue photos', function () {
    $venue = makeVenue(['photos' => ['venues/the-club.jpg']]);
    makeCourt($venue, ['photos' => ['listings/court-a.jpg']]);

    expect(venueCards()[$venue->id]['photo'])->toEndWith('/storage/listings/court-a.jpg')
        ->and($venue->fresh()->photos)->toBe(['venues/the-club.jpg']);
});

it('keeps the old venue cover when no visible listing has photos', function () {
    $venue = makeVenue(['photos' => ['venues/the-club.jpg']]);
    makeCourt($venue);
    makeCourt($venue, ['show_on_customer' => false, 'show_on_admin' => true, 'photos' => ['staff.jpg']]);
    makeCourt($venue, ['approval_status' => Listing::APPROVAL_PENDING, 'photos' => ['pending.jpg']]);
    makeVenueMembership(makeVenue());
    makeVenueMembership($venue, ['show_on_marketplace' => false]);
    makeVenueMembership($venue, ['approval_status' => 'pending_new']);
    makeVenueMembership($venue, ['eligibility_status' => 'paused']);
    makeVenueMembership($venue, ['is_draft' => true]);

    expect(venueCards()[$venue->id]['photo'])->toEndWith('/storage/venues/the-club.jpg');
});

it('uses public membership photos for covers and deduplicates gallery images', function () {
    $venue = makeVenue();
    makeCourt($venue);
    makeVenueMembership($venue, ['images' => ['memberships/cover.jpg', ['url' => 'memberships/pool.jpg']]]);
    makeVenueMembership($venue, ['photo_url' => 'hidden.jpg', 'show_on_marketplace' => false]);

    expect(venueCards()[$venue->id]['photo'])->toEndWith('/storage/memberships/cover.jpg');
    $facility = $this->getJson("/api/marketplace/venues/{$venue->id}")->assertOk()->json('data.facility');
    expect($facility['photos'])->toHaveCount(2)
        ->and($facility['photos'][0])->toEndWith('/storage/memberships/cover.jpg')
        ->and($facility['photos'][1])->toEndWith('/storage/memberships/pool.jpg')
        ->and($facility['location']['photos'])->toBe($facility['photos'])
        ->and($facility['listings'][0]['photo'])->toBe('');
});

it('shows only the provider site’s own visible memberships on its location cards', function () {
    $owner = User::factory()->create(['status' => User::ACTIVE]);
    $business = Business::create([
        'owner_id' => $owner->id, 'name' => 'Venue Club', 'username' => 'venueclub',
        'status' => Business::STATUS_ACTIVE, 'brand_enabled' => true,
    ]);
    $venue = makeVenue();
    $venue->forceFill(['business_id' => $business->id, 'owner_user_id' => $owner->id])->save();
    makeVenueMembership($venue, ['sort_order' => 1, 'photo_url' => 'other-owner.jpg']);
    makeVenueMembership($venue, ['sort_order' => 2, 'mapped_owner_user_id' => $owner->id,
        'show_on_provider_site' => false, 'photo_url' => 'marketplace-only.jpg']);
    makeVenueMembership($venue, ['sort_order' => 3, 'mapped_owner_user_id' => $owner->id,
        'show_on_marketplace' => false, 'photo_url' => 'provider-only.jpg']);

    $cover = $this->getJson('/api/marketplace/brand-locations?brand_slug=venueclub')
        ->assertOk()->json('data.locations.0.photo');
    expect($cover)->toEndWith('/storage/provider-only.jpg');
});

it('leaves the monogram alone when nothing in the venue has a photo', function () {
    $venue = makeVenue();
    makeCourt($venue);

    expect(venueCards()[$venue->id]['photo'])->toBe('');
});

it('borrows from the first court in display order, not database order', function () {
    $venue = makeVenue();
    makeCourt($venue, ['name' => 'Zulu court',  'sort_order' => 9, 'photos' => ['listings/zulu.jpg']]);
    makeCourt($venue, ['name' => 'Alpha court', 'sort_order' => 1, 'photos' => ['listings/alpha.jpg']]);

    expect(venueCards()[$venue->id]['photo'])->toEndWith('/storage/listings/alpha.jpg');
});

it('puts the borrowed photo on the venue detail page too', function () {
    $venue = makeVenue();
    makeCourt($venue, ['photos' => ['listings/court-a.jpg']]);

    $facility = test()->withHeader('from', 'frontend-web')
        ->getJson("/api/marketplace/venues/{$venue->id}")
        ->assertOk()
        ->json('data.facility');

    expect($facility['photo'])->toEndWith('/storage/listings/court-a.jpg')
        ->and($facility['photos'])->toHaveCount(1);
});

it('never lends one court photo to another court', function () {
    // The venue may borrow from its courts, but a court with no photo of its own must
    // keep showing none — a card captioned "Court B" showing Court A is worse than a
    // blank. Only the venue is a safe stand-in for its contents.
    $venue = makeVenue();
    makeCourt($venue, ['name' => 'Court A', 'sort_order' => 1, 'photos' => ['listings/court-a.jpg']]);
    makeCourt($venue, ['name' => 'Court B', 'sort_order' => 2]);

    $listings = collect(test()->withHeader('from', 'frontend-web')
        ->getJson("/api/marketplace/venues/{$venue->id}")
        ->json('data.facility.listings'))->keyBy('name');

    expect($listings['Court A']['photo'])->toEndWith('/storage/listings/court-a.jpg')
        ->and($listings['Court B']['photo'])->toBe('');
});
