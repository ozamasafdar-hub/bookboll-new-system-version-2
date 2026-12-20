<?php

/**
 * Customers are business-wise.
 *
 * There is no `customers.business_id`: a customer is a global `users` row with the
 * `customer` role, and which business they belong to is DERIVED — they booked at a
 * venue the business owns, or they subscribed to one of its programmes. The rule
 * lives in App\Support\AccessScope::applyCustomerScope().
 *
 * The capability middleware on /api/admin/* decides WHETHER a role may open
 * Customers; it never decided WHICH customers come back. Six read endpoints and
 * three writes used to ignore the scope entirely and serve the whole marketplace,
 * so these tests pin the ownership boundary on every one of them.
 */

use App\Models\Booking;
use App\Models\ClassProgram;
use App\Models\BusinessCustomer;
use App\Models\{ProviderMember, MembershipCollection};
use App\Models\LoyaltyTier;
use App\Models\User;
use App\Models\Venue;
use App\Support\AccessScope;
use Database\Seeders\LoyaltyTierTableSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    // User::$appends carries next_tier, which walks the tier ladder and null-derefs
    // when no tiers exist — so serialising any customer on an unseeded database
    // 500s. Nothing to do with scoping; the real database always has these rows.
    $this->seed(LoyaltyTierTableSeeder::class);

    // users.loyalty_tier_id is NOT NULL DEFAULT 1, and getLoyaltyTierAttribute()
    // returns null for an id that has no row — which next_tier then calls a method
    // on. InnoDB does not roll AUTO_INCREMENT back between RefreshDatabase tests, so
    // the seeded tiers are only 1..4 for the first test in the run; point every user
    // at the tier that actually exists instead of relying on that default.
    $bronze = (int) LoyaltyTier::where('slug', 'bronze')->value('id');

    $mk = function (string $email, string $role) use ($bronze): User {
        Role::findOrCreate($role, 'web');
        $u = User::factory()->create([
            'email'           => $email,
            'status'          => User::ACTIVE,
            'loyalty_tier_id' => $bronze,
        ]);
        $u->assignRole($role);
        if ($role === 'provider_admin') dashboardBusinessFor($u);

        return $u->fresh();
    };

    // Two unrelated businesses, plus one provider that owns nothing at all.
    $this->provA = $mk('prov-a@test.local', 'provider_admin');
    $this->provB = $mk('prov-b@test.local', 'provider_admin');
    $this->provC = $mk('prov-c@test.local', 'provider_admin');
    $this->super = $mk('super@test.local', 'super_admin');

    $venA = Venue::create(['name' => 'Venue A', 'owner_user_id' => $this->provA->id]);
    $venB = Venue::create(['name' => 'Venue B', 'owner_user_id' => $this->provB->id]);

    $this->booker   = $mk('booked-at-a@test.local', 'customer');
    $this->rival    = $mk('booked-at-b@test.local', 'customer');
    $this->member   = $mk('subscribed-to-a@test.local', 'customer');
    $this->stranger = $mk('no-relationship@test.local', 'customer');

    foreach ([[$this->booker, $venA], [$this->rival, $venB]] as [$cust, $ven]) {
        Booking::create([
            'user_id'  => $cust->id, 'venue_id' => $ven->id,
            'subtotal' => 10, 'total_price' => 10,
        ]);
    }

    $program = ClassProgram::create([
        'uuid'     => (string) Str::uuid(), 'name' => 'Program A',
        'venue_id' => $venA->id, 'mapped_owner_user_id' => $this->provA->id,
    ]);
    $member = ProviderMember::create(['program_id'=>$program->id,'created_by'=>$this->member->id,
        'name'=>'Active member','starts_on'=>today(),'currency'=>'QAR']);
    MembershipCollection::create(['reference'=>(string) Str::uuid(),'program_id'=>$program->id,'member_id'=>$member->id,
        'customer_id'=>$this->member->id,'business_id'=>$this->provA->ownedBusiness->id,'channel'=>'marketplace',
        'title'=>'Program A','interval'=>'month','currency'=>'QAR','amount_minor'=>1000,'status'=>'paid']);
});

/**
 * Customer emails one admin sees from a list endpoint. The test instance is passed
 * in rather than reached for with test(), matching the other feature tests here.
 */
