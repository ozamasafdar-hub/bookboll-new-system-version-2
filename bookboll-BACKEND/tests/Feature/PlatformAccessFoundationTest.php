<?php
use App\Models\{User,Venue,Booking,ClassProgram};
use App\Support\{Capabilities as C,AccessScope,PlatformScope,RoleGrantGuard};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB,Mail};
use Spatie\Permission\Models\Role;
uses(RefreshDatabase::class);
beforeEach(function(){config(['preview.workspace'=>true,'preview.enabled'=>true]);Mail::fake();foreach(C::platformRoles() as $role)Role::findOrCreate($role,'web');});
function platformAccount(string $role,array $attrs=[]): User {$u=User::factory()->create(array_merge(['status'=>User::ACTIVE],$attrs));$u->assignRole($role);return $u->fresh();}
it('enforces role ceilings and revoked prerequisites even with stored forbidden grants',function(){
    $staff=platformAccount('platform_staff',['custom_permissions'=>['grant'=>[C::REFUND_STRIPE,C::MANAGE_TEAM,C::EXPORT_BOOKINGS,C::VIEW_CUSTOMER_WALLETS],'revoke'=>[C::VIEW_BOOKINGS]]]);
    expect($staff->hasCapability(C::REFUND_CREDIT))->toBeTrue()->and($staff->hasCapability(C::VIEW_CUSTOMER_WALLETS))->toBeTrue();
    foreach([C::REFUND_STRIPE,C::MANAGE_TEAM,C::MANAGE_BOOKINGS,C::EXPORT_BOOKINGS] as $cap)expect($staff->hasCapability($cap))->toBeFalse();
    $viewer=platformAccount('platform_viewer',['custom_permissions'=>['grant'=>C::all()]]);
    foreach([C::MANAGE_BOOKINGS,C::REFUND_CREDIT,C::REFUND_STRIPE,C::EXPORT_PAYMENTS,C::MANAGE_TEAM] as $cap)expect($viewer->hasCapability($cap))->toBeFalse();
    $room=platformAccount('data_room',['custom_permissions'=>['grant'=>C::all()]]);expect($room->capabilities())->toBe([C::VIEW_ANALYTICS]);
    $admin=platformAccount('admin',['platform_scope_all'=>true,'custom_permissions'=>['revoke'=>[C::ACCEPT_PAYMENTS]]]);expect($admin->hasCapability(C::ACCEPT_PAYMENTS))->toBeFalse();
});
it('defaults to all locations and keeps selected venue assignments bounded',function(){
    $a=Venue::create(['name'=>'Assigned']);$b=Venue::create(['name'=>'Other']);
    $admin=platformAccount('admin');expect(AccessScope::allowedVenueIds($admin))->toBeNull();
    $admin->update(['assigned_location_ids'=>[$a->id]]);expect(AccessScope::allowedVenueIds($admin->fresh()))->toBe([$a->id]);
    expect(AccessScope::canTouchVenue($admin,$b->id))->toBeFalse();
    $u=platformAccount('platform_staff',['assigned_location_ids'=>[$a->id]]);expect(PlatformScope::contains($admin,$u))->toBeTrue();
    $u->update(['assigned_location_ids'=>[$a->id,$b->id]]);expect(PlatformScope::contains($admin,$u->fresh()))->toBeFalse();
});
it('does not allow admins to create or modify peers',function(){
    $a=platformAccount('admin',['platform_scope_all'=>true]);$peer=platformAccount('admin');$super=platformAccount('super_admin');
    expect(RoleGrantGuard::mayGrant($a,'admin'))->toBeFalse()->and(RoleGrantGuard::mayGrant($a,'super_admin'))->toBeFalse()->and(RoleGrantGuard::mayTouch($a,$peer))->toBeFalse();
    expect(RoleGrantGuard::mayGrant($a,'platform_viewer'))->toBeTrue()->and(RoleGrantGuard::mayGrant($super,'admin'))->toBeTrue();
    $this->actingAs($a)->putJson('/api/admin/users/'.$peer->id,['name'=>'changed'])->assertForbidden();
});
it('gives empty platform assignments all locations without changing role permissions',function(){
    $venue=Venue::create(['name'=>'Default scope venue']);
    foreach (C::platformRoles() as $role) {
        $u=platformAccount($role);
        expect(AccessScope::isGlobal($u))->toBeTrue()->and(AccessScope::allowedVenueIds($u))->toBeNull();
        expect(PlatformScope::venues($u)->whereKey($venue->id)->exists())->toBeTrue();
        if (in_array($role,['platform_staff','platform_viewer','data_room'])) expect($u->hasCapability(C::REFUND_STRIPE))->toBeFalse();
        if (in_array($role,['platform_viewer','data_room'])) expect($u->hasCapability(C::ACCEPT_PAYMENTS))->toBeFalse()->and($u->hasCapability(C::EXPORT_PAYMENTS))->toBeFalse();
    }
    $staff=platformAccount('platform_staff');
    DB::table('user_venue')->insert(['user_id'=>$staff->id,'venue_id'=>$venue->id]);
    expect(AccessScope::isGlobal($staff))->toBeFalse()->and(AccessScope::allowedVenueIds($staff))->toBe([$venue->id]);
});
it('allows a superadmin to clear scope but blocks a scoped admin from granting or editing default global scope',function(){
    $venue=Venue::create(['name'=>'Scoped venue']);
    $super=platformAccount('super_admin');$admin=platformAccount('admin',['assigned_location_ids'=>[$venue->id]]);
    $staff=platformAccount('platform_staff',['assigned_location_ids'=>[$venue->id]]);
    $empty=['assigned_location_ids'=>[],'assigned_country_ids'=>[],'assigned_city_ids'=>[],'assigned_business_ids'=>[],'platform_scope_all'=>false];
    $this->actingAs($admin)->putJson('/api/admin/users/'.$staff->id,$empty)->assertUnprocessable();
    $this->actingAs($super)->putJson('/api/admin/users/'.$staff->id,$empty)->assertOk();
    expect(AccessScope::isGlobal($staff->fresh()))->toBeTrue()->and(PlatformScope::contains($admin,$staff->fresh()))->toBeFalse();
    $this->actingAs($admin)->putJson('/api/admin/users/'.$staff->id,['status'=>'inactive'])->assertForbidden();
});
it('denies viewer writes and exports before a controller can mutate anything',function(){
    $u=platformAccount('platform_viewer',['platform_scope_all'=>true,'custom_permissions'=>['grant'=>C::all()]]);$this->actingAs($u);
    foreach(['/api/admin/bookings/dashboard','/api/admin/payments/confirm','/api/admin/provider-members','/api/admin/customer-wallets/credits/1/bank-refund','/api/admin/users'] as $path)$this->postJson($path,[])->assertForbidden();
    $this->getJson('/api/admin/bookings/export')->assertForbidden();
    $this->getJson('/api/admin/payments/export')->assertForbidden();
});
it('allows only aggregate analytics for data room accounts',function(){
    $v=Venue::create(['name'=>'Visible']);$other=Venue::create(['name'=>'Hidden']);$customer=User::factory()->create();
    foreach([$v,$other] as $venue)Booking::create(['user_id'=>$customer->id,'venue_id'=>$venue->id,'subtotal'=>100,'total_price'=>100]);
    $u=platformAccount('data_room',['assigned_location_ids'=>[$v->id]]);$this->actingAs($u);
    $res=$this->getJson('/api/admin/data-room/analytics')->assertOk()->assertJsonPath('data.bookings',1);
    expect($res->getContent())->not->toContain($customer->email)->not->toContain('user_id');
    foreach(['/api/admin/bookings/dashboard','/api/admin/reference-data','/api/admin/users','/api/admin/payments/export','/api/admin/customer-wallets'] as $path)$this->getJson($path)->assertForbidden();
});
it('keeps customer wallet access opt-in and Stripe refunds unavailable to staff',function(){
    $staff=platformAccount('platform_staff',['platform_scope_all'=>true]);$this->actingAs($staff)->getJson('/api/admin/customer-wallets')->assertForbidden();
    $staff->update(['custom_permissions'=>['grant'=>[C::VIEW_CUSTOMER_WALLETS,C::REFUND_STRIPE]]]);$this->actingAs($staff->fresh());
    $this->getJson('/api/admin/customer-wallets')->assertOk();
    $this->postJson('/api/admin/customer-wallets/credits/1/bank-refund',[])->assertForbidden();
    $this->getJson('/api/admin/bookings/export')->assertForbidden();
});
it('limits global credit pool activity to unrestricted wallet administrators',function(){
    $venue=Venue::create(['name'=>'Scoped club']);
    foreach ([
        platformAccount('admin',['assigned_location_ids'=>[$venue->id]]),
        platformAccount('platform_staff',['platform_scope_all'=>true,'custom_permissions'=>['grant'=>[C::VIEW_CUSTOMER_WALLETS,C::VIEW_WALLET]]]),
        platformAccount('admin',['platform_scope_all'=>true,'custom_permissions'=>['revoke'=>[C::VIEW_CUSTOMER_WALLETS]]]),
    ] as $actor) {
        $this->actingAs($actor)->getJson('/api/admin/customer-wallets/pool')->assertForbidden();
        $this->getJson('/api/admin/bookboll-balance/statement?movement=credit')->assertForbidden();
    }
    $this->actingAs(platformAccount('admin',['platform_scope_all'=>true]))->getJson('/api/admin/customer-wallets/pool')
        ->assertOk()->assertJsonPath('data.difference_minor',0);
});

