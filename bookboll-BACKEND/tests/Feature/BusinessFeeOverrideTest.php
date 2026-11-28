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
    $payload = ['marketplace'=>0,'website'=>7.25,'revision'=>$initial['revision'],'reason'=>'Agreed custom business fees'];
    $this->putJson($url,$payload)->assertOk();
    expect(CommissionPolicy::effectiveRatePct($this->listing,'marketplace'))->toBe(0.0)
        ->and(CommissionPolicy::effectiveRatePct($this->listing,'site'))->toBe(7.25);
    expect(AuditLog::where('action','business.fees_changed')->count())->toBe(1);
    $this->putJson($url,$payload)->assertConflict();
    $revision=$this->getJson($url)->json('data.revision');
    foreach ([-1,101,1.234] as $bad) $this->putJson($url,array_merge($payload,['website'=>$bad,'revision'=>$revision]))->assertUnprocessable();
    $this->putJson($url,array_merge($payload,['marketplace'=>null,'website'=>null,'revision'=>$revision]))->assertOk();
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
    expect($deposit['fee_minor'])->toBe(10000)->and($deposit['fee_type'])->toBe('fixed_deposit')
        ->and($deposit['merchant_share_minor'])->toBe(25000)->and($deposit['rate_source'])->toBe('listing');
    expect(CommissionPolicy::quote($this->listing,'marketplace',35000,'QAR','online')['fee_minor'])->toBe(6038);
    expect(CommissionPolicy::quote($this->listing,'site',35000,'QAR','deposit')['fee_minor'])->toBe(0);
    $this->listing->forceFill(['commission_rate'=>null,'website_commission_rate'=>null])->save();
    expect(CommissionPolicy::resolve($this->listing,'site'))->toBe(['rate'=>8.25,'source'=>'business']);
    expect(CommissionPolicy::quote($this->listing,'marketplace',5000,'QAR','deposit')['fee_minor'])->toBe(5000);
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
    foreach ([['commission_rate'=>0],['website_commission_rate'=>0],['payment'=>['deposit_amount'=>0]],['payment'=>['site_deposit_amount'=>0]],['payment'=>['site_deposit_amount'=>99]]] as $payload) $this->putJson($url,$payload)->assertForbidden();
    $legacy = new \Illuminate\Http\Request(['payment_options'=>['deposit'=>['amount'=>0]]]);
    $legacy->setUserResolver(fn () => $this->owner);
    expect(fn () => \App\Support\ListingFeeControl::prepare($legacy,$legacy->all(),$this->listing,'payment_options'))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
});

it('saves independent website fixed deposits and restores percentage fees when cleared', function ($owned) {
    if ($owned) $this->venue->forceFill(['business_id'=>null,'owner_user_id'=>null,'operator_type'=>'bookboll'])->save();
    $url='/api/admin/listings/dashboard/'.$this->listing->id;
    $this->actingAs($this->superadmin)->putJson($url,['payment'=>['site_deposit_amount'=>60]])->assertOk();
    $this->getJson($url)->assertOk()->assertJsonPath('data.payment.site_deposit_amount',60);
    $listing=$this->listing->fresh();
    expect(CommissionPolicy::fixedDeposit($listing))->toBe(100.0);
    expect(CommissionPolicy::quote($listing,'site',35000,'QAR','deposit')['fee_minor'])->toBe(6000);
    expect(CommissionPolicy::quote($listing,'site',35000,'QAR','online')['fee_minor'])->toBe(3500);
    expect(CommissionPolicy::quote($listing,'site',4000,'QAR','deposit')['fee_minor'])->toBe(4000);
    $this->putJson($url,['payment'=>['site_deposit_enabled'=>true]])->assertOk();
    expect(CommissionPolicy::fixedDeposit($this->listing->fresh(),'site'))->toBe(60.0);
    foreach ([-1,1.234,100000000] as $amount) $this->putJson($url,['payment'=>['site_deposit_amount'=>$amount]])->assertUnprocessable();
    $this->putJson($url,['payment'=>['site_deposit_amount'=>0]])->assertOk();
    expect(CommissionPolicy::quote($this->listing->fresh(),'site',35000,'QAR','deposit')['fee_minor'])->toBe(3500);
})->with([false,true]);
