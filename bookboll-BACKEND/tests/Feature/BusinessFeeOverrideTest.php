<?php

use App\Models\{AuditLog, Business, BusinessMembership, MarketSetting, User};
use App\Support\{Capabilities, CommissionPolicy, MarketSettings};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\{Permission, Role};

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['preview.workspace'=>true]);
    foreach (['super_admin','admin','country_admin','platform_staff','provider_admin'] as $name) {
        $role = Role::findOrCreate($name, 'web');
        foreach (Capabilities::roleMap()[$name] ?? [] as $key) $role->givePermissionTo(Permission::findOrCreate($key, 'web'));
    }
    $this->superadmin = User::factory()->create(['status'=>'active']); $this->superadmin->assignRole('super_admin');
    $this->owner = User::factory()->create(['status'=>'active']); $this->owner->assignRole('provider_admin');
    $this->business = Business::create(['name'=>'Fee QA','username'=>'fee-qa','owner_id'=>$this->owner->id,'plan'=>'free']);
    BusinessMembership::create(['business_id'=>$this->business->id,'user_id'=>$this->owner->id,'role'=>'owner','scope'=>'all','status'=>'active']);
    ['venue'=>$this->venue,'listings'=>$listings] = courtPool(4, ['court'=>['max'=>2]]);
    $this->venue->forceFill(['business_id'=>$this->business->id,'owner_user_id'=>$this->owner->id,'operator_type'=>'provider','currency_override'=>'QAR'])->save();
    $this->listing = $listings['court'];
    $this->listing->forceFill(['commission_rate'=>null,'website_commission_rate'=>null,'base_price'=>350,
        'payment_options'=>['deposit'=>['enabled'=>true,'amount'=>100],'deposit_amount'=>50,'deposit_enabled'=>true,'site_deposit_enabled'=>true]])->save();
});

it('saves independent business overrides including zero, audits and rejects stale or invalid edits', function () {
    $url = '/api/admin/businesses/'.$this->business->id.'/booking-fees';
    $this->actingAs($this->superadmin);
    $initial = $this->getJson($url)->assertOk()->json('data');
    $payload = ['marketplace'=>0,'website'=>7.25,'revision'=>$initial['revision'],'reason'=>'Agreed custom business fees','channels'=>['marketplace','website'],'scope'=>'default','venue_ids'=>[],'listing_ids'=>[]];
    $payload['review_token']=$this->postJson($url.'/preview',$payload)->assertOk()->json('data.review_token');
    $payload['confirmed']=true;
    $this->putJson($url,$payload)->assertOk();
    expect(CommissionPolicy::effectiveRatePct($this->listing,'marketplace'))->toBe(0.0)
        ->and(CommissionPolicy::effectiveRatePct($this->listing,'site'))->toBe(7.25);
    expect(AuditLog::where('action','business.fees_changed')->count())->toBe(1);
    $this->putJson($url,$payload)->assertConflict();
    $revision=$this->getJson($url)->json('data.revision');
    foreach ([-1,101,1.234] as $bad) $this->putJson($url,array_merge($payload,['website'=>$bad,'revision'=>$revision]))->assertUnprocessable();
    $clear=array_merge($payload,['marketplace'=>null,'website'=>null,'revision'=>$revision]);
    $clear['review_token']=$this->postJson($url.'/preview',$clear)->assertOk()->json('data.review_token');
    $this->putJson($url,$clear)->assertOk();
    expect($this->business->fresh()->website_commission_rate)->toBeNull();
});

it('allows only superadmins to change business fees', function ($role) {
    $actor=$role==='provider_admin'?$this->owner:User::factory()->create(['status'=>'active']);
    if ($role!=='provider_admin') $actor->assignRole($role);
    $this->actingAs($actor);
    $url='/api/admin/businesses/'.$this->business->id.'/booking-fees';
    $this->getJson($url)->assertForbidden();
    $this->putJson($url,['marketplace'=>0,'website'=>0,'revision'=>'x','reason'=>'Attempt to change fees'])->assertForbidden();
})->with(['admin','country_admin','platform_staff','provider_admin']);