it('requires export permission for query-string processing-cost downloads',function(){
    foreach (['platform_staff','platform_viewer'] as $role) {
        $actor=platformAccount($role,['platform_scope_all'=>true]);
        $this->actingAs($actor)->getJson('/api/admin/payments/999999/processing-cost?download=1')->assertForbidden();
        $this->getJson('/api/admin/payments/999999/processing-cost?download=true&format=pdf')->assertForbidden();
        // Ordinary evidence remains readable; a missing payment reaches its ownership lookup.
        $this->getJson('/api/admin/payments/999999/processing-cost')->assertNotFound();
    }
    $staff=platformAccount('platform_staff',['platform_scope_all'=>true,'custom_permissions'=>['grant'=>[C::EXPORT_PAYMENTS]]]);
    $this->actingAs($staff)->getJson('/api/admin/payments/999999/processing-cost?download=1')->assertNotFound();
});
it('guards legacy invoices by export permission and record scope before creating a file',function(){
    $inside=Venue::create(['name'=>'Assigned invoice venue']);$outside=Venue::create(['name'=>'Other invoice venue']);
    $booking=Booking::create(['user_id'=>User::factory()->create()->id,'venue_id'=>$outside->id,'subtotal'=>100,'total_price'=>100]);
    $staff=platformAccount('platform_staff',['assigned_location_ids'=>[$inside->id]]);
    $this->actingAs($staff)->postJson('/api/admin/bookings/generate-invoice',['booking_id'=>$booking->id])->assertForbidden();
    $admin=platformAccount('admin',['assigned_location_ids'=>[$inside->id]]);
    $this->actingAs($admin)->postJson('/api/admin/bookings/generate-invoice',['booking_id'=>$booking->id])->assertForbidden();
    $admin->update(['platform_scope_all'=>true,'custom_permissions'=>['revoke'=>[C::EXPORT_PAYMENTS]]]);
    $this->actingAs($admin->fresh())->getJson('/api/admin/bookboll-balance/transfers/999999/receipt')->assertForbidden();
    expect(\App\Models\User::find($booking->user_id)->invoices()->count())->toBe(0);
});
it('guards legacy booking and payment URLs before reads or mutations',function(){
    $inside=Venue::create(['name'=>'Assigned']);$outside=Venue::create(['name'=>'Other']);
    $customer=User::factory()->create();
    $local=Booking::create(['user_id'=>$customer->id,'venue_id'=>$inside->id,'status'=>'pending','subtotal'=>10,'total_price'=>10]);
    $hidden=Booking::create(['user_id'=>$customer->id,'venue_id'=>$outside->id,'status'=>'pending','subtotal'=>20,'total_price'=>20]);
    $payment=\App\Models\Payment::withoutEvents(fn()=>\App\Models\Payment::create(['booking_id'=>$hidden->id,'user_id'=>$customer->id,'payment_id'=>'scope-legacy','type'=>'full','method'=>'cash','status'=>'pending','amount'=>20,'currency'=>'QAR']));
    foreach (['admin','platform_staff','platform_viewer'] as $role) {
        $u=platformAccount($role,['assigned_location_ids'=>[$inside->id]]);$this->actingAs($u);
        $this->getJson('/api/admin/bookings/'.$hidden->id)->assertForbidden();
        $this->getJson('/api/admin/payments/'.$payment->id)->assertNotFound();
        foreach (['confirm','completed','cancel'] as $action) $this->postJson('/api/admin/bookings/'.$action,['booking_id'=>$hidden->id,'send_confirmation_email'=>false])->assertForbidden();
        $this->putJson('/api/admin/bookings/'.$hidden->id,['notes'=>'Forbidden change'])->assertForbidden();
        $this->postJson('/api/admin/payments/confirm',['booking_id'=>$local->id,'selected_due_bookings'=>[['id'=>$hidden->id,'amount'=>20]],'total_amount'=>30,'payment_method'=>'cash'])->assertForbidden();
    }
    expect($hidden->fresh()->status)->toBe('pending')->and($hidden->fresh()->notes)->toBeNull()->and($payment->fresh()->status)->toBe('pending');
});
it('scopes the team directory without exposing a broader overlapping assignment',function(){
    $v=Venue::create(['name'=>'Local']);$outside=Venue::create(['name'=>'Outside']);
    $admin=platformAccount('admin',['assigned_location_ids'=>[$v->id]]);
    $inside=platformAccount('platform_staff',['assigned_location_ids'=>[$v->id]]);
    $broader=platformAccount('platform_staff',['assigned_location_ids'=>[$v->id,$outside->id]]);
    $ids=\App\Support\TeamDirectory::scope(User::query(),$admin)->pluck('id')->all();
    expect($ids)->toContain($inside->id)->not->toContain($broader->id);
});
it('intersects country city business and venue scope and blocks changing a venue destination',function(){
    $country=\Nnjeim\World\Models\Country::create(['name'=>'QA','iso2'=>'QA','iso3'=>'QAT','phone_code'=>'974','region'=>'Asia','subregion'=>'Western Asia','status'=>1]);
    $state=\Nnjeim\World\Models\State::create(['name'=>'Doha','country_id'=>$country->id,'country_code'=>'QAT']);
    $city=\Nnjeim\World\Models\City::create(['name'=>'Doha','country_id'=>$country->id,'country_code'=>'QAT','state_id'=>$state->id,'status'=>1]);
    $other=\Nnjeim\World\Models\City::create(['name'=>'Other city','country_id'=>$country->id,'country_code'=>'QAT','state_id'=>$state->id,'status'=>1]);
    $b=\App\Models\Business::create(['name'=>'A','username'=>'scope-a']);$b2=\App\Models\Business::create(['name'=>'B','username'=>'scope-b']);
    $v=Venue::forceCreate(['name'=>'Assigned','country_id'=>$country->id,'city_id'=>$city->id,'business_id'=>$b->id]);
    $outside=Venue::forceCreate(['name'=>'Outside','country_id'=>$country->id,'city_id'=>$other->id,'business_id'=>$b->id]);
    Venue::forceCreate(['name'=>'Other business','country_id'=>$country->id,'city_id'=>$city->id,'business_id'=>$b2->id]);
    $admin=platformAccount('admin',['assigned_country_ids'=>[$country->id],'assigned_city_ids'=>[$city->id],'assigned_business_ids'=>[$b->id]]);
    expect(AccessScope::allowedVenueIds($admin))->toBe([$v->id]);
    $this->actingAs($admin)->putJson('/api/admin/venues/dashboard/'.$v->id,['name'=>'Moved','city_id'=>$other->id,'country_id'=>$country->id])->assertForbidden();
    try{PlatformScope::assertVenueDestination($admin,['city_id'=>$other->id,'country_id'=>$country->id],$v);test()->fail('Outside destination allowed');}catch(\Symfony\Component\HttpKernel\Exception\HttpException $e){expect($e->getStatusCode())->toBe(403);}
    $broad=platformAccount('platform_staff',['assigned_country_ids'=>[$country->id]]);expect(PlatformScope::contains($admin,$broad))->toBeFalse();
});
it('does not expose memberships at another venue through the same provider owner',function(){
    $owner=User::factory()->create();$v=Venue::create(['name'=>'Local','owner_user_id'=>$owner->id]);$out=Venue::create(['name'=>'Other','owner_user_id'=>$owner->id]);
    $a=ClassProgram::create(['name'=>'Local membership','venue_id'=>$v->id,'mapped_owner_user_id'=>$owner->id]);
    $b=ClassProgram::create(['name'=>'Hidden membership','venue_id'=>$out->id,'mapped_owner_user_id'=>$owner->id]);
    $staff=platformAccount('platform_staff',['assigned_location_ids'=>[$v->id]]);
    expect(AccessScope::scopedProgramIds($staff,[$v->id]))->toContain($a->id)->not->toContain($b->id);
});
it('validates delegated scope and prevents grants above the actor',function(){
    $v=Venue::create(['name'=>'Assigned']);$out=Venue::create(['name'=>'Other']);
    $admin=platformAccount('admin',['assigned_location_ids'=>[$v->id]]);$this->actingAs($admin);
    $payload=['name'=>'New staff','email'=>'new-scope@test.local','role'=>'platform_staff','status'=>'active','assigned_location_ids'=>[$out->id]];
    $this->postJson('/api/admin/users',$payload)->assertUnprocessable();
    $payload['assigned_location_ids']=[];$this->postJson('/api/admin/users',$payload)->assertUnprocessable();
    $payload['assigned_location_ids']=[$v->id];$this->postJson('/api/admin/users',$payload)->assertOk();
    $admin->update(['custom_permissions'=>['revoke'=>[C::EXPORT_PAYMENTS]]]);$this->actingAs($admin->fresh());$payload['email']='second-scope@test.local';$payload['custom_permissions']=['grant'=>[C::EXPORT_PAYMENTS]];
    $this->postJson('/api/admin/users',$payload)->assertUnprocessable();
});