function customersSeenBy($test, User $actor, string $url): array
{
    return collect(
        $test->actingAs($actor)->getJson($url)->json('data.customers.data') ?? []
    )->pluck('email')->sort()->values()->all();
}

/* ─────────────── the list is scoped to the caller's business ─────────────── */

/*
 * 'no-relationship@test.local' is nobody's customer — a marketplace signup who has
 * booked nowhere and joined nothing. A business sees only the people it has a
 * relationship with: booked with it, joined its programme, or added by its team.
 * The shared pool that briefly showed every such signup to every business
 * (2026-11-03, "no claim") was withdrawn on 2026-11-13: on live it put 12,000+
 * strangers in front of a business with 450 customers of its own.
 */

it('shows a provider its own bookers and programme members only', function () {
    expect(customersSeenBy($this, $this->provA, '/api/admin/customers?records_per_page=50'))
        ->toBe(['booked-at-a@test.local', 'subscribed-to-a@test.local']);
});

it('does not show one provider another provider\'s customers', function () {
    expect(customersSeenBy($this, $this->provB, '/api/admin/customers?records_per_page=50'))
        ->toBe(['booked-at-b@test.local']);
});

it('shows nothing to a provider that owns no venue and no programme', function () {
    expect(customersSeenBy($this, $this->provC, '/api/admin/customers?records_per_page=50'))
        ->toBe([]);
});

it('never shows a marketplace signup who has done nothing with any business', function () {
    foreach ([$this->provA, $this->provB, $this->provC] as $prov) {
        expect(customersSeenBy($this, $prov, '/api/admin/customers?records_per_page=50'))
            ->not->toContain('no-relationship@test.local');
    }
});

it('shows a hand-added signup to the business that added them and to nobody else', function () {
    $stranger = User::where('email', 'no-relationship@test.local')->firstOrFail();
    BusinessCustomer::link($this->provA->id, $stranger->id);

    expect(customersSeenBy($this, $this->provA, '/api/admin/customers?records_per_page=50'))
        ->toContain('no-relationship@test.local')
        ->and(customersSeenBy($this, $this->provB, '/api/admin/customers?records_per_page=50'))
        ->toBe(['booked-at-b@test.local']);
});

it('shows a signup only to the business they booked with', function () {
    $stranger = User::where('email', 'no-relationship@test.local')->firstOrFail();
    $venB     = Venue::where('name', 'Venue B')->firstOrFail();
    Booking::create(['user_id' => $stranger->id, 'venue_id' => $venB->id, 'subtotal' => 10, 'total_price' => 10]);

    expect(customersSeenBy($this, $this->provA, '/api/admin/customers?records_per_page=50'))
        ->toBe(['booked-at-a@test.local', 'subscribed-to-a@test.local'])
        ->and(customersSeenBy($this, $this->provB, '/api/admin/customers?records_per_page=50'))
        ->toContain('no-relationship@test.local');
});

it('keeps a hand-added client that later books elsewhere visible to the business that added them', function () {
    // A's manual link survives the customer leaving the shared pool: the pivot
    // branch, not the unbooked branch, carries them for A from then on.
    $stranger = User::where('email', 'no-relationship@test.local')->firstOrFail();
    BusinessCustomer::link($this->provA->id, $stranger->id);
    $venB = Venue::where('name', 'Venue B')->firstOrFail();
    Booking::create(['user_id' => $stranger->id, 'venue_id' => $venB->id, 'subtotal' => 10, 'total_price' => 10]);

    expect(customersSeenBy($this, $this->provA, '/api/admin/customers?records_per_page=50'))
        ->toContain('no-relationship@test.local')
        ->and(customersSeenBy($this, $this->provC, '/api/admin/customers?records_per_page=50'))
        ->toBe([]);
});

it('still shows a super admin the whole marketplace', function () {
    expect(customersSeenBy($this, $this->super, '/api/admin/customers?records_per_page=50'))
        ->toBe([
            'booked-at-a@test.local', 'booked-at-b@test.local',
            'no-relationship@test.local', 'subscribed-to-a@test.local',
        ]);
});

it('scopes the lightweight picker list the same way', function () {
    expect(customersSeenBy($this, $this->provA, '/api/admin/customers/list?records_per_page=50'))
        ->toBe(['booked-at-a@test.local', 'subscribed-to-a@test.local']);
});