it('resolves listing then business independently, retaining fixed marketplace deposits', function () {
    $this->business->forceFill(['marketplace_commission_rate'=>21.5,'website_commission_rate'=>8.25])->save();
    $this->listing->forceFill(['commission_rate'=>17.25,'website_commission_rate'=>0])->save();
    $deposit=CommissionPolicy::quote($this->listing,'marketplace',35000,'QAR','deposit');
    expect($deposit['due_now_minor'])->toBe(10000)->and($deposit['fee_minor'])->toBe(6038)->and($deposit['fee_type'])->toBe('percentage')
        ->and($deposit['merchant_share_minor'])->toBe(28962)->and($deposit['rate_source'])->toBe('listing');
    expect(CommissionPolicy::quote($this->listing,'marketplace',35000,'QAR','online')['fee_minor'])->toBe(6038);
    expect(CommissionPolicy::quote($this->listing,'site',35000,'QAR','deposit')['fee_minor'])->toBe(0);
    $this->listing->forceFill(['commission_rate'=>null,'website_commission_rate'=>null])->save();
    expect(CommissionPolicy::resolve($this->listing,'site'))->toBe(['rate'=>8.25,'source'=>'business']);
    expect(CommissionPolicy::quote($this->listing,'marketplace',5000,'QAR','deposit')['due_now_minor'])->toBe(3500);
});

it('preserves legacy fixed deposits on ordinary saves and controls both listing override fields', function ($owned) {
    if ($owned) $this->venue->forceFill(['business_id'=>null,'owner_user_id'=>null,'operator_type'=>'bookboll'])->save();
    $url='/api/admin/listings/dashboard/'.$this->listing->id;
    $this->actingAs($this->superadmin)->putJson($url,['commission_rate'=>12.5,'website_commission_rate'=>6.75,'payment'=>['deposit_enabled'=>true]])->assertOk()->assertJsonPath('success',true);
    $listing=$this->listing->fresh();
    expect($listing->name)->toBe($this->listing->name)->and((float)$listing->base_price)->toBe(350.0)
        ->and($listing->payment_options['site_deposit_enabled'])->toBeTrue();
    expect(CommissionPolicy::fixedDeposit($listing))->toBe(100.0)->and((float)$listing->website_commission_rate)->toBe(6.75);
    $this->putJson($url,['commission_rate'=>100.01])->assertUnprocessable();
    $this->putJson($url,['website_commission_rate'=>-1])->assertUnprocessable();
    $this->putJson($url,['commission_rate'=>null,'website_commission_rate'=>null,'payment'=>['deposit_enabled'=>true,'deposit_amount'=>0]])->assertOk();
    expect($this->listing->fresh()->commission_rate)->toBeNull()->and(CommissionPolicy::fixedDeposit($this->listing->fresh()))->toBe(0.0);
})->with([false,true]);

it('prevents provider fee edits while preserving their fixed deposit when changing payment methods', function () {
    $this->listing->update(['payment_options'=>array_merge($this->listing->payment_options,['site_deposit_amount'=>35])]);
    $url='/api/admin/listings/dashboard/'.$this->listing->id;
    $this->actingAs($this->owner)->putJson($url,['payment'=>['deposit_enabled'=>true]])->assertOk()->assertJsonPath('success',true);
    expect(CommissionPolicy::fixedDeposit($this->listing->fresh()))->toBe(100.0)->and(CommissionPolicy::fixedDeposit($this->listing->fresh(),'site'))->toBe(35.0);
    foreach ([['commission_rate'=>0], ['website_commission_rate'=>0]] as $payload) $this->putJson($url, $payload)->assertForbidden();
    $this->putJson($url, ['payment'=>['site_deposit_amount'=>99]])->assertOk();
    expect(CommissionPolicy::fixedDeposit($this->listing->fresh(), 'site'))->toBe(99.0);
    $legacy = new \Illuminate\Http\Request(['payment_options'=>['deposit'=>['amount'=>246]]]);
    $legacy->setUserResolver(fn () => $this->owner);
    expect(fn () => \App\Support\ListingFeeControl::prepare($legacy,$legacy->all(),$this->listing,'payment_options'))->toThrow(\Illuminate\Validation\ValidationException::class);
});

