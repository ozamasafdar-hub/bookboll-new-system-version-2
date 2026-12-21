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

it('bulk edits exact rows while preserving their dates scopes and unselected changes', function () {
    $this->postJson($this->url, ['rows' => [$this->closure, $this->schedule,
        array_merge($this->closure, ['date' => '2027-03-25', 'name' => 'Untouched'])]])->assertOk();
    $days = \App\Models\SpecialDay::orderBy('id')->get();
    $ids = $days->take(2)->pluck('id')->all();
    $scopes = $days->take(2)->map(fn ($d) => [$d->date->format('Y-m-d'), $d->venue_id, $d->listing_id])->all();
    $scheduledDay = $days->firstWhere('description', 'Split hours');
    $blocks = $scheduledDay->timeBlocks()->get()->toArray();
    $this->patchJson('/api/admin/special-days/dashboard-bulk', ['ids' => $ids, 'changes' => ['name' => 'Renamed']])
        ->assertOk()->assertJsonPath('data.updated', 2);
    expect($scheduledDay->fresh()->timeBlocks()->get()->toArray())->toBe($blocks);
    $this->patchJson('/api/admin/special-days/dashboard-bulk', ['ids' => $ids, 'changes' => [
        'type' => 'custom', 'windows' => [['open_time' => '17:00', 'close_time' => '00:00']],
        'custom_price' => 125, 'price_multiplier' => 1,
    ]])->assertOk()->assertJsonPath('data.updated', 2);
    foreach ($ids as $i => $id) {
        $day = \App\Models\SpecialDay::with('timeBlocks')->findOrFail($id);
        expect([$day->date->format('Y-m-d'), $day->venue_id, $day->listing_id])->toBe($scopes[$i]);
        expect($day->description)->toBe('Renamed');
        expect($day->timeBlocks)->toHaveCount(1);
        expect((float)$day->timeBlocks[0]->price_per_hour)->toBe(125.0);
    }
    expect($days[2]->fresh()->description)->toBe('Untouched');
    $this->postJson('/api/admin/special-days/dashboard-clear', ['ids' => $ids])->assertOk()->assertJsonPath('data.deleted', 2);
    expect(\App\Models\SpecialDay::pluck('id')->all())->toBe([$days[2]->id]);
});

it('rejects invalid bulk schedules and missing rows without changing any selected record', function () {
    $this->postJson($this->url, ['rows' => [$this->closure, $this->schedule]])->assertOk();
    $ids = \App\Models\SpecialDay::pluck('id')->all();
    $url = '/api/admin/special-days/dashboard-bulk';
    $this->patchJson($url, ['ids'=>$ids, 'changes'=>['name'=>'Should not save', 'type'=>'custom', 'windows'=>[
        ['open_time'=>'09:00','close_time'=>'12:00'], ['open_time'=>'11:00','close_time'=>'13:00'],
    ]]])->assertStatus(422);
    $this->patchJson($url, ['ids'=>[...$ids, 999999], 'changes'=>['name'=>'Should not save']])->assertStatus(409);
    $this->patchJson($url, ['ids'=>$ids, 'changes'=>['type'=>'custom']])->assertStatus(422);
    $this->patchJson($url, ['ids'=>$ids, 'changes'=>['location_id'=>99]])->assertStatus(422);
    $this->patchJson($url, ['ids'=>$ids, 'changes'=>['custom_price'=>20]])->assertStatus(422);
    expect(\App\Models\SpecialDay::orderBy('id')->pluck('description')->all())->toEqualCanonicalizing(['Repairs','Split hours']);
});

it('allows a provider to edit owned rows but atomically rejects foreign rows and deletion', function () {
    $provider = User::factory()->create(['status'=>User::ACTIVE, 'loyalty_tier_id'=>LoyaltyTier::firstOrFail()->id]);
    $role = Role::findOrCreate('provider_admin', 'web');
    $role->givePermissionTo(Permission::findOrCreate('manage_listings','web'));
    $provider->assignRole($role);
    dashboardBusinessFor($provider);
    $owned = Venue::create(['name'=>'Owned venue','owner_user_id'=>$provider->id,'status'=>Venue::ACTIVE,'maps_url'=>'https://example.org']);
    $this->postJson($this->url, ['rows'=>[$this->closure, array_merge($this->closure,['location_id'=>$owned->id,'name'=>'Owned'])]])->assertOk();
    $ids = \App\Models\SpecialDay::orderBy('id')->pluck('id')->all();
    $this->actingAs($provider);
    $this->patchJson('/api/admin/special-days/dashboard-bulk', ['ids'=>$ids,'changes'=>['name'=>'Forbidden']])->assertForbidden();
    $this->postJson('/api/admin/special-days/dashboard-clear',['ids'=>$ids])->assertForbidden();
    expect(\App\Models\SpecialDay::orderBy('id')->pluck('description')->all())->toBe(['Repairs','Owned']);
    $this->patchJson('/api/admin/special-days/dashboard-bulk', ['ids'=>[$ids[1]],'changes'=>['name'=>'Allowed']])->assertOk();
    expect(\App\Models\SpecialDay::find($ids[1])->description)->toBe('Allowed');
});

it('saves an overnight window against one date, preserves midnight and rejects overlapping hours', function () {
    $row = $this->schedule;
    $row['windows'] = [['open_time'=>'10:00','close_time'=>'02:00']];
    $saved = $this->postJson($this->url, ['create_only'=>true,'rows'=>[$row]])
        ->assertOk()->assertJsonCount(1, 'data.special_days')->assertJsonPath('data.special_days.0.close_time', '02:00')
        ->json('data.special_days.0');
    expect($saved['date'])->toBe($row['date']);
    $id = explode('-', $saved['id'])[0];
    $invalid = $row;
    $invalid['windows'][] = ['open_time'=>'22:30','close_time'=>'23:00'];
    $this->putJson("$this->url/$id", $invalid)->assertStatus(422);
    $invalid['windows'] = [['open_time'=>'10:00','close_time'=>'10:00']];
    $this->putJson("$this->url/$id", $invalid)->assertStatus(422);
    $this->getJson($this->url)->assertJsonPath('data.special_days.0.close_time', '02:00');
    $row['windows'][0]['close_time'] = '00:00';
    $this->putJson("$this->url/$id", $row)->assertOk()->assertJsonPath('data.special_days.0.close_time', '00:00');
    $this->patchJson('/api/admin/special-days/dashboard-bulk', ['ids'=>[(int)$id], 'changes'=>[
        'type'=>'custom', 'windows'=>[['open_time'=>'10:00','close_time'=>'02:00']],
    ]])->assertOk();
    $this->getJson($this->url)->assertJsonCount(1, 'data.special_days')->assertJsonPath('data.special_days.0.close_time', '02:00');
});