it('accepts per_page as well as records_per_page on the picker list', function () {
    // The admin mobile app sends per_page; the dashboard sends records_per_page.
    // Both must size the page, and the cap keeps one request from pulling the base.
    $super = $this->super;

    $byRecords = $this->actingAs($super)->getJson('/api/admin/customers/list?records_per_page=1')->json('data.customers');
    expect($byRecords['per_page'])->toBe(1)->and($byRecords['data'])->toHaveCount(1);

    $byPerPage = $this->actingAs($super)->getJson('/api/admin/customers/list?per_page=2')->json('data.customers');
    expect($byPerPage['per_page'])->toBe(2)->and($byPerPage['data'])->toHaveCount(2);

    $capped = $this->actingAs($super)->getJson('/api/admin/customers/list?per_page=9999')->json('data.customers');
    expect($capped['per_page'])->toBe(250);

    $default = $this->actingAs($super)->getJson('/api/admin/customers/list')->json('data.customers');
    expect($default['per_page'])->toBe(15);
});

it('scopes the dashboard roster the same way', function () {
    expect(customersSeenBy($this, $this->provA, '/api/admin/customers/dashboard?records_per_page=50'))
        ->toBe(['booked-at-a@test.local', 'subscribed-to-a@test.local']);
});

it('keeps a search inside the caller\'s own customers', function () {
    // The rival matches the term too, but belongs to the other business.
    expect(customersSeenBy($this, $this->provA, '/api/admin/customers?records_per_page=50&search=booked-at'))
        ->toBe(['booked-at-a@test.local']);
});

/* ─────────────── reading one customer across the boundary ─────────────── */

it('serves a customer of the caller\'s own business', function () {
    $this->actingAs($this->provA)
        ->getJson("/api/admin/customers/{$this->booker->id}/profile")
        ->assertOk();
});

it('404s the profile of another business\'s customer', function () {
    $this->actingAs($this->provA)
        ->getJson("/api/admin/customers/{$this->rival->id}/profile")
        ->assertNotFound();
});

it('404s the bookings of another business\'s customer', function () {
    $this->actingAs($this->provA)
        ->getJson("/api/admin/customers/{$this->rival->id}/bookings")
        ->assertNotFound();
});

it('404s the CRM record of another business\'s customer', function () {
    $this->actingAs($this->provA)
        ->getJson("/api/admin/customers/{$this->rival->id}/crm")
        ->assertNotFound();
});

/* ─────────────── writing across the boundary is refused ─────────────── */

it('will not let a provider block another business\'s customer', function () {
    $this->actingAs($this->provA)
        ->putJson("/api/admin/customers/{$this->rival->id}/status", ['status' => 'blocked'])
        ->assertNotFound();

    expect($this->rival->fresh()->status)->toBe(User::ACTIVE);
});

it('will not let a provider block a super admin', function () {
    // The sharpest case: this endpoint took any user id, not just customers.
    $this->actingAs($this->provA)
        ->putJson("/api/admin/customers/{$this->super->id}/status", ['status' => 'blocked'])
        ->assertNotFound();

    expect($this->super->fresh()->status)->toBe(User::ACTIVE);
});

it('will not let a provider tag another business\'s customer', function () {
    $this->actingAs($this->provA)
        ->putJson("/api/admin/customers/{$this->rival->id}/tags", ['tags' => ['vip']])
        ->assertNotFound();

    expect($this->rival->fresh()->tags)->toHaveCount(0);
});

it('will not let a provider delete another business\'s customer', function () {
    $this->actingAs($this->provA)
        ->deleteJson("/api/admin/customers/{$this->rival->id}")
        ->assertNotFound();

    expect($this->rival->fresh()->hasRole('customer'))->toBeTrue();
});

it('still lets a provider delete its own customer', function () {
    $this->actingAs($this->provA)
        ->deleteJson("/api/admin/customers/{$this->member->id}")
        ->assertOk();

    expect($this->member->fresh()->hasRole('customer'))->toBeFalse();
});

it('still lets a provider block its own customer', function () {
    $this->actingAs($this->provA)
        ->putJson("/api/admin/customers/{$this->booker->id}/status", ['status' => 'blocked'])
        ->assertOk();

    expect($this->booker->fresh()->status)->toBe(User::BLOCKED);
});