it('saves independent website fixed deposits and restores percentage fees when cleared', function ($owned) {
    if ($owned) $this->venue->forceFill(['business_id'=>null,'owner_user_id'=>null,'operator_type'=>'bookboll'])->save();
    $url='/api/admin/listings/dashboard/'.$this->listing->id;
    $this->actingAs($this->superadmin)->putJson($url,['payment'=>['site_deposit_amount'=>60]])->assertOk();
    $this->getJson($url)->assertOk()->assertJsonPath('data.payment.site_deposit_amount',60);
    $listing=$this->listing->fresh();
    expect(CommissionPolicy::fixedDeposit($listing))->toBe(100.0);
    expect(CommissionPolicy::quote($listing,'site',35000,'QAR','deposit')['due_now_minor'])->toBe(6000);
    expect(CommissionPolicy::quote($listing,'site',35000,'QAR','online')['fee_minor'])->toBe(3500);
    expect(CommissionPolicy::quote($listing,'site',4000,'QAR','deposit')['due_now_minor'])->toBe(2800);
    $this->putJson($url,['payment'=>['site_deposit_enabled'=>true]])->assertOk();
    expect(CommissionPolicy::fixedDeposit($this->listing->fresh(),'site'))->toBe(60.0);
    foreach ([-1,1.234,100000000] as $amount) $this->putJson($url,['payment'=>['site_deposit_amount'=>$amount]])->assertUnprocessable();
    $this->putJson($url,['payment'=>['site_deposit_amount'=>0]])->assertOk();
    expect(CommissionPolicy::quote($this->listing->fresh(),'site',35000,'QAR','deposit')['fee_minor'])->toBe(3500);
})->with([false,true]);

function feeScopePayload($test, string $url, array $extra = []): array
{
    return array_merge(['marketplace'=>11,'website'=>6,'channels'=>['marketplace','website'],'scope'=>'default','venue_ids'=>[],'listing_ids'=>[],
        'revision'=>$test->getJson($url)->assertOk()->json('data.revision'),'reason'=>'QA reviewed fee agreement'], $extra);
}
function feeScopeCommit($test, string $url, array $payload): array
{
    $preview=$test->postJson($url.'/preview',$payload)->assertOk()->json('data');
    $test->putJson($url,$payload+['confirmed'=>true,'review_token'=>$preview['review_token']])->assertOk();
    return $preview;
}
function feeScopeSecondVenue($test): array
{
    $venue=$test->venue->replicate();
    $venue->name='Second fee venue';
    $venue->save();
    $venue->forceFill(['business_id'=>$test->business->id,'owner_user_id'=>$test->owner->id,'currency_override'=>'QAR'])->save();
    $listings=[];
    foreach (['first','second'] as $name) {
        $listing=$test->listing->replicate();
        $listing->forceFill(['venue_id'=>$venue->id,'name'=>$name,'commission_rate'=>22,'website_commission_rate'=>8])->save();
        $listings[$name]=$listing;
    }
    return [$venue,$listings['first'],$listings['second']];
}

