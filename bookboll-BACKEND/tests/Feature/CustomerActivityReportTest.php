<?php

use App\Models\{Booking, Business, BusinessMembership, ClassProgram, ClassSubscription, Listing, ProviderMember, User, Venue};
use App\Support\Capabilities;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\{Permission, Role};
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

beforeEach(function () {
    foreach (['super_admin', 'facility_admin'] as $role) {
        $caps = Capabilities::roleMap()[$role];
        foreach ($caps as $cap) Permission::findOrCreate($cap, 'web');
        Role::findOrCreate($role, 'web')->syncPermissions($caps);
    }
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->admin = User::factory()->create(['status' => User::ACTIVE])->assignRole('super_admin');
    $this->actingAs($this->admin);
    $this->venue = Venue::create(['name' => 'Activity venue', 'currency_override' => 'QAR', 'status' => 'active']);
    $this->program = ClassProgram::create(['name' => 'Swim club', 'venue_id' => $this->venue->id, 'status' => 'active']);
    $this->person = User::factory()->create();
});

function serviceMix($test, array $filters = []): array
{
    return $test->getJson('/api/admin/bookings/dashboard?'.http_build_query(
        $filters + ['analytics_only' => 1, 'with_directory_count' => 1]
    ))->assertOk()->json('data.activity');
}

function mixBooking(User $person, Venue $venue, array $overrides = []): void
{
    Booking::create($overrides + ['user_id' => $person->id, 'venue_id' => $venue->id, 'date' => '2026-11-10',
        'start_time' => '10:00', 'end_time' => '11:00', 'subtotal' => 100, 'total_price' => 100, 'currency' => 'QAR',
        'status' => 'confirmed', 'payment_status' => 'fully_paid', 'origin' => 'bookboll_web']);
}

function mixMembership(User $person, ClassProgram $program, array $overrides = []): void
{
    ClassSubscription::create($overrides + ['uuid' => Str::uuid(), 'program_id' => $program->id,
        'customer_id' => $person->uuid, 'started_at' => '2026-11-10', 'status' => 'active']);
}

function mixJoin(?User $person, Venue $venue, string $status = 'accepted', array $overrides = []): void
{
    $game = DB::table('hosted_games')->insertGetId($overrides + ['uuid' => Str::uuid(), 'location_id' => $venue->id,
        'game_date' => '2026-11-10', 'published_at' => now(), 'status' => 'published']);
    DB::table('game_join_requests')->insert(['game_id' => $game, 'uuid' => Str::uuid(),
        'joiner_customer_id' => $person?->uuid, 'status' => $status, 'created_at' => now()]);
}

it('counts people across product histories and excludes failed joins, blocks, anonymous seats and walk-ins', function () {
    $other = User::factory()->create();
    $excluded = User::factory()->create();
    mixBooking($this->person, $this->venue);
    mixBooking($this->person, $this->venue);
    mixBooking(User::factory()->create(['email'=>'walkin@bookboll.local']), $this->venue);
    mixBooking($excluded, $this->venue, ['status'=>'cancelled']);
    mixBooking($excluded, $this->venue, ['payment_status'=>'payment_skipped']);
    mixBooking($excluded, $this->venue, ['origin'=>'class_program']);
    mixBooking($excluded, $this->venue, ['refunded_at'=>now()]);
    mixMembership($this->person, $this->program);
    mixMembership($excluded, $this->program, ['cancelled_during_trial_at'=>now()]);
    foreach ([$this->person, $other, $this->admin] as $account) {
        $member = ProviderMember::create(['name'=>'Member', 'program_id'=>$this->program->id,
            'created_by'=>$account->id, 'starts_on'=>'2026-11-10', 'currency'=>'QAR']);
        foreach (['marketplace', 'provider_site'] as $channel) {
            DB::table('membership_collections')->insert(['reference'=>Str::uuid(), 'program_id'=>$this->program->id,
                'member_id'=>$member->id, 'customer_id'=>$account === $this->admin ? $excluded->id : $account->id,
                'title'=>'Subscription', 'channel'=>$channel, 'interval'=>'monthly', 'currency'=>'QAR',
                'amount_minor'=>1000, 'status'=>'paid']);
        }
    }
    mixJoin($this->person, $this->venue);
    mixJoin($this->person, $this->venue);
    mixJoin(User::factory()->create(), $this->venue);
    mixJoin(null, $this->venue);
    mixJoin($excluded, $this->venue, 'pending');
    mixJoin($excluded, $this->venue, 'waitlisted');
    mixJoin($excluded, $this->venue, 'accepted', ['published_at'=>null]);
    mixJoin($excluded, $this->venue, 'accepted', ['status'=>'cancelled']);

    $activity = serviceMix($this);
    expect($activity['customers'])->toBe(1)
        ->and($activity['customer_activity'])->toEqual(['venue_bookers'=>1, 'event_joiners'=>2, 'unlinked_event_places'=>1,
            'membership_customers'=>2, 'unique_customers'=>3, 'multi_service_customers'=>1])
        ->and(serviceMix($this, ['customer_id'=>$other->id])['customer_activity']['unique_customers'])->toBe(1)
        ->and(serviceMix($this, ['customer_id'=>$other->id])['customer_activity']['unlinked_event_places'])->toBeNull()
        ->and(serviceMix($this, ['with_directory_count'=>0]))->not->toHaveKey('customer_activity');
});