/* ─────────── the id-list form of the rule agrees with the query form ─────────── */

it('derives the same customers as the list, per business', function () {
    // The marketing composer and the customer picker narrow by customerIdsInScope().
    // If that disagreed with the list, a provider could email someone the list hides.
    expect(AccessScope::customerIdsInScope($this->provA))
        ->toEqualCanonicalizing([$this->booker->id, $this->member->id]);

    expect(AccessScope::customerIdsInScope($this->provB))
        ->toEqualCanonicalizing([$this->rival->id]);
});

it('leaves customerIdsInScope unrestricted (null) for a super admin', function () {
    expect(AccessScope::customerIdsInScope($this->super))->toBeNull();
});

it('puts nobody in scope for a provider that owns nothing', function () {
    // scopedProgramIds() used to build an empty where() in this case, matching EVERY
    // programme and pulling every subscriber's email into scope. Now it reaches
    // nobody — not other businesses' customers, and not unattached signups.
    expect(AccessScope::customerIdsInScope($this->provC))->toBe([]);
});

/* ─────────── a client the business adds by hand belongs to that business ─────────── */

it('keeps a hand-added client visible to the business that added them', function () {
    // The case the derived rule cannot see: no booking, no subscription.
    $created = $this->actingAs($this->provA)->postJson('/api/admin/customers', [
        'full_name' => 'Walk In Client',
        'email'     => 'walkin@test.local',
        'phone'     => '12345678',
        'status'    => 'active',
    ])->assertCreated();

    expect(customersSeenBy($this, $this->provA, '/api/admin/customers?records_per_page=50'))
        ->toContain('walkin@test.local');

    // ...and is still editable, which used to 404 straight after creation.
    $this->actingAs($this->provA)
        ->putJson("/api/admin/customers/{$created->json('data.customer.id')}", ['phone' => '99999999'])
        ->assertOk();
});

it('records both the pivot row and created_by when a business adds a client', function () {
    $this->actingAs($this->provA)->postJson('/api/admin/customers', [
        'full_name' => 'Walk In Client',
        'email'     => 'walkin@test.local',
        'status'    => 'active',
    ])->assertCreated();

    $client = User::where('email', 'walkin@test.local')->firstOrFail();

    expect($client->created_by)->toBe($this->provA->id);
    expect(BusinessCustomer::where('user_id', $client->id)
        ->where('owner_user_id', $this->provA->id)
        ->where('source', BusinessCustomer::SOURCE_ADDED)
        ->exists())->toBeTrue();
});

it('never shares a hand-added client with other businesses, before or after they book', function () {
    // A client A typed in is A's: B neither lists them nor can open their profile,
    // and A's first booking with them changes nothing about that.
    $this->actingAs($this->provA)->postJson('/api/admin/customers', [
        'full_name' => 'Walk In Client',
        'email'     => 'walkin@test.local',
        'status'    => 'active',
    ])->assertCreated();

    $client = User::where('email', 'walkin@test.local')->firstOrFail();
    expect(customersSeenBy($this, $this->provB, '/api/admin/customers?records_per_page=50'))
        ->not->toContain('walkin@test.local');

    $venA = Venue::where('name', 'Venue A')->firstOrFail();
    Booking::create(['user_id' => $client->id, 'venue_id' => $venA->id, 'subtotal' => 10, 'total_price' => 10]);

    expect(customersSeenBy($this, $this->provB, '/api/admin/customers?records_per_page=50'))
        ->not->toContain('walkin@test.local')
        ->and(customersSeenBy($this, $this->provA, '/api/admin/customers?records_per_page=50'))
        ->toContain('walkin@test.local');

    $this->actingAs($this->provB)
        ->getJson("/api/admin/customers/{$client->id}/profile")
        ->assertNotFound();
});

it('lets a provider with no venues still see the clients it added', function () {
    // provC owns no venue and no programme, so before the pivot it could never see
    // anyone -- including someone it had just created itself.
    $this->actingAs($this->provC)->postJson('/api/admin/customers', [
        'full_name' => 'Pre Launch Client',
        'email'     => 'prelaunch@test.local',
        'status'    => 'active',
    ])->assertCreated();

    expect(customersSeenBy($this, $this->provC, '/api/admin/customers?records_per_page=50'))
        ->toBe(['prelaunch@test.local']);
});

