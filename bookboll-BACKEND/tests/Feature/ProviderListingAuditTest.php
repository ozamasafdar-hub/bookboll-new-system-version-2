<?php

use App\Models\{AuditLog, Listing, User, Venue};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    Role::findOrCreate('provider_admin', 'web');
    $this->owner = User::factory()->create(['status' => User::ACTIVE]);
    $this->owner->assignRole('provider_admin');
    $business = dashboardBusinessFor($this->owner);
    $this->venue = Venue::create([
        'name' => 'Test venue', 'status' => Venue::ACTIVE, 'owner_user_id' => $this->owner->id,
        'business_id' => $business->id, 'approval_status' => 'approved', 'phone' => '+97455551234',
        'currency_override' => 'QAR', 'maps_url' => 'https://maps.google.com/?q=0,0',
        'min_advance_booking' => 0, 'max_bookings_per_slot' => 1,
    ]);
    Sanctum::actingAs($this->owner->fresh());
    $this->withHeader('from', 'admin-web');
    $this->booking = ['name' => 'Court', 'location_id' => $this->venue->id, 'base_price' => 80, 'slot_duration' => 60];
    $this->membership = ['name' => 'Club', 'location_id' => $this->venue->id, 'monthly_price' => 100];
    $this->logs = fn () => AuditLog::where('actor_id', $this->owner->id)->orderBy('id');
});

it('records both actual submission IDs once and denies provider access to platform audits', function () {
    $this->getJson('/api/admin/audit-logs')->assertForbidden();
    $this->postJson('/api/admin/audit-logs', ['action' => 'submitted', 'resource' => 'listing'])->assertForbidden();
    $this->postJson('/api/admin/listings/dashboard', [])->assertUnprocessable();

    $court = $this->postJson('/api/admin/listings/dashboard', $this->booking + [
        'submitted_by_name' => 'Customer sample', 'approval_status' => 'approved',
    ])->assertOk()->assertJsonPath('data.listing.approval_status', 'pending')
        ->assertJsonPath('data.listing.submitted_by_name', $this->owner->name)->json('data.listing.id');
    $program = $this->postJson('/api/admin/subscriptions/programs', $this->membership + [
        'approval_status' => 'approved',
    ])->assertOk()->assertJsonPath('data.program.approval_status', 'pending')->json('data.program.id');

    expect(($this->logs)()->get(['action','resource','resource_id'])->toArray())->toBe([
        ['action' => 'submitted', 'resource' => 'listing', 'resource_id' => (string) $court],
        ['action' => 'submitted', 'resource' => 'program', 'resource_id' => (string) $program],
    ]);
    $this->patchJson('/api/admin/listings/dashboard/'.$court, ['approval_status' => 'approved'])->assertForbidden();
    $this->putJson('/api/admin/listings/dashboard/'.$court, ['approval_status' => 'approved'])
        ->assertOk()->assertJsonPath('data.listing.approval_status', 'pending');
});

it('stages changes to live booking content without turning price edits into submissions', function () {
    $url = '/api/admin/listings/dashboard';
    $id = $this->postJson($url, $this->booking)->assertOk()->json('data.listing.id');
    Listing::findOrFail($id)->update(['approval_status' => 'approved']);
    $this->putJson("$url/$id", ['base_price' => 120])
        ->assertOk()->assertJsonPath('data.listing.pending_content', null);
    $this->putJson("$url/$id", ['name' => 'New title'])
        ->assertOk()->assertJsonPath('data.listing.name', 'Court')
        ->assertJsonPath('data.listing.pending_content.name', 'New title');
    $this->putJson("$url/$id", ['name' => 'Court', 'pending_content' => ['name' => 'New title']])->assertOk();
    expect(($this->logs)()->where('action', 'submitted')->count())->toBe(2);
    $this->postJson("$url/$id/duplicate", ['venue_id' => $this->venue->id])->assertOk();
    expect(($this->logs)()->count())->toBe(5);
});

it('does not record a marketplace submission for a draft or provider-only membership', function () {
    $url = '/api/admin/subscriptions/programs';
    $this->postJson($url, $this->membership + ['is_draft' => true])->assertOk();
    $this->postJson($url, $this->membership + ['show_on_marketplace' => false])->assertOk();
    expect(($this->logs)()->where('action', 'submitted')->count())->toBe(0);
});
