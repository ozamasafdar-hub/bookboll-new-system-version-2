<?php

use App\Models\Listing;
use App\Models\Schedule;
use App\Models\SpecialDay;
use App\Models\TimeBlock;
use App\Models\Venue;
use App\Services\BookingService;
use App\Services\ListingService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->venue = Venue::create([
        'name'                  => 'Hours Test Venue',
        'status'                => Venue::ACTIVE,
        'maps_url'              => 'https://maps.google.com/?q=0,0',
        'min_advance_booking'   => 0,
        'max_bookings_per_slot' => 1,
    ]);

    $this->listing = Listing::create([
        'name'                  => 'Hours Test Court',
        'venue_id'              => $this->venue->id,
        'status'                => 'active',
        'base_price'            => 100,
        'capacity'              => 10,
        'slot_duration'         => 60,
        'show_on_customer'      => true,
        'show_on_admin'         => true,
        'min_advance_minutes'   => 0,
        'payment_options'       => ['cash_on_arrival' => true],
        'max_bookings_per_slot' => 1,
    ]);

    $this->date    = Carbon::parse('next tuesday')->addWeek();
    $this->weekday = strtolower($this->date->format('l'));
});

function validateListingHoursBooking(string $start, string $end, ?string $date = null): array
{
    $service = app(BookingService::class);
    $method  = new ReflectionMethod($service, 'validateBooking');

    return $method->invoke($service, [
        'venue_id'   => test()->venue->id,
        'listing_id' => test()->listing->id,
        'date'       => $date ?? test()->date->toDateString(),
        'start_time' => $start,
        'end_time'   => $end,
        'quantity'   => 1,
    ]);
}

function fetchListingTimeSlots(?string $date = null): array
{
    $request = new Request();
    $request->merge([
        'listing_id' => test()->listing->id,
        'date'       => $date ?? test()->date->toDateString(),
    ]);
    $request->headers->set('from', 'frontend-web');

    $body = json_decode(app(ListingService::class)->fetchTimeSlots($request)->getContent(), true);

    return collect($body['data']['timeSlots'] ?? [])->keyBy('start_time')->all();
}

it('uses live venue hours when listing schedules have inherit_from_location enabled', function () {
    // Venue hours were widened to 06:00-00:00, while the listing still holds
    // an older 09:00-23:00 snapshot marked inherit_from_location = true.
    Schedule::create([
        'venue_id'   => $this->venue->id,
        'listing_id' => null,
        'day'        => $this->weekday,
        'is_open'    => true,
        'start_time' => '06:00',
        'end_time'   => '00:00',
    ]);
    Schedule::create([
        'venue_id'              => $this->venue->id,
        'listing_id'            => $this->listing->id,
        'day'                   => $this->weekday,
        'is_open'               => true,
        'start_time'            => '09:00',
        'end_time'              => '23:00',
        'inherit_from_location' => true,
    ]);

    $slots = fetchListingTimeSlots();
    expect($slots)->toHaveKey('07:00')
        ->and($slots)->toHaveKey('23:00')
        ->and(validateListingHoursBooking('07:00', '08:00'))->toBe([])
        ->and(validateListingHoursBooking('23:00', '00:00'))->toBe([]);
});

it('handles inherited listing rows with null times without returning Outside listing hours', function () {
    Schedule::create([
        'venue_id'   => $this->venue->id,
        'listing_id' => null,
        'day'        => $this->weekday,
        'is_open'    => true,
        'start_time' => '08:00',
        'end_time'   => '22:00',
    ]);
    Schedule::create([
        'venue_id'              => $this->venue->id,
        'listing_id'            => $this->listing->id,
        'day'                   => $this->weekday,
        'is_open'               => true,
        'start_time'            => null,
        'end_time'              => null,
        'inherit_from_location' => true,
    ]);

    $slots = fetchListingTimeSlots();
    expect($slots)->toHaveKey('10:00')
        ->and(validateListingHoursBooking('10:00', '11:00'))->toBe([]);
});

