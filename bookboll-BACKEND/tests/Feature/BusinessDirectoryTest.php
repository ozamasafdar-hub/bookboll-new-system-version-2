<?php

use App\Models\{Business, BusinessMembership, ClassProgram, Listing, User, Venue};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Nnjeim\World\Models\{City, Country, State};
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    foreach (['super_admin', 'provider_admin', 'facility_admin'] as $role) {
        Role::findOrCreate($role, 'web');
    }
    $this->country = Country::create(['name'=>'Test Country', 'iso2'=>'ZQ', 'iso3'=>'ZQA', 'phone_code'=>'0', 'region'=>'Asia', 'subregion'=>'Asia', 'status'=>1]);
    $state = State::create(['name'=>'Test State', 'country_id'=>$this->country->id, 'country_code'=>'ZQA']);
    $this->city = City::create(['name'=>'Test City', 'country_id'=>$this->country->id, 'country_code'=>'ZQA', 'state_id'=>$state->id, 'status'=>1]);
    $this->owner = User::factory()->create(['status'=>'active'])->assignRole('provider_admin');
    $this->business = Business::create([
        'name'=>'Club', 'username'=>'club', 'owner_id'=>$this->owner->id, 'country_id'=>$this->country->id,
        'brand_logo_url'=>'https://example.test/logo.png', 'status'=>'active',
    ]);
    $this->venue = Venue::forceCreate(['name'=>'Indoor', 'business_id'=>$this->business->id, 'city_id'=>$this->city->id]);
    $this->legacy = Venue::forceCreate(['name'=>'Outdoor', 'owner_user_id'=>$this->owner->id, 'city_id'=>$this->city->id]);
    foreach ([$this->venue, $this->legacy] as $venue) {
        Listing::create(['name'=>'Court', 'venue_id'=>$venue->id, 'base_price'=>50, 'capacity'=>2, 'slot_duration'=>60, 'payment_options'=>['cash_on_arrival']]);
        ClassProgram::create(['name'=>'Training', 'venue_id'=>$venue->id]);
    }
});

it('shows real business metadata and counts each listing under its current operator once', function () {
    $admin = User::factory()->create(['status'=>'active'])->assignRole('super_admin');
    $other = Business::create(['name'=>'New operator', 'username'=>'new-club', 'status'=>'active']);
    ClassProgram::forceCreate(['name'=>'Transferred', 'venue_id'=>$this->venue->id, 'operator_type'=>'provider', 'operating_business_id'=>$other->id]);
    ClassProgram::forceCreate(['name'=>'Platform', 'venue_id'=>$this->venue->id, 'operator_type'=>'bookboll']);
    ClassProgram::create(['name'=>'Standalone', 'mapped_owner_user_id'=>$this->owner->id]);
    $rows = collect($this->actingAs($admin)->getJson('/api/admin/businesses')->assertOk()->json('data.businesses.data'))->keyBy('id');
    $club = $rows[$this->business->id];
    expect($club['brand_logo_url'])->toBe('https://example.test/logo.png')
        ->and($club['created_at'])->toBe($this->business->created_at->toIso8601String())
        ->and($club['cities'])->toBe([['id'=>$this->city->id, 'name'=>'Test City', 'country_id'=>$this->country->id]])
        ->and($club['venue_count'])->toBe(2)
        ->and($club['venue_listing_count'])->toBe(2)
        ->and($club['membership_listing_count'])->toBe(3)
        ->and($club['listing_count'])->toBe(5)
        ->and($rows[$other->id]['listing_count'])->toBe(1)
        ->and($rows[$other->id]['cities'])->toBe([]);
});

it('limits directory totals and city names to the assigned venue', function () {
    $manager = User::factory()->create(['status'=>'active', 'assigned_location_ids'=>[$this->venue->id]])->assignRole('facility_admin');
    BusinessMembership::create(['business_id'=>$this->business->id, 'user_id'=>$manager->id, 'role'=>'facility_admin', 'scope'=>'selected', 'location_ids'=>[$this->venue->id], 'status'=>'active']);
    $this->venue->update(['city_id'=>null]);
    $this->actingAs($manager)->getJson('/api/admin/businesses')->assertOk()
        ->assertJsonCount(1, 'data.businesses.data')
        ->assertJsonPath('data.businesses.data.0.cities', [])
        ->assertJsonPath('data.businesses.data.0.venue_count', 1)
        ->assertJsonPath('data.businesses.data.0.venue_listing_count', 1)
        ->assertJsonPath('data.businesses.data.0.membership_listing_count', 1)
        ->assertJsonPath('data.businesses.data.0.listing_count', 2);
});