it('keeps customer credit sources inside the assigned venue',function(){
    $v=Venue::create(['name'=>'Local wallet']);$outside=Venue::create(['name'=>'Other wallet']);$customer=User::factory()->create();$credits=[];
    foreach([$v,$outside] as $venue){
        $b=Booking::create(['user_id'=>$customer->id,'venue_id'=>$venue->id,'subtotal'=>100,'total_price'=>100]);
        $p=\App\Models\Payment::withoutEvents(fn()=>\App\Models\Payment::create(['booking_id'=>$b->id,'user_id'=>$customer->id,'payment_id'=>'SCOPE-'.$venue->id,'type'=>'full','method'=>'online','status'=>'paid','amount'=>100,'currency'=>'AUD']));
        $credits[]=\App\Models\CustomerBookingCredit::create(['user_id'=>$customer->id,'payment_id'=>$p->id,'source_type'=>'refund_credit','source_key'=>'scope:'.$p->id,'currency'=>'AUD','amount_minor'=>10000,'native_amount_minor'=>10000,'native_currency'=>'AUD','available_at'=>now()]);
    }
    $staff=platformAccount('platform_staff',['assigned_location_ids'=>[$v->id],'custom_permissions'=>['grant'=>[C::VIEW_CUSTOMER_WALLETS]]]);
    expect(\App\Support\CustomerWalletScope::apply(\App\Models\CustomerBookingCredit::query(),$staff)->pluck('id')->all())->toBe([$credits[0]->id]);
    $this->actingAs($staff)->getJson('/api/admin/customer-wallets/'.$customer->id)->assertOk()->assertJsonCount(1,'data.entries');
    $this->postJson('/api/admin/customer-wallets/credits/'.$credits[1]->id.'/hold',['hold'=>true,'reason'=>'Outside scope check'])->assertForbidden();
});
it('lets a viewer read bookings while a revoked export prerequisite wins over an added export grant',function(){
    $v=Venue::create(['name'=>'Read only']);$viewer=platformAccount('platform_viewer',['assigned_location_ids'=>[$v->id]]);
    $this->actingAs($viewer)->getJson('/api/admin/bookings/dashboard')->assertOk();
    $staff=platformAccount('platform_staff',['assigned_location_ids'=>[$v->id],'custom_permissions'=>['grant'=>[C::EXPORT_BOOKINGS]]]);
    expect($staff->hasCapability(C::EXPORT_BOOKINGS))->toBeTrue();
    $this->actingAs($staff)->getJson('/api/admin/bookings/dashboard?export=1')->assertOk();
    $staff->update(['custom_permissions'=>['grant'=>[C::EXPORT_BOOKINGS],'revoke'=>[C::VIEW_BOOKINGS]]]);
    $this->actingAs($staff->fresh())->getJson('/api/admin/bookings/export')->assertForbidden();
    $this->getJson('/api/admin/bookings/dashboard?export=1')->assertForbidden();
});