it('reviews venue rates before applying and preserves child overrides and fixed deposits', function ($owned) {
    if ($owned) $this->venue->forceFill(['business_id'=>null,'owner_user_id'=>null,'operator_type'=>'bookboll'])->save();
    $this->business->forceFill(['marketplace_commission_rate'=>18,'website_commission_rate'=>9])->save();
    $this->listing->forceFill(['commission_rate'=>13])->save();
    $this->actingAs($this->superadmin);
    $url='/api/admin/venues/'.$this->venue->id.'/booking-fees';
    $payload=feeScopePayload($this,$url);
    $preview=$this->postJson($url.'/preview',$payload)->assertOk()->json('data');
    expect($this->venue->fresh()->website_commission_rate)->toBeNull();
    $row=collect($preview['rows'])->firstWhere('type','listing');
    expect($row['before']['marketplace']['rate'])->toEqual(13)->and($row['after']['marketplace']['rate'])->toEqual(13)
        ->and($row['after']['website'])->toBe(['rate'=>6,'source'=>'venue'])->and($row['fixed']['marketplace'])->toEqual(100);
    $this->putJson($url,$payload)->assertUnprocessable();
    $this->putJson($url,$payload+['confirmed'=>true,'review_token'=>$preview['review_token']])->assertOk();
    $listing=$this->listing->fresh();
    expect(CommissionPolicy::resolve($listing,'site'))->toBe(['rate'=>6.0,'source'=>'venue']);
    expect(CommissionPolicy::quote($listing,'marketplace',35000,'QAR','deposit')['fee_minor'])->toBe(4550);
    expect(AuditLog::where('action','venue.fees_changed')->count())->toBe(1);
    $this->getJson('/api/admin/reference-data')->assertOk()->assertJsonFragment(['website'=>['rate'=>6,'source'=>'venue']]);
})->with([false,true]);

it('applies all children only for selected fee channels and preserves every fixed amount', function () {
    [$second,$a,$b]=feeScopeSecondVenue($this);
    $this->venue->forceFill(['marketplace_commission_rate'=>19,'website_commission_rate'=>7])->save();
    $this->listing->forceFill(['commission_rate'=>14,'website_commission_rate'=>4])->save();
    $this->actingAs($this->superadmin);
    $url='/api/admin/businesses/'.$this->business->id.'/booking-fees';
    $preview=feeScopeCommit($this,$url,feeScopePayload($this,$url,['scope'=>'all','channels'=>['marketplace'],'marketplace'=>0]));
    expect($preview['listing_count'])->toBe(3);
    foreach ([$this->listing,$a,$b] as $listing) expect($listing->fresh()->commission_rate)->toBeNull()->and(CommissionPolicy::resolve($listing->fresh(),'marketplace'))->toBe(['rate'=>0.0,'source'=>'business']);
    expect((float)$this->venue->fresh()->website_commission_rate)->toBe(7.0)->and((float)$this->listing->fresh()->website_commission_rate)->toBe(4.0)
        ->and(CommissionPolicy::fixedDeposit($this->listing->fresh()))->toBe(100.0);
});

it('selected venues and listings leave the business default and unselected siblings untouched', function () {
    [$second,$a,$b]=feeScopeSecondVenue($this);
    $this->business->forceFill(['marketplace_commission_rate'=>18,'website_commission_rate'=>9])->save();
    $this->listing->forceFill(['commission_rate'=>24,'website_commission_rate'=>7])->save();
    $this->actingAs($this->superadmin);
    $url='/api/admin/businesses/'.$this->business->id.'/booking-fees';
    $preview=feeScopeCommit($this,$url,feeScopePayload($this,$url,['scope'=>'selected','venue_ids'=>[$this->venue->id],'listing_ids'=>[$a->id]]));
    expect($preview['listing_count'])->toBe(2)->and($preview['unchanged_listings'])->toBe(1)
        ->and((float)$this->business->fresh()->marketplace_commission_rate)->toBe(18.0)
        ->and($second->fresh()->website_commission_rate)->toBeNull()
        ->and($this->listing->fresh()->commission_rate)->toBeNull()
        ->and(CommissionPolicy::resolve($this->listing->fresh(),'site'))->toBe(['rate'=>6.0,'source'=>'venue'])
        ->and(CommissionPolicy::resolve($a->fresh(),'marketplace'))->toBe(['rate'=>11.0,'source'=>'listing'])
        ->and((float)$b->fresh()->commission_rate)->toBe(22.0);
    $venueUrl='/api/admin/venues/'.$second->id.'/booking-fees';
    feeScopeCommit($this,$venueUrl,feeScopePayload($this,$venueUrl,['scope'=>'selected','listing_ids'=>[$a->id],'marketplace'=>null,'website'=>null]));
    expect(CommissionPolicy::resolve($a->fresh(),'site'))->toBe(['rate'=>9.0,'source'=>'business'])->and((float)$b->fresh()->website_commission_rate)->toBe(8.0);
});