it('links a client added through the register endpoint too', function () {
    $this->actingAs($this->provA)->postJson('/api/admin/customers/register', [
        'name'  => 'Registered Client',
        'email' => 'registered@test.local',
    ])->assertSuccessful();

    $client = User::where('email', 'registered@test.local')->firstOrFail();

    expect(BusinessCustomer::where('user_id', $client->id)
        ->where('owner_user_id', $this->provA->id)->exists())->toBeTrue();

    expect(customersSeenBy($this, $this->provA, '/api/admin/customers?records_per_page=50'))
        ->toContain('registered@test.local');
});

it('attributes a client added by staff to the owner, not the staff member', function () {
    Role::findOrCreate('staff', 'web');
    $bronze = (int) LoyaltyTier::where('slug', 'bronze')->value('id');
    $staff  = User::factory()->create([
        'email'           => 'staff-a@test.local',
        'status'          => User::ACTIVE,
        'loyalty_tier_id' => $bronze,
        'owner_user_id'   => $this->provA->id,
    ]);
    $staff->assignRole('staff');
    \App\Models\BusinessMembership::create(['business_id'=>$this->provA->ownedBusiness->id,'user_id'=>$staff->id,
        'role'=>'staff','scope'=>'all','status'=>'active']);

    $this->actingAs($staff->fresh())->postJson('/api/admin/customers', [
        'full_name' => 'Staff Added Client',
        'email'     => 'staff-added@test.local',
        'status'    => 'active',
    ])->assertCreated();

    $client = User::where('email', 'staff-added@test.local')->firstOrFail();

    // The business owns the client, even though a staff member typed it in.
    expect(BusinessCustomer::where('user_id', $client->id)
        ->where('owner_user_id', $this->provA->id)->exists())->toBeTrue();

    expect(customersSeenBy($this, $this->provA, '/api/admin/customers?records_per_page=50'))
        ->toContain('staff-added@test.local');
});

it('does not link anything when a super admin adds a customer', function () {
    // A platform role has no business of its own, so there is nothing to attribute.
    // Such a customer belongs to nobody: no business lists them until they book
    // with it, join its programme, or its team adds them.
    $this->actingAs($this->super)->postJson('/api/admin/customers', [
        'full_name' => 'Platform Added',
        'email'     => 'platform-added@test.local',
        'status'    => 'active',
    ])->assertCreated();

    $client = User::where('email', 'platform-added@test.local')->firstOrFail();

    expect(BusinessCustomer::where('user_id', $client->id)->exists())->toBeFalse();
    expect(customersSeenBy($this, $this->provA, '/api/admin/customers?records_per_page=50'))
        ->not->toContain('platform-added@test.local')
        ->and(customersSeenBy($this, $this->provB, '/api/admin/customers?records_per_page=50'))
        ->not->toContain('platform-added@test.local')
        ->and(customersSeenBy($this, $this->super, '/api/admin/customers?records_per_page=50'))
        ->toContain('platform-added@test.local');
});

it('keeps platform loyalty points out of provider customer screens', function () {
    $this->actingAs($this->provA)->getJson("/api/admin/customers/{$this->booker->id}/profile")->assertOk()->assertJsonPath('data.loyalty', null);
    $this->getJson("/api/admin/customers/{$this->booker->id}/crm")->assertOk()->assertJsonMissingPath('data.customer.loyalty_points')->assertJsonMissingPath('data.customer.loyalty_tier')->assertJsonPath('data.customer_loyalty', []);
    $this->actingAs($this->super)->getJson("/api/admin/customers/{$this->booker->id}/crm")->assertOk()->assertJsonStructure(['data'=>['customer'=>['loyalty_points']]]);
});

/* ─────────── the desk of a Bookboll-operated venue sees what it typed in ─────────── */
/*
 * Live, 2026-12: a `staff` login pinned to a Bookboll-operated venue (no owner,
 * no business, no membership) added three clients and could not see them —
 * nor could anyone. BusinessCustomer::link() had no owner to attribute to, and
 * the pivot/created_by block in applyCustomerScope is gated on $ownerIds, which
 * is empty for such an account. The venue-team branch is what fixes it.
 */