it('normalizes only orphan platform team roles and preserves provider accounts',function(){
    foreach(['staff','provider_viewer']as$role)Role::findOrCreate($role,'web');
    $v=Venue::create(['name'=>'Legacy assignment']);$legacy=platformAccount('staff',['assigned_location_ids'=>[$v->id]]);
    $viewer=platformAccount('provider_viewer',['assigned_location_ids'=>[$v->id]]);
    $owner=User::factory()->create();$provider=platformAccount('staff',['owner_user_id'=>$owner->id]);
    $migration=require database_path('migrations/2026_12_14_000002_normalize_legacy_platform_team.php');$migration->up();
    expect($legacy->fresh()->hasRole('platform_staff'))->toBeTrue()->and(AccessScope::allowedVenueIds($legacy->fresh()))->toBe([$v->id]);
    expect($viewer->fresh()->hasRole('platform_viewer'))->toBeTrue()->and($provider->fresh()->hasRole('staff'))->toBeTrue();
    expect(DB::table('platform_access_migrations')->where('user_id',$legacy->id)->exists())->toBeTrue();
});

it('matches the Home fee tile to effective analytics, payment and platform scope', function () {
    $path = '/api/admin/dashboard/analytics/home?section=fees';
    $grant = [C::VIEW_ANALYTICS, C::VIEW_PAYMENTS, C::ACCEPT_PAYMENTS];
    $venue = Venue::create(['name'=>'Scoped fee fixture']);
    $pins = ['assigned_location_ids'=>[$venue->id]];
    // Existing accounts with all geographic assignments empty are global,
    // even when the newer all-locations checkbox was never explicitly set.
    foreach ([
        platformAccount('admin', ['platform_scope_all'=>false]),
        platformAccount('admin', ['platform_scope_all'=>true]),
        platformAccount('platform_staff', $pins + ['custom_permissions'=>['grant'=>$grant]]),
    ] as $account) {
        $this->actingAs($account)->getJson($path)->assertOk()
            ->assertJsonPath('data.platform_fees_aud', ['amount_minor'=>0, 'missing_count'=>0]);
    }
    foreach ([
        platformAccount('admin', $pins),
        platformAccount('country_admin', $pins),
        platformAccount('platform_viewer', ['custom_permissions'=>['grant'=>$grant]]),
        platformAccount('data_room'),
        platformAccount('platform_staff'),
        platformAccount('platform_staff', ['custom_permissions'=>['grant'=>[C::VIEW_ANALYTICS], 'revoke'=>[C::VIEW_PAYMENTS]]]),
    ] as $account) {
        $this->actingAs($account)->getJson($path)->assertForbidden();
    }
});