it('rejects changed selections, stale child settings and foreign items without partial writes', function () {
    [$second,$a,$b]=feeScopeSecondVenue($this);
    $foreign=$second->replicate();
    $foreign->forceFill(['name'=>'Foreign fee venue','business_id'=>null,'owner_user_id'=>null])->save();
    $foreignListing=$a->replicate();
    $foreignListing->forceFill(['venue_id'=>$foreign->id,'name'=>'Foreign listing'])->save();
    $this->actingAs($this->superadmin);
    $url='/api/admin/businesses/'.$this->business->id.'/booking-fees';
    foreach ([['scope'=>'selected'],['scope'=>'selected','venue_ids'=>[$foreign->id]],['scope'=>'selected','listing_ids'=>[$foreignListing->id]],['scope'=>'all','listing_ids'=>[$a->id]]] as $invalid) {
        $this->postJson($url.'/preview',feeScopePayload($this,$url,$invalid))->assertUnprocessable();
    }
    $payload=feeScopePayload($this,$url,['scope'=>'selected','listing_ids'=>[$a->id]]);
    $token=$this->postJson($url.'/preview',$payload)->assertOk()->json('data.review_token');
    $this->putJson($url,array_merge($payload,['website'=>1,'confirmed'=>true,'review_token'=>$token]))->assertConflict();
    $this->putJson($url,array_merge($payload,['listing_ids'=>[$b->id],'confirmed'=>true,'review_token'=>$token]))->assertConflict();
    $b->forceFill(['website_commission_rate'=>3])->save();
    $this->putJson($url,$payload+['confirmed'=>true,'review_token'=>$token])->assertConflict();
    expect((float)$a->fresh()->website_commission_rate)->toBe(8.0)->and($this->business->fresh()->website_commission_rate)->toBeNull();
});

it('rejects provider and platform staff access to venue fee review and writes', function ($role) {
    $actor=$role==='provider_admin'?$this->owner:User::factory()->create(['status'=>'active']);
    if ($role!=='provider_admin') $actor->assignRole($role);
    $this->actingAs($actor);
    $url='/api/admin/venues/'.$this->venue->id.'/booking-fees';
    $this->getJson($url)->assertForbidden();
    $this->postJson($url.'/preview',[])->assertForbidden();
    $this->putJson($url,[])->assertForbidden();
})->with(['admin','country_admin','platform_staff','provider_admin']);

it('rejects attempts to reintroduce offline fees at any scope',function($level,$scope){
 [$venue,$a,$b]=feeScopeSecondVenue($this);$a->forceFill(['offline_commission_rate'=>4])->save();$b->forceFill(['offline_commission_rate'=>5])->save();
 $this->actingAs($this->superadmin);$url=$level==='business'?'/api/admin/businesses/'.$this->business->id.'/booking-fees':'/api/admin/venues/'.$venue->id.'/booking-fees';
 $body=feeScopePayload($this,$url,['channels'=>['offline'],'offline'=>2,'scope'=>$scope,'listing_ids'=>$scope==='selected'?[$a->id]:[]]);
 $this->postJson($url.'/preview',$body)->assertUnprocessable();
 expect(\App\Services\BusinessWalletLedger::offlineRate($a->fresh())['rate'])->toBe(0.0)->and(\App\Services\BusinessWalletLedger::offlineRate($b->fresh())['rate'])->toBe(0.0);
 expect((float)$a->fresh()->commission_rate)->toBe(22.0)->and((float)$a->fresh()->website_commission_rate)->toBe(8.0);
})->with([['business','all'],['business','selected'],['venue','all'],['venue','selected']]);