function deskStaff($test, string $email, Venue $venue): User
{
    $deskRole = Role::findOrCreate('platform_staff', 'web');
    foreach (\App\Support\Capabilities::roleMap()['platform_staff'] as $permission) {
        $deskRole->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate($permission, 'web'));
    }
    $u = User::factory()->create([
        'email'           => $email,
        'status'          => User::ACTIVE,
        'loyalty_tier_id' => (int) LoyaltyTier::where('slug', 'bronze')->value('id'),
        'owner_user_id'   => null,            // no business behind this account
    ]);
    $u->assignRole($deskRole);
    $u->forceFill(['platform_scope_all'=>false, 'assigned_location_ids'=>[$venue->id]])->save();
    DB::table('user_venue')->insert(['user_id' => $u->id, 'venue_id' => $venue->id]);

    return $u->fresh();
}

function deskVenue(string $name): Venue
{
    return Venue::create(['name' => $name, 'owner_user_id' => null, 'operator_type' => 'bookboll']);
}

it('lets desk staff on a Bookboll-operated venue see the clients they typed in', function () {
    $desk  = deskVenue('Bookboll Desk Venue');
    $jana  = deskStaff($this, 'jana@test.local', $desk);

    $this->actingAs($jana)->postJson('/api/admin/customers', [
        'full_name' => 'Walk-in Client', 'email' => 'walk-in@test.local', 'status' => 'active',
    ])->assertCreated();

    // No owner to attribute to, so the pivot is (correctly) untouched…
    expect(BusinessCustomer::where('user_id', User::where('email', 'walk-in@test.local')->value('id'))->exists())->toBeFalse();
    // …and the client is still visible to the person who typed them in.
    expect(customersSeenBy($this, $jana, '/api/admin/customers?records_per_page=50'))
        ->toContain('walk-in@test.local');
});

it('does not expose customers created by other platform staff through a shared venue pin', function () {
    $desk = deskVenue('Bookboll Desk Venue');
    $creator = deskStaff($this, 'creator@test.local', $desk);
    $other = deskStaff($this, 'colleague@test.local', $desk);
    $this->actingAs($creator)->postJson('/api/admin/customers', [
        'full_name'=>'Private client', 'email'=>'private@test.local', 'status'=>'active',
    ])->assertCreated();
    $client = User::where('email', 'private@test.local')->firstOrFail();
    expect(customersSeenBy($this, $other, '/api/admin/customers?records_per_page=50'))
        ->not->toContain('private@test.local');
    $this->actingAs($other)->getJson("/api/admin/customers/{$client->id}/profile")->assertNotFound();
});

it('shares a provider desk client with colleagues pinned to the same venue', function () {
    // Only provider-side creators are included by AccessScope::venueTeamIds.
    $desk = Venue::where('owner_user_id', $this->provA->id)->firstOrFail();
    $jana = User::factory()->create(['status'=>User::ACTIVE, 'owner_user_id'=>$this->provA->id,
        'loyalty_tier_id'=>$this->provA->loyalty_tier_id]);
    $jana->assignRole(Role::findOrCreate('staff', 'web'));
    \App\Models\BusinessMembership::create(['business_id'=>$this->provA->ownedBusiness->id,'user_id'=>$jana->id,
        'role'=>'staff','scope'=>'selected','location_ids'=>[$desk->id],'status'=>'active']);
    DB::table('user_venue')->insert(['user_id'=>$jana->id, 'venue_id'=>$desk->id]);
    $colleague = deskStaff($this, 'colleague@test.local', $desk);

    $this->actingAs($jana)->postJson('/api/admin/customers', [
        'full_name' => 'Walk-in Client', 'email' => 'walk-in@test.local', 'status' => 'active',
    ])->assertCreated();
    $client = User::where('email', 'walk-in@test.local')->firstOrFail();

    expect(customersSeenBy($this, $colleague, '/api/admin/customers?records_per_page=50'))
        ->toContain('walk-in@test.local');
    // The single-record endpoints agree with the list.
    $this->actingAs($colleague)->getJson("/api/admin/customers/{$client->id}/profile")->assertOk();
});

