<?php

use App\Models\Business;
use App\Models\BusinessMembership;
use App\Models\City;
use App\Models\ClassProgram;
use App\Models\MarketSetting;
use App\Models\User;
use App\Support\CommissionPolicy;
use App\Support\Capabilities;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Nnjeim\World\Models\Country;
use Nnjeim\World\Models\State;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->freezeSecond();
    foreach (['super_admin','provider_admin','facility_admin','junior_employee'] as $name) {
        $role = Role::findOrCreate($name, 'web');
        foreach (Capabilities::roleMap()[$name] ?? [] as $key) {
            $role->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate($key, 'web'));
        }
    }
    $this->admin = User::factory()->create(['status'=>'active'])->assignRole('super_admin');
    $this->owner = User::factory()->create(['status'=>'active'])->assignRole('provider_admin');
    $this->country = Country::create(['name'=>'Rules Country','iso2'=>'ZQ','iso3'=>'ZQA','phone_code'=>'0','region'=>'Asia','subregion'=>'Asia','status'=>1]);
    $state = State::create(['name'=>'Rules State','country_id'=>$this->country->id,'country_code'=>'ZQA']);
    $this->city = City::create(['name'=>'Rules City','country_id'=>$this->country->id,'country_code'=>'ZQA','state_id'=>$state->id,'status'=>1]);
    $this->business = Business::create(['name'=>'Rules Business','username'=>'rules-business','owner_id'=>$this->owner->id,'country_id'=>$this->country->id,'plan'=>'free','status'=>'active']);
    BusinessMembership::create(['business_id'=>$this->business->id,'user_id'=>$this->owner->id,'role'=>'owner','scope'=>'all','status'=>'active']);
    $this->pool = courtPool(2,['court'=>['max'=>1]]);
    $this->venue = $this->pool['listings']['court']->venue;
    $this->venue->forceFill(['business_id'=>$this->business->id,'owner_user_id'=>$this->owner->id,'city_id'=>$this->city->id,'country_id'=>$this->country->id])->save();
    $this->listing = $this->pool['listings']['court'];
    $this->listing->forceFill(['commission_rate'=>null,'website_commission_rate'=>null])->save();
    $this->url = '/api/admin/commercial-terms';
    $this->actingAs($this->owner,'sanctum');
});

it('quotes the same fees as checkout and keeps host fees, tax and deposits separate', function () {
    MarketSetting::create(['scope'=>'country','scope_id'=>$this->country->id,'values'=>['event'=>13,'facility'=>9]]);
    MarketSetting::create(['scope'=>'city','scope_id'=>$this->city->id,'values'=>['program'=>8,'event'=>6.25]]);
    $this->business->forceFill(['website_commission_rate'=>7.25,'membership_collection_commission_rate'=>3])->save();
    $this->venue->forceFill(['collection_commission_rate'=>4.75])->save();
    $this->listing->forceFill(['commission_rate'=>0,'offline_commission_rate'=>4,
        'payment_options'=>['online_deposit_pct'=>40]])->save();
    $program = ClassProgram::create(['name'=>'Squash club','venue_id'=>$this->venue->id,'website_commission_rate'=>0]);
    $response = $this->getJson($this->url)->assertOk()->assertHeader('Cache-Control','no-store, private')
        ->assertJsonPath('data.venues.0.bookings.rates.marketplace.source','country')
        ->assertJsonPath('data.venues.0.bookings.rates.marketplace.rate',9)
        ->assertJsonPath('data.venues.0.memberships.rates.marketplace.source','city')
        ->assertJsonPath('data.venues.0.memberships.rates.marketplace.rate',8)
        ->assertJsonPath('data.venues.0.event.source','city')->assertJsonPath('data.venues.0.event.rate',6.25)
        ->assertJsonMissingPath('data.venues.0.bookings.items.0.payment_options')
        ->assertJsonMissingPath('data.history');
    $group = $response->json('data.venues.0');
    $listing = collect($group['bookings']['items'])->firstWhere('id', $this->listing->id);
    expect($listing['rates']['marketplace'])->toBe(['rate'=>0,'source'=>'listing'])
        ->and($listing['rates']['website'])->toBe(['rate'=>7.25,'source'=>'business'])
        ->and($listing['rates']['collection'])->toBe(['rate'=>4.75,'source'=>'venue'])
        ->and($listing['rates']['offline'])->toBe(['rate'=>0,'source'=>'no_fee']);
    $membership = $group['memberships']['items'][0]['rates'];
    expect($membership['website'])->toBe(['rate'=>0,'source'=>'listing'])
        ->and($membership['collection'])->toBe(['rate'=>3,'source'=>'business']);
    foreach ($membership as $key => $result) {
        expect($result)->toEqual(CommissionPolicy::membershipRate($program->fresh(), $key));
        expect($listing['rates'][$key])->toEqual(CommissionPolicy::resolve($this->listing->fresh(), $key === 'website' ? 'site' : $key));
    }
});