it('reviews membership children separately from booking listings and applies only the confirmed scope', function ($level, $scope) {
    $program = \App\Models\ClassProgram::create(['venue_id'=>$this->venue->id, 'name'=>'Junior club', 'offline_commission_rate'=>8, 'website_commission_rate'=>9]);
    $sibling = $program->replicate();
    $sibling->forceFill(['name'=>'Senior club', 'uuid'=>(string) \Illuminate\Support\Str::uuid()])->save();
    $this->listing->forceFill(['offline_commission_rate'=>6])->save();
    $url = $level==='business' ? '/api/admin/businesses/'.$this->business->id.'/booking-fees' : '/api/admin/venues/'.$this->venue->id.'/booking-fees';
    $this->actingAs($this->superadmin);
    $payload = feeScopePayload($this, $url, ['channels'=>['website'], 'website'=>0, 'scope'=>$scope, 'membership_ids'=>$scope==='selected'?[$program->id]:[]]);
    $preview = feeScopeCommit($this, $url, $payload);
    $all = $scope==='all';
    expect($preview['membership_count'])->toBe($all ? 2 : 1)
        ->and(CommissionPolicy::membershipRate($program->fresh(), 'dashboard'))->toBe(['rate'=>0.0, 'source'=>$all ? $level : 'listing'])
        ->and(CommissionPolicy::membershipRate($sibling->fresh(), 'dashboard')['rate'])->toBe($all ? 0.0 : 9.0)
        ->and(CommissionPolicy::resolve($this->listing->fresh(), 'offline')['rate'])->toBe(0.0)
        ->and(CommissionPolicy::membershipRate($program->fresh(), 'offline')['rate'])->toBe(0.0);
})->with([['business','all'],['business','selected'],['venue','all'],['venue','selected']]);

it('protects direct membership listing fees and rejects selecting a membership from another venue', function () {
    $body = ['name'=>'Junior club', 'location_id'=>$this->venue->id, 'is_draft'=>true, 'marketplace_commission_rate'=>12.75, 'website_commission_rate'=>0];
    $base = '/api/admin/subscriptions/programs';
    $program = $this->actingAs($this->superadmin)->postJson($base, $body)->assertOk()->json('data.program');
    $this->actingAs($this->owner)->putJson($base.'/'.$program['id'], $body + ['offline_commission_rate'=>0])->assertForbidden();
    $this->putJson($base.'/'.$program['id'], \Illuminate\Support\Arr::except($body,['marketplace_commission_rate','website_commission_rate']))->assertOk();
    $this->assertDatabaseHas('class_programs',['id'=>$program['id'],'marketplace_commission_rate'=>12.75,'website_commission_rate'=>0,'offline_commission_rate'=>null]);
    [$other] = feeScopeSecondVenue($this);
    $url = '/api/admin/venues/'.$other->id.'/booking-fees';
    $this->actingAs($this->superadmin);
    $this->postJson($url.'/preview', feeScopePayload($this,$url,['scope'=>'selected','membership_ids'=>[$program['id']]]))->assertUnprocessable();
});