it('keeps a desk-added client from staff pinned to a different venue', function () {
    $deskA   = deskVenue('Bookboll Desk A');
    $deskB   = deskVenue('Bookboll Desk B');
    $jana    = deskStaff($this, 'jana@test.local', $deskA);
    $other   = deskStaff($this, 'other-desk@test.local', $deskB);

    $this->actingAs($jana)->postJson('/api/admin/customers', [
        'full_name' => 'Walk-in Client', 'email' => 'walk-in@test.local', 'status' => 'active',
    ])->assertCreated();
    $client = User::where('email', 'walk-in@test.local')->firstOrFail();

    expect(customersSeenBy($this, $other, '/api/admin/customers?records_per_page=50'))
        ->not->toContain('walk-in@test.local');
    $this->actingAs($other)->getJson("/api/admin/customers/{$client->id}/profile")->assertNotFound();
});

it('never treats a platform admin pinned to the venue as the desk', function () {
    // HQ accounts are pinned to venues too. If they counted as the desk, every
    // customer a super admin ever created would appear in that venue's list.
    $desk = deskVenue('Bookboll Desk Venue');
    $jana = deskStaff($this, 'jana@test.local', $desk);
    DB::table('user_venue')->insert(['user_id' => $this->super->id, 'venue_id' => $desk->id]);

    $this->actingAs($this->super)->postJson('/api/admin/customers', [
        'full_name' => 'HQ Created', 'email' => 'hq-created@test.local', 'status' => 'active',
    ])->assertCreated();

    expect(customersSeenBy($this, $jana, '/api/admin/customers?records_per_page=50'))
        ->not->toContain('hq-created@test.local');
});

it('does not widen a real business through the venue-team branch', function () {
    // Provider A's own scope is unchanged by the new branch: still bookers,
    // members and its own typed-in clients — nothing from an unrelated desk.
    $desk = deskVenue('Bookboll Desk Venue');
    $jana = deskStaff($this, 'jana@test.local', $desk);
    $this->actingAs($jana)->postJson('/api/admin/customers', [
        'full_name' => 'Walk-in Client', 'email' => 'walk-in@test.local', 'status' => 'active',
    ])->assertCreated();

    expect(customersSeenBy($this, $this->provA, '/api/admin/customers?records_per_page=50'))
        ->toBe(['booked-at-a@test.local', 'subscribed-to-a@test.local']);
});

/* ─────────── the new-booking drawer draws the same boundary ─────────── */
/*
 * The drawer's customer picker was the one list left unscoped: every admin
 * user downloaded the entire marketplace (16,892 rows on live) and could book
 * in any other business's customer's name. Both its lookup and the booking
 * save now use applyCustomerScope — the Customers page's rule.
 */
function bookingLookupCustomers($test, User $actor): array
{
    return collect($test->actingAs($actor)
        ->getJson('/api/admin/bookings/dashboard?lookups_only=1&with_customers=1')
        ->assertOk()->json('data.customers') ?? [])->pluck('email')->sort()->values()->all();
}

function resolveDashboardCustomerAs(User $actor, int $id): ?User
{
    test()->actingAs($actor);
    $svc = app(\App\Services\BookingService::class);
    $m = (new ReflectionClass($svc))->getMethod('resolveDashboardCustomer');
    $m->setAccessible(true);
    try { return $m->invoke($svc, $id); }
    catch (\Illuminate\Database\Eloquent\ModelNotFoundException) { return null; }
}

it('gives the booking drawer the same customers as the Customers page', function () {
    expect(bookingLookupCustomers($this, $this->provA))
        ->toBe(customersSeenBy($this, $this->provA, '/api/admin/customers?records_per_page=50'));
    expect(bookingLookupCustomers($this, $this->provB))->toBe(['booked-at-b@test.local']);
});

it('keeps another business\'s customers out of the booking drawer', function () {
    expect(bookingLookupCustomers($this, $this->provA))->not->toContain('booked-at-b@test.local');
    expect(bookingLookupCustomers($this, $this->provA))->not->toContain('no-relationship@test.local');
});

