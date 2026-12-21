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

it('keeps the approved booking on both storefronts until the latest revision is approved', function () {
    $this->withoutMiddleware(\App\Http\Middleware\RequirePaymentRelease::class);
    Role::findOrCreate('super_admin', 'web');
    $admin = User::factory()->create(['status' => User::ACTIVE]);
    $admin->assignRole('super_admin');
    $live = ['name' => 'Court', 'description' => 'Original copy', 'photo_url' => 'https://example.test/live.jpg', 'photos' => ['https://example.test/live.jpg']];
    $proposal = ['name' => 'New court', 'description' => 'New copy', 'photo_url' => 'https://example.test/edit.jpg', 'photos' => ['https://example.test/edit.jpg']];
    $listing = Listing::create($live + [
        'venue_id' => $this->venue->id, 'status' => 'active', 'approval_status' => 'approved',
        'base_price' => 120, 'slot_duration' => 60, 'capacity' => 1, 'payment_options' => [],
    ])->fresh();
    $url = '/api/admin/listings/dashboard/'.$listing->id;
    $public = function (array $version) use ($listing) {
        foreach (['', '?brand_slug=qa-owner-'.$this->owner->id] as $scope) {
            $response = $this->getJson('/api/marketplace/listings/'.$listing->id.$scope, ['from' => 'frontend-web'])
                ->assertOk()->assertJsonMissingPath('data.detail.listing.pending_content');
            foreach ($version as $field => $value) {
                $response->assertJsonPath("data.detail.listing.$field", $value);
            }
        }
    };
    $public($live);
    $this->putJson($url, $live + ['pending_content' => $proposal, 'approval_status' => 'approved'])
        ->assertOk()->assertJsonPath('data.listing.name', $live['name'])
        ->assertJsonPath('data.listing.pending_content.name', $proposal['name']);
    $first = $listing->fresh();
    expect($first->toArray())->not->toHaveKey('pending_content');
    expect($admin->notifications()->get()->where('data.link', '/approvals?type=listing&review='.$listing->id))->toHaveCount(1);
    $public($live);

    // A second partial content edit and an unrelated price save must retain the
    // proposed title and photos, even if a client sends a blank proposal field.
    $proposal['description'] = 'Revised copy';
    $this->putJson($url, ['description' => $proposal['description']])->assertOk();
    $this->putJson($url, ['base_price' => 130, 'pending_content' => null])->assertOk()
        ->assertJsonPath('data.listing.base_price', 130)
        ->assertJsonPath('data.listing.pending_content.photos', $proposal['photos'])
        ->assertJsonPath('data.listing.pending_content.name', $proposal['name']);
    $public($live);

    Sanctum::actingAs($admin->fresh());
    $link = '/approvals?type=listing&review='.$listing->id;
    $feed = $this->getJson('/api/admin/notifications/feed')->assertOk()->json('data.items');
    expect(collect($feed)->where('to', $link))->toHaveCount(1);
    $approve = '/api/admin/approvals/listing/'.$listing->id.'/approve';
    $this->postJson($approve, ['review_version' => \App\Support\ApprovalReview::version($first)])->assertStatus(409);
    $public($live);
    $this->postJson($approve, ['review_version' => \App\Support\ApprovalReview::version($listing->fresh())])->assertOk();
    expect($listing->fresh()->pending_content)->toBeNull();
    $public($proposal);
});

it('does not let legacy direct writes replace approved booking content', function () {
    $url = '/api/admin/listings/dashboard';
    $id = $this->postJson($url, $this->booking)->assertOk()->json('data.listing.id');
    $listing = Listing::findOrFail($id);
    $listing->update(['approval_status' => 'approved']);
    $this->putJson("/api/admin/listings/$id", ['name' => 'Unreviewed'])->assertStatus(409);
    $this->deleteJson("/api/admin/listings/$id/images", ['url' => 'https://example.test/remove.jpg'])->assertStatus(409);
    $this->putJson("$url/$id", ['pending_content' => ['name' => ['Invalid']]])->assertUnprocessable();
    expect($listing->fresh()->name)->toBe('Court')->and($listing->fresh()->pending_content)->toBeNull();
});