it('enforces the business grant and direct platform exceptions on both booking channels', function () {
    config(['business_wallet.enabled' => true]);
    $grant = '/api/admin/businesses/'.$this->business->id.'/listing-payment-permission';
    $permission = '/api/admin/venues/'.$this->venue->id.'/listing-payment-permission';
    $url = '/api/admin/listings/dashboard/'.$this->listing->id;
    $off = ['full_online_disabled' => true];
    $this->actingAs($this->owner)->getJson($permission)->assertOk()->assertJsonPath('data.allowed', false);
    $this->putJson($grant, ['allowed' => true])->assertForbidden();
    $this->putJson($url, $off)->assertForbidden();
    expect($this->listing->fresh()->online_payment)->toBeTrue();

    $this->actingAs($this->superadmin)->putJson($grant, ['allowed' => true])->assertOk();
    $this->actingAs($this->owner)->getJson($permission)->assertOk()->assertJsonPath('data.allowed', true);
    $this->putJson($url, $off)->assertOk()->assertJsonPath('data.payment.full_online_disabled', true);
    $listing = $this->listing->fresh();
    foreach (['marketplace','site'] as $surface) {
        $validate = new \ReflectionMethod(\App\Services\BookingService::class, 'ownSiteMethodError');
        expect($validate->invoke(app(\App\Services\BookingService::class), $listing, ['surface'=>$surface,'payment_method'=>'online_payment']))->toHaveKey('payment_method')
            ->and($validate->invoke(app(\App\Services\BookingService::class), $listing, ['surface'=>$surface,'payment_method'=>'deposit_remaining_on_arrival']))->toBeNull();
    }
    $this->actingAs($this->superadmin)->putJson($grant, ['allowed' => false])->assertOk();
    expect($this->listing->fresh()->online_payment)->toBeTrue();
    $this->putJson($url, $off)->assertOk()->assertJsonPath('data.payment.site_online_enabled', false);
    $this->actingAs($this->owner)->putJson($url, ['full_online_disabled' => false])->assertForbidden();
    $this->putJson($url, ['payment'=>['deposit_enabled'=>false]])->assertOk();
    expect($this->listing->fresh()->online_payment)->toBeFalse();
    $this->actingAs($this->superadmin)->putJson($url, ['full_online_disabled' => false])->assertOk();
    expect($this->listing->fresh()->online_payment)->toBeTrue();
});

it('enforces the inherited fee floor and 70 percent ceiling for either deposit type on provider saves', function () {
    $this->venue->forceFill(['marketplace_commission_rate'=>7, 'website_commission_rate'=>12])->save();
    $this->listing->forceFill(['base_price'=>100, 'payment_options'=>[]])->save();
    $url = '/api/admin/listings/dashboard/'.$this->listing->id;
    $this->actingAs($this->owner);
    foreach (['' => 7, 'site_' => 12] as $prefix => $minimum) {
        $mode = $prefix.'deposit_mode';
        $amount = $prefix.'deposit_amount';
        $pct = $prefix.'online_deposit_pct';
        foreach ([$minimum - 0.01, 70.01] as $invalid) {
            $this->putJson($url, ['payment'=>[$mode=>'fixed', $amount=>$invalid]])->assertUnprocessable();
            $this->putJson($url, ['payment'=>[$mode=>'percentage', $pct=>$invalid]])->assertUnprocessable();
        }
        foreach ([$minimum, 70] as $valid) {
            $this->putJson($url, ['payment'=>[$mode=>'fixed', $amount=>$valid]])->assertOk()->assertJsonPath('success',true);
            expect(CommissionPolicy::fixedDeposit($this->listing->fresh(), $prefix ? 'site' : 'marketplace'))->toBe((float)$valid);
            $this->putJson($url, ['base_price'=>5])->assertUnprocessable();
            $this->putJson($url, ['payment'=>[$mode=>'fixed', $amount=>null]])->assertUnprocessable();
            $this->putJson($url, ['payment'=>[$mode=>'percentage', $pct=>$valid]])->assertOk()->assertJsonPath('success',true);
            expect(CommissionPolicy::fixedDeposit($this->listing->fresh(), $prefix ? 'site' : 'marketplace'))->toBe(0.0);
        }
    }
    expect(CommissionPolicy::depositMinor(1001, 7, 70, 0))->toBe(700)
        ->and(fn () => CommissionPolicy::depositMinor(10000, 71, 70, 0))->toThrow(\Illuminate\Validation\ValidationException::class);
});