it('still rejects bookings outside explicit custom listing hours', function () {
    Schedule::create([
        'venue_id'   => $this->venue->id,
        'listing_id' => null,
        'day'        => $this->weekday,
        'is_open'    => true,
        'start_time' => '06:00',
        'end_time'   => '00:00',
    ]);
    Schedule::create([
        'venue_id'              => $this->venue->id,
        'listing_id'            => $this->listing->id,
        'day'                   => $this->weekday,
        'is_open'               => true,
        'start_time'            => '10:00',
        'end_time'              => '20:00',
        'inherit_from_location' => false,
    ]);

    expect(validateListingHoursBooking('07:00', '08:00'))
        ->toHaveKey('start_time', 'Outside listing hours')
        ->and(validateListingHoursBooking('10:00', '11:00'))->toBe([]);
});

it('honors listing-specific active special day time blocks and ignores inactive ones', function () {
    Schedule::create([
        'venue_id'   => $this->venue->id,
        'listing_id' => null,
        'day'        => $this->weekday,
        'is_open'    => true,
        'start_time' => '08:00',
        'end_time'   => '23:00',
    ]);
    Schedule::create([
        'venue_id'              => $this->venue->id,
        'listing_id'            => $this->listing->id,
        'day'                   => $this->weekday,
        'is_open'               => true,
        'start_time'            => '10:00',
        'end_time'              => '18:00',
        'inherit_from_location' => false,
    ]);

    // Venue-wide special day restricts to 10:00-14:00, while listing-specific
    // special day extends this listing to 18:00-23:00.
    $venueSpecial = SpecialDay::create([
        'venue_id'   => $this->venue->id,
        'listing_id' => null,
        'date'       => $this->date->toDateString(),
        'type'       => 'special',
        'status'     => 'active',
    ]);
    TimeBlock::create([
        'special_day_id' => $venueSpecial->id,
        'start_time'     => '10:00',
        'end_time'       => '14:00',
    ]);

    $listingSpecial = SpecialDay::create([
        'venue_id'   => $this->venue->id,
        'listing_id' => $this->listing->id,
        'date'       => $this->date->toDateString(),
        'type'       => 'special',
        'status'     => 'active',
    ]);
    TimeBlock::create([
        'special_day_id' => $listingSpecial->id,
        'start_time'     => '18:00',
        'end_time'       => '23:00',
    ]);

    $slots = fetchListingTimeSlots();
    expect($slots)->toHaveKey('19:00')
        ->and(validateListingHoursBooking('19:00', '20:00'))->toBe([]);

    // Deactivating both special days falls back to the regular listing hours.
    $listingSpecial->update(['status' => 'inactive']);
    $venueSpecial->update(['status' => 'inactive']);

    expect(validateListingHoursBooking('19:00', '20:00'))
        ->toHaveKey('start_time', 'Outside listing hours');
});

it('accepts a 23:00-00:00 booking on schedules ending at 23:59 or 24:00', function () {
    foreach (['23:59', '24:00'] as $endTime) {
        Schedule::where('venue_id', $this->venue->id)->delete();

        Schedule::create([
            'venue_id'   => $this->venue->id,
            'listing_id' => null,
            'day'        => $this->weekday,
            'is_open'    => true,
            'start_time' => '00:00',
            'end_time'   => $endTime,
        ]);
        Schedule::create([
            'venue_id'              => $this->venue->id,
            'listing_id'            => $this->listing->id,
            'day'                   => $this->weekday,
            'is_open'               => true,
            'start_time'            => '00:00',
            'end_time'              => $endTime,
            'inherit_from_location' => false,
        ]);

        expect(validateListingHoursBooking('23:00', '00:00'))->toBe([]);
    }
});

it('accepts cross-midnight bookings across split late-night and 00:00 blocks without over-allowing past closing', function () {
    foreach ([null, $this->listing->id] as $listingId) {
        Schedule::create([
            'venue_id'              => $this->venue->id,
            'listing_id'            => $listingId,
            'day'                   => $this->weekday,
            'is_open'               => true,
            'start_time'            => '00:00',
            'end_time'              => '02:00',
            'inherit_from_location' => false,
        ]);
        Schedule::create([
            'venue_id'              => $this->venue->id,
            'listing_id'            => $listingId,
            'day'                   => $this->weekday,
            'is_open'               => true,
            'start_time'            => '09:00',
            'end_time'              => '23:30',
            'inherit_from_location' => false,
        ]);
    }

    expect(validateListingHoursBooking('23:30', '00:30'))->toBe([])
        ->and(validateListingHoursBooking('01:30', '03:00'))->toHaveKey('start_time');
});