it('shows desk staff their typed-in clients in the booking drawer', function () {
    $desk = deskVenue('Bookboll Desk Venue');
    $jana = deskStaff($this, 'jana@test.local', $desk);
    $this->actingAs($jana)->postJson('/api/admin/customers', [
        'full_name' => 'Walk-in Client', 'email' => 'walk-in@test.local', 'status' => 'active',
    ])->assertCreated();

    expect(bookingLookupCustomers($this, $jana))->toContain('walk-in@test.local')
        ->not->toContain('no-relationship@test.local');
});

it('refuses to book in the name of a customer outside the caller\'s scope', function () {
    // provB's customer, by id: a provider used to be able to create a booking
    // under any marketplace customer this way.
    expect(resolveDashboardCustomerAs($this->provA, $this->rival->id))->toBeNull();
    expect(resolveDashboardCustomerAs($this->provA, $this->stranger->id))->toBeNull();
});

it('still resolves a customer inside the caller\'s scope, and anyone for a platform admin', function () {
    expect(resolveDashboardCustomerAs($this->provA, $this->booker->id)?->id)->toBe($this->booker->id);
    expect(resolveDashboardCustomerAs($this->super, $this->rival->id)?->id)->toBe($this->rival->id);
});

/* ─────────── the mobile list and the dashboard are one query ─────────── */
/*
 * GET /admin/customers (admin mobile app) and GET /admin/customers/dashboard
 * (admin web) are two doors to the same people. They used to carry separate
 * search and status code; the mobile one matched status with LIKE, so an
 * "inactive" filter also returned every "active" account. Both now read
 * CustomerService::filteredCustomerQuery(), so only the row shape may differ.
 */
function listEmails($test, User $actor, string $query = ''): array
{
    return customersSeenBy($test, $actor, '/api/admin/customers?records_per_page=50' . $query);
}
function dashboardEmails($test, User $actor, string $query = ''): array
{
    return customersSeenBy($test, $actor, '/api/admin/customers/dashboard?records_per_page=50' . $query);
}

it('answers the mobile list and the dashboard with the same people', function () {
    foreach ([$this->provA, $this->provB, $this->super] as $actor) {
        expect(listEmails($this, $actor))->toBe(dashboardEmails($this, $actor));
    }
    expect(listEmails($this, $this->provA))->toBe(['booked-at-a@test.local', 'subscribed-to-a@test.local']);
});

it('searches both doors the same way', function () {
    foreach (['booked', 'subscribed-to-a', 'test.local'] as $term) {
        expect(listEmails($this, $this->provA, "&search={$term}"))
            ->toBe(dashboardEmails($this, $this->provA, "&search={$term}"), "search={$term}");
    }
});

it('matches status exactly on both doors — inactive never includes active', function () {
    $this->booker->update(['status' => User::INACTIVE]);

    expect(listEmails($this, $this->provA, '&status=inactive'))->toBe(['booked-at-a@test.local'])
        ->and(dashboardEmails($this, $this->provA, '&status=inactive'))->toBe(['booked-at-a@test.local']);

    expect(listEmails($this, $this->provA, '&status=active'))->toBe(['subscribed-to-a@test.local'])
        ->and(dashboardEmails($this, $this->provA, '&status=active'))->toBe(['subscribed-to-a@test.local']);

    // A blank status is no filter at all, on either door.
    expect(listEmails($this, $this->provA, '&status='))->toBe(dashboardEmails($this, $this->provA, '&status='))
        ->toHaveCount(2);
});

it('answers the picker (customers/list) from the same query, defaulting to active accounts', function () {
    // customers/list feeds pickers (the mobile app's customer select, promo
    // targeting): inactive accounts are out unless a status is asked for.
    $this->booker->update(['status' => User::INACTIVE]);
    $picker = fn (string $q = '') => customersSeenBy($this, $this->provA, '/api/admin/customers/list?records_per_page=50' . $q);

    expect($picker())->toBe(listEmails($this, $this->provA, '&status=active'))->toBe(['subscribed-to-a@test.local']);
    expect($picker('&search=test.local'))->toBe(listEmails($this, $this->provA, '&search=test.local&status=active'));
    // An explicit status is honoured exactly, as on every other door.
    expect($picker('&status=inactive'))->toBe(listEmails($this, $this->provA, '&status=inactive'))->toBe(['booked-at-a@test.local']);
    expect($picker('&status=active'))->toBe(listEmails($this, $this->provA, '&status=active'));
});