it('reflects the next rate without a saved copy and only serves GET for the signed in provider', function () {
    $this->getJson($this->url)->assertOk()->assertJsonPath('data.venues.0.bookings.rates.website.source','global');
    $this->business->forceFill(['website_commission_rate'=>0])->save();
    $this->getJson($this->url)->assertOk()->assertJsonPath('data.venues.0.bookings.rates.website.source','business')
        ->assertJsonPath('data.venues.0.bookings.rates.website.rate',0);
    $this->getJson($this->url.'?business_id=99')->assertUnprocessable();
    $this->postJson($this->url,['website_commission_rate'=>9])->assertStatus(405);
    $this->putJson($this->url,['website_commission_rate'=>9])->assertStatus(405);
    expect((float)$this->business->fresh()->website_commission_rate)->toBe(0.0);
    $this->actingAs($this->admin,'sanctum')->getJson($this->url)->assertForbidden();
    $staff = User::factory()->create(['status'=>'active','owner_user_id'=>$this->owner->id])->assignRole('junior_employee');
    $this->actingAs($staff,'sanctum')->getJson($this->url)->assertForbidden();
});

it('excludes foreign operators even with stale owner references and handles provider plans without venues', function () {
    $other = Business::create(['name'=>'Other business','username'=>'other-terms','owner_id'=>User::factory()->create()->id,'plan'=>'free']);
    $this->venue->forceFill(['business_id'=>$other->id])->save();
    $this->getJson($this->url)->assertOk()->assertJsonCount(1,'data.venues')->assertJsonPath('data.venues.0.id',0)
        ->assertJsonCount(0,'data.venues.0.bookings.items')->assertJsonMissingPath('data.venues.0.event');
    $this->venue->forceFill(['business_id'=>$this->business->id])->save();
    ClassProgram::forceCreate(['venue_id'=>$this->venue->id,'name'=>'Company plan','operator_type'=>'bookboll']);
    ClassProgram::forceCreate(['venue_id'=>$this->venue->id,'name'=>'Other plan','operator_type'=>'provider','operating_business_id'=>$other->id]);
    ClassProgram::forceCreate(['name'=>'Unassigned plan','operator_type'=>'provider','operating_business_id'=>$this->business->id]);
    $this->getJson($this->url)->assertOk()->assertJsonCount(2,'data.venues')
        ->assertJsonCount(0,'data.venues.0.memberships.items')
        ->assertJsonPath('data.venues.1.memberships.items.0.name','Unassigned plan');
});

it('honours venue, listing and membership assignments for provider staff', function () {
    $allowed = ClassProgram::create(['venue_id'=>$this->venue->id,'name'=>'Allowed plan']);
    ClassProgram::create(['venue_id'=>$this->venue->id,'name'=>'Private plan']);
    $other = $this->venue->replicate();
    $other->name = 'Second venue';
    $other->save();
    $staff = User::factory()->create(['status'=>'active','owner_user_id'=>$this->owner->id])->assignRole('facility_admin');
    $staff->forceFill(['assigned_location_ids'=>[$this->venue->id],'assigned_listing_ids'=>[999999],
        'assigned_program_ids'=>[$allowed->id]])->save();
    BusinessMembership::create(['business_id'=>$this->business->id,'user_id'=>$staff->id,'role'=>'facility_admin','scope'=>'all','status'=>'active']);
    $this->actingAs($staff,'sanctum')->getJson($this->url)->assertOk()->assertJsonCount(1,'data.venues')
        ->assertJsonPath('data.venues.0.id',$this->venue->id)->assertJsonCount(0,'data.venues.0.bookings.items')
        ->assertJsonCount(1,'data.venues.0.memberships.items')
        ->assertJsonPath('data.venues.0.memberships.items.0.id',$allowed->id);
});