it('filters reservation dates and creation dates across services and keeps booking filters on bookings', function () {
    $this->travelTo(\Carbon\Carbon::parse('2026-10-01 10:00'));
    mixBooking($this->person, $this->venue);
    mixMembership($this->person, $this->program);
    mixJoin($this->person, $this->venue);
    $otherVenue = Venue::create(['name'=>'Other venue']);
    mixJoin(User::factory()->create(), $otherVenue);
    $day = ['date_from'=>'2026-11-10', 'date_to'=>'2026-11-10', 'venue_id'=>[$this->venue->id]];
    $mix = serviceMix($this, $day)['customer_activity'];
    expect($mix)->toEqual(['venue_bookers'=>1, 'event_joiners'=>1, 'unlinked_event_places'=>0, 'membership_customers'=>1,
        'unique_customers'=>1, 'multi_service_customers'=>1])
        ->and(serviceMix($this, $day + ['date_basis'=>'created'])['customer_activity']['unique_customers'])->toBe(0)
        ->and(serviceMix($this, $day + ['status'=>['cancelled']])['customer_activity'])->toEqual(['venue_bookers'=>0,
            'event_joiners'=>1, 'unlinked_event_places'=>0, 'membership_customers'=>1, 'unique_customers'=>1, 'multi_service_customers'=>1])
        ->and(serviceMix($this, ['venue_id'=>[$otherVenue->id]])['customer_activity']['membership_customers'])->toBe(0);
    $this->travelBack();
});

it('applies venue, listing and program pins to customers and excludes hidden services from overlap', function () {
    $business = Business::create(['name'=>'Scoped', 'username'=>'scoped', 'status'=>'active']);
    $this->venue->forceFill(['business_id'=>$business->id, 'operator_type'=>'provider'])->saveQuietly();
    $listing = Listing::create(['name'=>'Court', 'venue_id'=>$this->venue->id, 'base_price'=>100,
        'capacity'=>4, 'slot_duration'=>1, 'payment_options'=>['cash_on_arrival']]);
    $manager = User::factory()->create(['status'=>User::ACTIVE])->assignRole('facility_admin');
    BusinessMembership::create(['business_id'=>$business->id, 'user_id'=>$manager->id, 'role'=>'facility_admin',
        'scope'=>'all', 'status'=>'active', 'version'=>1]);
    $manager->forceFill(['assigned_location_ids'=>[$this->venue->id], 'assigned_listing_ids'=>[$listing->id],
        'assigned_program_ids'=>[$this->program->id]])->saveQuietly();
    $other = User::factory()->create();
    $otherProgram = ClassProgram::create(['name'=>'Hidden', 'venue_id'=>$this->venue->id, 'status'=>'active']);
    mixMembership($this->person, $this->program);
    mixMembership($other, $otherProgram);
    mixBooking($this->person, $this->venue, ['listing_id'=>$listing->id]);
    mixBooking($other, $this->venue);
    mixJoin($other, $this->venue, 'accepted', ['listing_id'=>$listing->id]);
    mixJoin($this->person, $this->venue);
    mixJoin(User::factory()->create(), Venue::create(['name'=>'Hidden venue']), 'accepted', ['listing_id'=>$listing->id]);
    $this->actingAs($manager->fresh());
    expect(serviceMix($this)['customer_activity'])->toEqual(['venue_bookers'=>1, 'membership_customers'=>1,
        'event_joiners'=>null, 'unlinked_event_places'=>null, 'unique_customers'=>1, 'multi_service_customers'=>1]);
    $manager->forceFill(['custom_permissions'=>['grant'=>[Capabilities::VIEW_EVENTS], 'revoke'=>[Capabilities::VIEW_SUBSCRIPTIONS]]])->saveQuietly();
    $this->actingAs($manager->fresh());
    expect(serviceMix($this)['customer_activity'])->toEqual(['venue_bookers'=>1, 'membership_customers'=>null,
        'event_joiners'=>1, 'unlinked_event_places'=>0, 'unique_customers'=>2, 'multi_service_customers'=>0]);
});

it('keeps home totals aligned with reservation, enrolment and event dates including both boundaries', function () {
    $second = User::factory()->create();
    mixBooking($this->person, $this->venue, ['date'=>'2026-11-09']);
    mixBooking($this->person, $this->venue, ['date'=>'2026-11-10']);
    mixBooking($this->person, $this->venue, ['date'=>'2026-11-11']);
    mixBooking($this->person, $this->venue, ['date'=>'2026-11-12']);
    mixBooking($second, $this->venue, ['record_purpose'=>'provider_slot_block']);
    mixMembership($second, $this->program);
    mixJoin($this->person, $this->venue);
    mixJoin($second, $this->venue, 'accepted', ['game_date'=>'2026-11-12']);
    foreach (['2026-11-11','2026-11-12'] as $date) {
        ProviderMember::create(['name'=>'Member','program_id'=>$this->program->id,
            'created_by'=>$this->admin->id,'starts_on'=>$date,'currency'=>'QAR']);
    }
    $path = '/api/admin/dashboard/analytics/home?section=activity';
    $this->getJson($path.'&from_date=2026-11-10&to_date=2026-11-11')
        ->assertOk()->assertJson(['data'=>['activity'=>2,'customers'=>2,'programs'=>1,'events'=>1]]);
    $this->getJson($path)->assertOk()->assertJson(['data'=>['activity'=>4,'programs'=>2,'events'=>2]]);
    $this->getJson($path.'&from_date=2026-10-01&to_date=2026-10-01')
        ->assertOk()->assertJson(['data'=>['activity'=>0,'customers'=>0,'programs'=>0,'events'=>0]]);
});

it('requires a valid complete period when a home filter is supplied', function () {
    $path = '/api/admin/dashboard/analytics/home?section=activity&';
    foreach (['from_date=2026-11-01','to_date=2026-11-02','from_date=2026-11-02&to_date=2026-11-01',
        'from_date=2026-02-30&to_date=2026-03-03'] as $range) {
        $this->getJson($path.$range)->assertUnprocessable();
    }
});