it('reserves booking access for platform editors on listing updates and quick edits', function () {
    $url = '/api/admin/listings/dashboard/'.$this->listing->id;
    $this->actingAs($this->owner)->putJson($url, ['show_on_customer'=>false])->assertForbidden();
    $this->patchJson($url, ['show_on_admin'=>false])->assertForbidden();
    $this->actingAs($this->superadmin)->putJson($url, ['show_on_customer'=>false])->assertOk();
    $this->actingAs($this->owner)->putJson($url, ['base_price'=>350])->assertOk();
    expect((bool)$this->listing->fresh()->show_on_customer)->toBeFalse();
});


it('reviews collection overrides at business venue and listing levels without changing memberships', function () {
    $program=\App\Models\ClassProgram::create(['venue_id'=>$this->venue->id,'name'=>'Unchanged membership','website_commission_rate'=>9]);
    $this->actingAs($this->superadmin);
    $url='/api/admin/businesses/'.$this->business->id.'/booking-fees';
    foreach ([['scope'=>'default','rate'=>6,'listings'=>[],'venues'=>[],'source'=>'business'],['scope'=>'selected','rate'=>3,'listings'=>[],'venues'=>[$this->venue->id],'source'=>'venue'],['scope'=>'selected','rate'=>0,'listings'=>[$this->listing->id],'venues'=>[],'source'=>'listing']] as $step) {
        $revision=$this->getJson($url)->assertOk()->json('data.revision');
        $payload=['marketplace'=>null,'website'=>null,'collection'=>$step['rate'],'channels'=>['collection'],'scope'=>$step['scope'],'venue_ids'=>$step['venues'],'listing_ids'=>$step['listings'],'membership_ids'=>[],'revision'=>$revision,'reason'=>'Collection contract test'];
        $review=$this->postJson($url.'/preview',$payload)->assertOk()->json('data');
        expect($review['membership_count'])->toBe(0);
        $this->putJson($url,$payload+['confirmed'=>true,'review_token'=>$review['review_token']])->assertOk();
        expect(CommissionPolicy::resolve($this->listing->fresh(),'collection'))->toBe(['rate'=>(float)$step['rate'],'source'=>$step['source']]);
        expect((float)$program->fresh()->website_commission_rate)->toBe(9.0);
    }
    $edit = '/api/admin/listings/dashboard/'.$this->listing->id;
    $this->actingAs($this->owner)->putJson($edit, ['collection_commission_rate'=>1])->assertStatus(428);
    $path = '/api/business/agreements';
    $current = $this->getJson($path)->assertOk()->assertJsonPath('data.pending', true)->json('data.current.id');
    $this->postJson($path, [
        'policy_id'=>$current, 'subject_id'=>$this->business->id, 'user_id'=>$this->owner->id,
        'accepted'=>true, 'surface'=>'dashboard', 'locale'=>'en',
    ])->assertOk()->assertJsonPath('data.pending', false);
    $this->putJson($edit, ['collection_commission_rate'=>1])->assertForbidden();
    expect((float)$this->listing->fresh()->collection_commission_rate)->toBe(0.0);
});

it('reviews and applies membership collection overrides without changing booking collection rates', function () {
    $program=\App\Models\ClassProgram::create(['venue_id'=>$this->venue->id,'name'=>'Membership collection QA','mapped_owner_user_id'=>$this->owner->id,'currency'=>'QAR']);
    $this->actingAs($this->superadmin);
    $url='/api/admin/businesses/'.$this->business->id.'/booking-fees';
    $payload=feeScopePayload($this,$url,['channels'=>['membership_collection'],'membership_collection'=>6.5,'scope'=>'selected','membership_ids'=>[$program->id]]);
    $preview=feeScopeCommit($this,$url,$payload);
    expect($preview['membership_count'])->toBe(1)->and($preview['listing_count'])->toBe(0)
        ->and(CommissionPolicy::membershipRate($program->fresh(),'collection'))->toBe(['rate'=>6.5,'source'=>'listing'])
        ->and(CommissionPolicy::resolve($this->listing->fresh(),'collection')['rate'])->toBe(5.0)
        ->and($this->business->fresh()->membership_collection_commission_rate)->toBeNull();
});
