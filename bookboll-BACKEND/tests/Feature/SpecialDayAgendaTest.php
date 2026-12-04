<?php

use App\Models\Listing;
use App\Models\LoyaltyTier;
use App\Models\User;
use App\Models\Venue;
use Database\Seeders\LoyaltyTierTableSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(LoyaltyTierTableSeeder::class);
    $admin = User::factory()->create(['status' => User::ACTIVE, 'loyalty_tier_id' => LoyaltyTier::firstOrFail()->id]);
    $role = Role::findOrCreate('super_admin', 'web');
    $role->givePermissionTo(Permission::findOrCreate('manage_listings', 'web'));
    $admin->assignRole($role);
    $this->actingAs($admin);
    $venue = Venue::create(['name' => 'Arena', 'status' => Venue::ACTIVE, 'maps_url' => 'https://example.org']);
    $listing = Listing::create(['name' => 'Court A', 'venue_id' => $venue->id, 'status' => 'active',
        'base_price' => 75, 'capacity' => 2, 'slot_duration' => 60, 'max_bookings_per_slot' => 1,
        'payment_options' => ['cash_on_arrival' => true]]);
    $this->url = '/api/admin/special-days/dashboard';
    $this->closure = ['location_id' => $venue->id, 'date' => '2027-03-24', 'type' => 'holiday', 'name' => 'Repairs'];
    $this->schedule = array_merge($this->closure, ['listing_id' => $listing->id, 'type' => 'custom', 'name' => 'Split hours',
        'windows' => [
            ['open_time' => '09:00', 'close_time' => '12:00', 'price' => 95, 'currency' => 'qar'],
            ['open_time' => '18:00', 'close_time' => '00:00', 'price' => 110, 'currency' => 'qar'],
        ]]);
});

it('keeps separate scopes and all opening windows on the same date', function () {
    $saved = $this->postJson($this->url, ['create_only' => true, 'rows' => [$this->closure, $this->schedule]])
        ->assertOk()->assertJsonCount(3, 'data.special_days')->json('data.special_days');
    $closureId = collect($saved)->firstWhere('is_closed', true)['id'];
    $scheduleId = explode('-', collect($saved)->firstWhere('name', 'Split hours')['id'])[0];
    $updated = $this->schedule;
    $updated['windows'][1]['open_time'] = '17:00';
    $this->putJson("$this->url/$scheduleId", $updated)->assertOk()
        ->assertJsonCount(2, 'data.special_days')->assertJsonFragment(['open_time' => '09:00', 'custom_price' => 95])
        ->assertJsonFragment(['open_time' => '17:00', 'custom_price' => 110]);
    $this->putJson("$this->url/$scheduleId", $this->closure)->assertStatus(409);
    array_shift($updated['windows']);
    $this->putJson("$this->url/$scheduleId", $updated)->assertOk()->assertJsonCount(1, 'data.special_days');
    $this->deleteJson("$this->url/$scheduleId")->assertOk();
    $this->getJson($this->url)->assertOk()->assertJsonCount(1, 'data.special_days')
        ->assertJsonPath('data.special_days.0.id', $closureId);
});

it('rejects overlapping windows and rolls back every row of a conflicting batch', function () {
    $this->postJson($this->url, ['rows' => [$this->closure]])->assertOk();
    $this->postJson($this->url, ['create_only' => true, 'rows' => [$this->schedule, $this->closure]])->assertStatus(409);
    $invalid = $this->schedule;
    $invalid['windows'][1]['open_time'] = '11:30';
    $this->postJson($this->url, ['rows' => [$invalid]])->assertStatus(422);
    $this->getJson($this->url)->assertOk()->assertJsonCount(1, 'data.special_days');
    $legacy = $this->schedule;
    unset($legacy['windows']);
    $this->postJson($this->url, ['rows' => [$legacy + ['open_time' => '17:00', 'close_time' => '22:00']]])
        ->assertOk()->assertJsonCount(1, 'data.special_days')->assertJsonPath('data.special_days.0.open_time', '17:00');
});
