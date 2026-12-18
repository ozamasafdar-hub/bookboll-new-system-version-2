<?php

use App\Models\{User, Business, BusinessMembership};
use App\Support\Capabilities;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

function taxActor(string $role = 'provider_admin', array $permissions = [], string $scope = 'all'): User
{
    $user = User::factory()->create(['status' => 'active', 'custom_permissions' => $permissions]);
    $user->assignRole(Role::findOrCreate($role, 'web'));
    $business = Business::create(['name' => 'Tax QA', 'username' => uniqid('tax-'), 'owner_id' => $user->id,
        'legacy_owner_id' => $user->id, 'status' => 'active']);
    BusinessMembership::create(['business_id' => $business->id, 'user_id' => $user->id,
        'role' => $role === 'provider_admin' ? 'owner' : $role, 'status' => 'active', 'scope' => $scope, 'version' => 1]);
    Sanctum::actingAs($user->fresh());
    return $user;
}

beforeEach(function () {
    config(['preview.workspace' => true]);
    $this->url = '/api/business/settings/taxes';
    $this->group = ['name' => 'Standard', 'pricing' => 'inclusive', 'registration_number' => 'AB-123',
        'components' => [['name' => 'State', 'rate_bps' => 525], ['name' => 'Local', 'rate_bps' => 125]],
        'active' => true, 'revision' => 0, 'effective_from' => '2027-01-01'];
});

it('starts without a default, stores exact rates and guards default and stale edits', function () {
    taxActor();
    $this->getJson('/api/business/settings')->assertJsonPath('data.can_manage_taxes', true);
    $this->getJson($this->url)->assertOk()->assertJsonPath('data.groups', [])->assertJsonPath('data.default_group_id', null);
    $path = $this->url.'/groups';
    $id = $this->postJson($path, $this->group)->assertOk()->assertJsonPath('data.groups.0.components.0.rate_bps', 525)
        ->assertJsonPath('data.groups.0.registration_number', 'AB-123')->json('data.groups.0.id');
    $this->putJson("$path/$id", $this->group)->assertStatus(409);
    $this->postJson($path, ['revision' => 1, 'name' => 'standard'] + $this->group)->assertStatus(422);
    $this->putJson($this->url, ['revision' => 1, 'default_group_id' => $id])->assertOk();
    $this->deleteJson("$path/$id", ['revision' => 2])->assertStatus(422);
    $this->putJson("$path/$id", ['revision' => 2, 'active' => false] + $this->group)->assertStatus(422);
    $this->putJson($this->url, ['revision' => 2, 'default_group_id' => null])->assertOk();
    $this->putJson("$path/$id", ['revision' => 3, 'active' => false, 'pricing' => 'exclusive',
        'components' => [['name' => 'Zero', 'rate_bps' => 0]]] + $this->group)->assertOk()->assertJsonPath('data.groups.0.active', false);
    $this->putJson($this->url, ['revision' => 4, 'default_group_id' => $id])->assertStatus(422);
    $this->deleteJson("$path/$id", ['revision' => 4])->assertOk()->assertJsonPath('data.groups', []);
});

it('checks permissions and entire business scope on the server', function () {
    $grant = ['grant' => [Capabilities::MANAGE_TAXES]];
    foreach (['facility_admin', 'provider_supervisor', 'staff'] as $role) {
        taxActor($role);
        $this->getJson($this->url)->assertForbidden();
        taxActor($role, $grant);
        $this->postJson($this->url.'/groups', $this->group)->assertOk();
    }
    foreach ([['staff', $grant, 'selected'], ['provider_viewer', $grant, 'all'],
        ['provider_admin', ['revoke' => [Capabilities::MANAGE_TAXES]], 'all']] as $args) {
        taxActor(...$args);
        $this->getJson($this->url)->assertForbidden();
        $this->postJson($this->url.'/groups', $this->group)->assertForbidden();
    }
});

it('isolates groups and rejects malformed rates and duplicate components', function () {
    taxActor();
    $path = $this->url.'/groups';
    $id = $this->postJson($path, $this->group)->assertOk()->json('data.groups.0.id');
    taxActor();
    $this->getJson($this->url)->assertJsonPath('data.groups', []);
    $this->putJson("$path/$id", $this->group)->assertNotFound();
    $this->deleteJson("$path/$id", ['revision' => 0])->assertNotFound();
    $this->putJson($this->url, ['revision' => 0, 'default_group_id' => $id])->assertStatus(422);
    foreach ([-1, 1.5, 10001, 9999] as $value) {
        $this->group['components'][0]['rate_bps'] = $value;
        $this->postJson($path, $this->group)->assertStatus(422);
    }
    $this->group['components'][0] = ['name' => 'LOCAL', 'rate_bps' => 0];
    $this->postJson($path, $this->group)->assertStatus(422);
});
