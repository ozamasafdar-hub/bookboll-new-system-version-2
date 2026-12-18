<?php

use App\Models\{Business, BusinessMembership, User, Venue};
use App\Services\ProviderRewardRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

function rewardBusiness(string $currency = 'QAR'): array
{
    $user = User::factory()->create(['status' => 'active']);
    $user->assignRole('provider_admin');
    $business = Business::create(['name' => 'Courts', 'username' => uniqid('club'), 'owner_id' => $user->id, 'status' => 'active']);
    Venue::forceCreate(['name' => 'Test court', 'business_id' => $business->id, 'owner_user_id' => $user->id,
        'status' => 'active', 'operator_type' => 'provider', 'currency_override' => $currency]);
    return [$user, $business];
}

beforeEach(function () {
    foreach (['provider_admin', 'super_admin', 'provider_supervisor', 'provider_viewer', 'customer'] as $role) {
        Role::findOrCreate($role, 'web');
    }
    [$this->owner, $this->business] = rewardBusiness();
    $this->url = '/api/admin/provider-rewards';
    $this->draft = ['revision' => 0, 'currency' => 'QAR', 'rules' => ProviderRewardRules::DEFAULTS];
    $this->actingAs($this->owner);
});

it('keeps immutable rule versions per provider and currency and rejects stale edits', function () {
    $this->getJson($this->url)->assertOk()->assertJsonPath('data.revision', 0);
    $this->putJson($this->url, $this->draft)->assertOk()->assertJsonPath('data.revision', 1);
    $this->putJson($this->url, $this->draft)->assertStatus(409);
    $this->draft['revision'] = 1;
    $this->putJson($this->url, $this->draft)->assertOk()->assertJsonPath('data.revision', 1);
    $this->draft['rules']['earn_points'] = 4;
    $this->putJson($this->url, $this->draft)->assertOk()->assertJsonPath('data.revision', 2);
    $this->getJson($this->url)->assertJsonPath('data.rules.earn_points', 4);
    [$other] = rewardBusiness();
    $this->actingAs($other)->getJson($this->url)->assertOk()->assertJsonPath('data.revision', 0);
    $this->putJson($this->url, $this->draft + ['business_id' => $this->business->id])->assertStatus(422);
    $this->getJson($this->url.'?currency=USD')->assertStatus(422);
    $this->assertDatabaseCount('provider_reward_rules', 2);
    $this->assertDatabaseHas('provider_reward_rules', ['revision' => 1, 'created_by' => $this->owner->id]);
});

it('rejects non-owners even if they manage promotions', function (string $role) {
    $user = User::factory()->create(['status' => 'active']);
    $user->assignRole($role);
    $this->actingAs($user)->getJson($this->url)->assertForbidden();
    $this->putJson($this->url, $this->draft)->assertForbidden();
})->with(['provider_viewer', 'provider_supervisor', 'super_admin']);

it('denies an inactive owner membership', function () {
    BusinessMembership::updateOrCreate(['business_id' => $this->business->id, 'user_id' => $this->owner->id],
        ['role' => 'owner', 'scope' => 'all', 'status' => 'revoked']);
    $this->putJson($this->url, $this->draft)->assertForbidden();
});

it('validates reward ranges and eligible services', function (array $invalid) {
    $this->draft['rules'] = $invalid + $this->draft['rules'];
    $this->putJson($this->url, $this->draft)->assertStatus(422);
    $this->assertDatabaseCount('provider_reward_rules', 0);
})->with([[['max_percent' => 101]], [['earn_points' => -1]], [['redeem_points' => 0]],
    [['discount_units' => 0]], [['spend_units' => 0]], [['bookings' => false, 'memberships' => false]]]);

it('previews whole rewards within the cap on net spend without moving any points', function () {
    $this->postJson($this->url.'/example', $this->draft + ['subtotal_minor' => 9999, 'points' => 800])
        ->assertOk()->assertJsonPath('data.discount_minor', 2000)->assertJsonPath('data.points_used', 400)
        ->assertJsonPath('data.points_earned', 79)->assertJsonPath('data.fee_base_minor', 7999);
    $this->assertDatabaseCount('provider_reward_rules', 0);
    $this->assertDatabaseCount('loyalty_points', 0);
});

it('respects currency precision and point thresholds', function () {
    $rules = ProviderRewardRules::DEFAULTS;
    expect(ProviderRewardRules::example($rules, 'JPY', 100, 99)['discount_minor'])->toBe(0)
        ->and(ProviderRewardRules::example($rules, 'JPY', 100, 100)['discount_minor'])->toBe(5)
        ->and(ProviderRewardRules::example($rules, 'KWD', 100000, 200)['discount_minor'])->toBe(10000);
});
