<?php

use App\Models\{Business, Venue};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Http, Mail, Notification, Schema};
use Nnjeim\World\Models\{City, Country, State};
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

it('lets a new active provider accept the terms, add a venue and both listing types, then save their website', function () {
    Http::preventStrayRequests();
    Mail::fake();
    Notification::fake();
    config(['api-restriction.disable_in_local' => true, 'business_wallet.enabled' => true]);
    Role::findOrCreate('provider_admin', 'web');
    $country = Country::create([
        'name' => 'Qatar', 'iso2' => 'QA', 'iso3' => 'QAT', 'phone_code' => '974',
        'region' => 'Asia', 'subregion' => 'Asia', 'status' => 1,
    ]);
    DB::table('currencies')->insert([
        'country_id' => $country->id, 'name' => 'Qatari Riyal', 'code' => 'QAR',
        'precision' => 2, 'symbol' => 'QAR', 'symbol_native' => 'QAR',
        'symbol_first' => 1, 'decimal_mark' => '.', 'thousands_separator' => ',',
    ]);
    $state = State::create(['name' => 'Doha', 'country_id' => $country->id, 'country_code' => 'QAT']);
    $coordinates = Schema::hasColumns('cities', ['latitude', 'longitude'])
        ? ['latitude' => 25.2854, 'longitude' => 51.531] : [];
    $city = City::create([
        'name' => 'Doha', 'country_id' => $country->id, 'country_code' => 'QAT', 'state_id' => $state->id, 'status' => 1,
        ...$coordinates,
    ]);
    Venue::forceCreate(['name' => 'Another business', 'status' => 'active', 'city_id' => $city->id]);
    $policy = DB::table('platform_policies')->insertGetId([
        'workspace' => 'main', 'document' => 'provider', 'version' => 1,
        'snapshot' => '{}', 'content' => json_encode(['summary' => 'Provider terms']),
        'effective_at' => now('UTC')->subMinute(),
    ]);

    $signup = $this->withHeader('from', 'admin-web')->postJson('/api/business/register', [
        'name' => 'Test Owner', 'business_name' => 'City Club', 'username' => 'city-club',
        'business_types' => ['sports_facility', 'gym'], 'phone' => '+97455500001', 'country_id' => $country->id,
        'email' => 'city-club@example.test', 'password' => 'example-secret', 'password_confirmation' => 'example-secret',
    ])->assertCreated()->json('data');
    $owner = $signup['user']['id'];
    $business = $signup['business']['id'];
    expect($signup['business']['brand_enabled'])->toBeTrue()
        ->and($signup['business']['status'])->toBe(Business::STATUS_ACTIVE);
    $storefront = '/api/marketplace/brand?slug=city-club';
    $this->getJson($storefront)->assertOk()->assertJsonPath('data.brand.businessId', (string) $business)
        ->assertJsonPath('data.brand.name', 'City Club')->assertJsonPath('data.brand.enabled', true);
    $this->withToken($signup['token']);
    $this->getJson('/api/me')->assertOk()->assertJsonPath('data.user.id', $owner);
    $this->getJson('/api/admin/reference-data')->assertStatus(428)->assertJsonPath('code', 'policy_required');
    $this->postJson('/api/business/agreements', [
        'accepted' => true, 'policy_id' => $policy, 'subject_id' => $business,
        'user_id' => $owner, 'locale' => 'en', 'surface' => 'dashboard',
    ])->assertOk()->assertJsonPath('data.pending', false);
    $this->getJson('/api/admin/reference-data')->assertOk()->assertJsonCount(0, 'data.venues')
        ->assertJsonCount(0, 'data.listings')->assertJsonPath('data.scope.owner_user_id', $owner);
    $this->getJson('/api/admin/membership-listings')->assertOk()->assertJsonCount(0, 'data.programs');

    $this->withoutToken()->getJson('/api/business/countries')->assertOk()->assertJsonFragment([
        'id' => $country->id, 'name' => 'Qatar', 'iso2' => 'QA', 'currency' => 'QAR',
    ]);
    $cityPicker = '/api/admin/locations/cities?country_id='.$country->id;
    $plainCity = $this->withToken($signup['token'])->getJson($cityPicker)
        ->assertOk()->assertJsonCount(1, 'data.cities')->assertJsonPath('data.cities.0.id', $city->id)
        ->assertJsonPath('data.cities.0.name', 'Doha')->assertJsonPath('data.cities.0.country_id', $country->id)
        ->assertJsonPath('data.cities.0.state_id', $state->id)
        ->assertJsonMissingPath('data.cities.0.latitude')->assertJsonMissingPath('data.cities.0.longitude')
        ->json('data.cities.0');
    $this->getJson($cityPicker.'&map_center=1')->assertOk()
        ->assertJsonPath('data.cities.0', $plainCity + $coordinates);

    // Earlier setup clients sent the same review flag for venues and listings.
    $venueData = [
        'name' => 'City Courts', 'country_id' => (string) $country->id, 'city_id' => (string) $city->id,
        'phone' => '+97455500001', 'currency_override' => null, 'approval_status' => 'pending',
        'owner_user_id' => null, 'status' => 'active',
    ];
    $this->postJson('/api/admin/venues/dashboard', $venueData)
        ->assertUnprocessable()->assertJsonValidationErrors('latitude');
    $this->assertDatabaseMissing('venues', ['name' => 'City Courts']);
    $venue = (int) $this->postJson('/api/admin/venues/dashboard', $venueData + [
        'latitude' => 25.28, 'longitude' => 51.53,
    ])->assertOk()->assertJsonPath('data.location.name', 'City Courts')
        ->assertJsonPath('data.location.approval_status', 'approved')
        ->assertJsonPath('data.location.google_maps_url', 'https://www.google.com/maps/search/?api=1&query=25.2800000,51.5300000')
        ->json('data.location.id');
    $this->assertDatabaseHas('venues', [
        'id' => $venue, 'owner_user_id' => $owner, 'created_by' => $owner,
        'business_id' => $business, 'approval_status' => 'approved',
    ]);
    $this->putJson('/api/admin/venues/dashboard/'.$venue, $venueData + [
        'latitude' => 25.28, 'longitude' => 51.53,
    ])->assertOk()->assertJsonPath('data.location.approval_status', 'approved');
    $this->postJson('/api/admin/listings/dashboard', [
        'name' => 'Court 1', 'location_id' => $venue, 'base_price' => 60, 'slot_duration' => 60,
        'approval_status' => 'pending', 'show_on_marketplace' => true, 'show_on_provider_site' => true,
    ])->assertSuccessful();
    $this->postJson('/api/admin/subscriptions/programs', [
        'name' => 'Club membership', 'location_id' => $venue, 'monthly_price' => 120,
        'is_draft' => false, 'show_on_marketplace' => true, 'show_on_provider_site' => true,
    ])->assertOk()->assertJsonPath('data.program.approval_status', 'pending');

    $this->getJson('/api/admin/reference-data')->assertOk()->assertJsonCount(1, 'data.venues')
        ->assertJsonPath('data.venues.0.name', 'City Courts')->assertJsonPath('data.listings.0.name', 'Court 1')
        ->assertJsonCount(1, 'data.listings')->assertJsonPath('data.listings.0.venue_id', $venue)
        ->assertJsonPath('data.listings.0.approval_status', 'pending');
    $this->getJson('/api/admin/membership-listings')->assertOk()->assertJsonCount(1, 'data.programs')
        ->assertJsonPath('data.programs.0.name', 'Club membership')
        ->assertJsonPath('data.programs.0.approval_status', 'pending')
        ->assertJsonPath('data.programs.0.location_id', (string) $venue)
        ->assertJsonPath('data.programs.0.is_draft', false);
    $this->putJson('/api/admin/site-settings', [
        'brand_name' => 'City Club', 'brand_tagline' => 'Come and play',
        'brand_primary' => '#2463EB', 'brand_accent' => '#056458',
        'brand_logo_url' => 'https://example.test/logo.png',
    ])->assertOk();
    $this->getJson('/api/admin/site-settings')->assertOk()->assertJsonPath('data.mode', 'provider')
        ->assertJsonPath('data.settings.brand_enabled', true)
        ->assertJsonPath('data.settings.brand_tagline', 'Come and play')
        ->assertJsonPath('data.settings.brand_primary', '#2463EB')
        ->assertJsonPath('data.settings.brand_logo_url', 'https://example.test/logo.png');
    $saved = Business::findOrFail($business);
    expect($saved->status)->toBe(Business::STATUS_ACTIVE)->and($saved->wallet_bank_profile)->toBeNull();

    // Neither content editor should undo an explicit unpublish.
    $this->putJson('/api/admin/site-settings', ['brand_enabled' => false])->assertOk();
    $this->putJson('/api/admin/site-settings', ['brand_tagline' => 'Updated'])->assertOk();
    $this->putJson('/api/business/brand', ['brand_name' => 'Updated Club'])->assertOk();
    $this->withoutToken()->getJson($storefront)->assertOk()->assertJsonPath('data.brand', null);
    $this->getJson($storefront.'&preview=1')->assertOk()->assertJsonPath('data.brand.name', 'Updated Club')
        ->assertJsonPath('data.brand.enabled', false);
});
