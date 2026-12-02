<?php

use App\Models\{Booking, Business, BusinessMembership, Payment, ProviderWallet, User, Venue};
use App\Services\BusinessWalletLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Http};
use Nnjeim\World\Models\Country;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['preview.enabled'=>false, 'preview.workspace'=>true]);
    Http::preventStrayRequests();
    Http::fake([]);
    foreach (['super_admin','admin','provider_admin','facility_admin','provider_viewer','platform_staff','customer'] as $role) Role::findOrCreate($role,'web');
    $this->owner=User::factory()->create(['status'=>'active']);
    $this->owner->assignRole('provider_admin');
    $this->business=Business::create(['name'=>'Wallet security QA','username'=>'security-'.uniqid(),'owner_id'=>$this->owner->id,'status'=>'active']);
    $this->membership=BusinessMembership::create(['business_id'=>$this->business->id,'user_id'=>$this->owner->id,'role'=>'owner','status'=>'active','scope'=>'all']);
    $this->wallet=app(BusinessWalletLedger::class)->wallet($this->business->id,'AUD');
    $this->payout=$this->wallet->payouts()->create(['cycle'=>'2026-11','amount_minor'=>100,'bank_snapshot'=>[]]);
    $this->legacy=ProviderWallet::create(['owner_user_id'=>(string)$this->owner->id,'currency'=>'AUD','purpose'=>'bookings','available_balance'=>100,
        'payout_account_number'=>'123456789']);
});

it('blocks provider access to unscoped legacy wallet administration', function ($role) {
    $this->owner->syncRoles([$role]);
    $this->owner->forceFill(['custom_permissions'=>['grant'=>['view_wallet','manage_payouts','approve_payouts','approve_withdrawals'],'revoke'=>[]]])->save();
    $this->actingAs($this->owner);
    $this->getJson('/api/admin/wallet-payouts/dashboard')->assertForbidden();
    $this->postJson('/api/admin/wallet-payouts/delta',['wallet_id'=>$this->legacy->id,'available'=>100000])->assertForbidden();
    expect((float)$this->legacy->fresh()->available_balance)->toBe(100.0);
})->with(['provider_admin','facility_admin','provider_viewer','platform_staff']);

it('does not treat view-only platform staff as legacy wallet administrators', function () {
    $actor=User::factory()->create(['status'=>'active','custom_permissions'=>['grant'=>['view_wallet'],'revoke'=>[]]]);
    $actor->assignRole('platform_staff');
    $this->actingAs($actor)->getJson('/api/admin/wallet-payouts/dashboard')->assertForbidden();
    $this->postJson('/api/admin/wallet-payouts/delta',['wallet_id'=>$this->legacy->id,'available'=>100000])->assertForbidden();
});

it('denies inactive accounts even when a token still authenticates', function ($role) {
    $actor=$role==='provider_admin' ? $this->owner : User::factory()->create(['status'=>'active']);
    $actor->syncRoles([$role]);
    $actor->forceFill(['status'=>'inactive'])->save();
    $this->actingAs($actor)->getJson('/api/admin/business-wallets')->assertForbidden();
    $this->getJson('/api/admin/business-wallets/'.$this->wallet->id.'/entries')->assertForbidden();
    $this->getJson('/api/admin/wallet-payouts/dashboard')->assertForbidden();
})->with(['provider_admin','super_admin']);

it('does not revive revoked staff membership through a legacy owner link', function () {
    $staff=User::factory()->create(['status'=>'active','owner_user_id'=>$this->owner->id]);
    $staff->assignRole('facility_admin');
    BusinessMembership::create(['business_id'=>$this->business->id,'user_id'=>$staff->id,'role'=>'facility_admin','status'=>'revoked','scope'=>'all']);
    $this->actingAs($staff)->getJson('/api/admin/business-wallets')->assertForbidden();
    $this->getJson('/api/admin/business-wallets/'.$this->wallet->id.'/entries')->assertForbidden();
});

it('keeps legitimate owner reads and platform legacy administration available', function () {
    $this->actingAs($this->owner)->getJson('/api/admin/business-wallets')->assertOk();
    $this->getJson('/api/admin/business-wallets/'.$this->wallet->id.'/entries')->assertOk();
    $admin=User::factory()->create(['status'=>'active']); $admin->assignRole('super_admin');
    $this->actingAs($admin)->getJson('/api/admin/wallet-payouts/dashboard')->assertOk();
});

it('allows a current platform administrator with a historical revoked business membership', function () {
    $admin=User::factory()->create(['status'=>'active']); $admin->assignRole('super_admin');
    BusinessMembership::create(['business_id'=>$this->business->id,'user_id'=>$admin->id,'role'=>'staff','status'=>'revoked','scope'=>'all']);
    $this->actingAs($admin)->getJson('/api/admin/business-wallets')->assertOk();
    $this->getJson('/api/admin/wallet-payouts/dashboard')->assertOk();
});

it('blocks every legacy wallet route for a provider regardless of submitted identifiers', function ($method,$suffix) {
    $this->actingAs($this->owner)->json($method,'/api/admin/wallet-payouts/'.$suffix,
        ['wallet_id'=>$this->legacy->id,'owner_user_id'=>(string)$this->owner->id,'available'=>100000,'amount'=>100000])->assertForbidden();
    expect((float)$this->legacy->fresh()->available_balance)->toBe(100.0);
})->with([
    ['GET','wallets'],['GET','owners/1/review'],['GET','withdrawals'],['GET','transactions'],
    ['POST','wallets'],['PUT','wallets/1'],['DELETE','wallets/1'],['POST','wallets/apply-method'],
    ['POST','kyc/1/approve'],['POST','kyc/1/reject'],['POST','withdrawals'],['POST','withdrawals/paid-record'],
    ['POST','withdrawals/1/approve'],['POST','withdrawals/1/mark-paid'],['POST','withdrawals/1/reject'],
    ['POST','withdrawals/1/cancel'],['POST','delta'],['POST','transactions'],['PUT','transactions/1'],
]);

it('denies cross-business wallet records bank changes and payout documents', function ($method,$target) {
    $other=User::factory()->create(['status'=>'active']); $other->assignRole('provider_admin');
    Business::create(['name'=>'Other QA business','username'=>'other-'.uniqid(),'owner_id'=>$other->id,'status'=>'active']);
    $path=str_replace(['{wallet}','{business}','{payout}'],[$this->wallet->id,$this->business->id,$this->payout->id],$target);
    $this->actingAs($other)->json($method,'/api/admin/'.$path,['confirmed'=>true,'amount_minor'=>100000,'status'=>'paid'])->assertForbidden();
    expect($this->payout->fresh()->status)->toBe('pending');
})->with([
    ['GET','business-wallets/{wallet}/entries'],['PUT','business-wallets/{wallet}/bank'],
    ['PUT','business-wallet-banks/{business}'],['GET','business-payouts/{payout}'],
    ['GET','business-payouts/{payout}/receipt'],['GET','business-payouts/{payout}/wise'],
    ['POST','business-payouts/{payout}/paid'],['POST','business-payouts/{payout}/cancel'],
    ['POST','business-payouts/{payout}/replacement'],['POST','business-payouts/{payout}/wise/quote'],
    ['POST','business-payouts/{payout}/wise/submit'],['POST','business-payouts/{payout}/wise/refresh'],
    ['POST','business-payouts/{payout}/wise/cancel'],['POST','business-payouts/{payout}/wise/evidence'],
    ['POST','business-payouts/{payout}/wise/sandbox-test'],
]);

it('does not let providers approve their own payout through forged amounts or permissions', function ($action) {
    $this->owner->forceFill(['custom_permissions'=>['grant'=>['approve_payouts','platform_admin'],'revoke'=>[]]])->save();
    $this->actingAs($this->owner)->postJson('/api/admin/business-payouts/'.$this->payout->id.'/'.$action,
        ['confirmed'=>true,'fingerprint'=>str_repeat('a',64),'amount_minor'=>100000,'notes'=>'Attacker controlled amount','status'=>'paid','sandbox_only'=>true])->assertForbidden();
    expect($this->payout->fresh()->status)->toBe('pending')->and($this->payout->fresh()->amount_minor)->toBe(100);
    Http::assertNothingSent();
})->with(['paid','cancel','replacement','wise/quote','wise/submit','wise/cancel','wise/sandbox-test']);

it('keeps wallet filters tenant scoped and rejects malformed query inputs', function () {
    $ledger=app(BusinessWalletLedger::class);
    $ledger->entry($this->wallet,'security-own-entry','opening',100,now());
    $this->actingAs($this->owner);
    $url='/api/admin/business-wallets/'.$this->wallet->id.'/entries';
    $this->getJson($url.'?'.http_build_query(['statement'=>1,'search'=>"%' OR 1=1 --"]))->assertOk()->assertJsonPath('data.entries.total',0);
    $this->getJson($url.'?'.http_build_query(['statement'=>1,'search'=>['invalid']]))->assertUnprocessable();
    $this->getJson($url.'?'.http_build_query(['page'=>-1]))->assertUnprocessable();
    $this->getJson($url.'?'.http_build_query(['from'=>'2026-12-02','to'=>'2026-12-01']))->assertUnprocessable();
});

it('rejects inactive accounts on payment routes that affect the wallet', function ($method, $path) {
    $admin=User::factory()->create(['status'=>'inactive']); $admin->assignRole('super_admin');
    $this->actingAs($admin)->json($method,'/api/admin/'.$path,[])->assertForbidden();
    Http::assertNothingSent();
})->with([
    ['GET','payments/dashboard'], ['GET','payments/1/details'], ['GET','payments/1/refund-preview'],
    ['POST','payments/1/refund'], ['POST','payments/1/refund-refresh'], ['POST','payments/1/mark-received'],
]);

it('rejects revoked staff on payment routes instead of using a stale owner link', function () {
    $staff=User::factory()->create(['status'=>'active','owner_user_id'=>$this->owner->id]);
    $staff->assignRole('facility_admin');
    BusinessMembership::create(['business_id'=>$this->business->id,'user_id'=>$staff->id,'role'=>'facility_admin','status'=>'revoked','scope'=>'all']);
    $this->actingAs($staff)->getJson('/api/admin/payments/dashboard')->assertForbidden();
    $this->postJson('/api/admin/payments/1/mark-received',[])->assertForbidden();
});

it('rechecks bank ownership after obtaining the business lock', function ($target, $change) {
    Country::create(['name'=>'Australia','iso2'=>'AU','iso3'=>'AUS','phone_code'=>'61','region'=>'Oceania','subregion'=>'Australia','status'=>1]);
    $bank=['country'=>'AU','bank_name'=>'QA Bank','holder'=>'QA Owner','account'=>'12345678','routing'=>'062000'];
    $changed=false;
    DB::listen(function ($query) use (&$changed, $change) {
        if (!$changed && str_contains($query->sql, 'from `businesses`') && str_contains($query->sql, 'for update')) {
            $changed=true;
            // Deterministically simulate a revocation completed while waiting for this lock.
            if ($change==='membership') $this->membership->update(['status'=>'revoked']);
            else User::whereKey($this->owner->id)->update(['status'=>'inactive']);
        }
    });
    $url=$target==='wallet' ? 'business-wallets/'.$this->wallet->id.'/bank' : 'business-wallet-banks/'.$this->business->id;
    $this->actingAs($this->owner)->putJson('/api/admin/'.$url,['bank'=>$bank,'confirmed'=>true,'auto_payout'=>true])->assertForbidden();
    expect($changed)->toBeTrue()->and($this->wallet->fresh()->bank_details)->toBeNull()
        ->and($this->business->fresh()->wallet_bank_profile)->toBeNull();
})->with([['wallet','membership'],['wallet','account'],['business','membership'],['business','account']]);

it('normalizes a valid hyphenated Australian BSB before storing payout details', function () {
    Country::create(['name'=>'Australia','iso2'=>'AU','iso3'=>'AUS','phone_code'=>'61','region'=>'Oceania','subregion'=>'Australia','status'=>1]);
    $bank=['country'=>'AU','bank_name'=>'QA Bank','holder'=>'QA Owner','account'=>'12345678','routing'=>'062-000'];
    $this->actingAs($this->owner)->putJson('/api/admin/business-wallets/'.$this->wallet->id.'/bank',
        ['bank'=>$bank,'confirmed'=>true,'auto_payout'=>true])->assertOk();
    expect($this->wallet->fresh()->bank_details['routing'])->toBe('062000')
        ->and($this->business->fresh()->wallet_bank_profile['bank']['routing'])->toBe('062000');
});

it('never moves a hold release date when ledger metadata changes', function ($days) {
    $ledger=app(BusinessWalletLedger::class);
    $release=now()->addDays($days)->startOfSecond();
    $entry=$ledger->entry($this->wallet,'fixed-release-'.$days,'online_payment',10000,$release);
    $before=$ledger->balances($this->wallet);
    $entry->update(['metadata'=>['verified'=>true],'description'=>'Evidence attached']);
    expect($entry->fresh()->available_at->equalTo($release))->toBeTrue()
        ->and($ledger->balances($this->wallet))->toBe($before);
})->with([-10,14]);

function securityOfflineReceipt($owner, $business, array $overrides = []): Payment {
    $venue=Venue::forceCreate(['name'=>'Security QA venue','status'=>'active','operator_type'=>'provider',
        'business_id'=>$business->id,'owner_user_id'=>$owner->id,'currency_override'=>'QAR']);
    $context=['version'=>1,'operator'=>'provider','business_id'=>$business->id,'channel'=>'marketplace',
        'currency'=>'QAR','total_minor'=>10000,'fee_minor'=>0,'fee_rate'=>0,'payment_method'=>'cash_on_arrival'];
    $booking=Booking::withoutEvents(fn()=>Booking::forceCreate(['user_id'=>$owner->id,'venue_id'=>$venue->id,
        'date'=>now()->addDay()->toDateString(),'start_time'=>'10:00','end_time'=>'11:00','total_price'=>100,
        'subtotal'=>100,'currency'=>'QAR','status'=>'confirmed','payment_status'=>'pending','payment_method'=>'cash_on_arrival','financial_context'=>$context]));
    return Payment::withoutEvents(fn()=>Payment::forceCreate($overrides+['booking_id'=>$booking->id,'user_id'=>$owner->id,
        'payment_id'=>'SECURITY-'.uniqid(),'amount'=>100,'currency'=>'QAR','type'=>'full','method'=>'cash','status'=>'pending',
        'recipient'=>'@'.$business->username,'date'=>now(),'financial_context'=>$context]));
}

it('blocks cross-business collection through old payment endpoints', function ($action) {
    $payment=securityOfflineReceipt($this->owner,$this->business);
    $other=User::factory()->create(['status'=>'active']); $other->assignRole('provider_admin');
    Business::create(['name'=>'Other collector','username'=>'collector-'.uniqid(),'owner_id'=>$other->id,'status'=>'active']);
    $path=$action==='mark-received' ? 'payments/'.$payment->id.'/mark-received' : 'payments/'.$action;
    $response=$this->actingAs($other)->postJson('/api/admin/'.$path,['booking_id'=>$payment->booking_id,
        'method'=>'cash','payment_status'=>'paid_cash','payment_method'=>'cash','total_amount'=>100]);
    expect(in_array($response->status(),[403,404],true))->toBeTrue();
    expect($payment->fresh()->status)->toBe('pending')->and($this->wallet->entries()->count())->toBe(0);
})->with(['mark-received','mark-booking-paid','confirm']);

it('refuses fabricated online receipts through the old collection routes', function ($action) {
    $payment=securityOfflineReceipt($this->owner,$this->business);
    $path=$action==='mark-received' ? 'payments/'.$payment->id.'/mark-received' : 'payments/mark-booking-paid';
    $this->actingAs($this->owner)->postJson('/api/admin/'.$path,['booking_id'=>$payment->booking_id,
        'method'=>'online','payment_status'=>'online_payment'])->assertUnprocessable();
    expect($payment->fresh()->status)->toBe('pending')->and($this->wallet->entries()->count())->toBe(0);
})->with(['mark-received','mark-booking-paid']);

it('keeps legitimate offline collection working with the collector recorded', function ($action) {
    $payment=securityOfflineReceipt($this->owner,$this->business);
    $path=$action==='mark-received' ? 'payments/'.$payment->id.'/mark-received' : 'payments/'.$action;
    $body=['booking_id'=>$payment->booking_id,'method'=>'cash','payment_status'=>'paid_cash','payment_method'=>'cash','total_amount'=>100];
    $this->actingAs($this->owner)->postJson('/api/admin/'.$path,$body)->assertOk()->assertJsonPath('success',true);
    expect($payment->fresh()->status)->toBe('paid')->and($payment->fresh()->marked_paid_by)->toBe($this->owner->id)
        ->and($payment->fresh()->method)->toBe('cash')->and($this->wallet->entries()->count())->toBe(0);
    $this->postJson('/api/admin/'.$path,$body)->assertStatus($action==='mark-received'?422:409);
})->with(['mark-received','mark-booking-paid','confirm']);

it('blocks cancelled online and underpaid receipts through legacy collection', function ($case) {
    $payment=securityOfflineReceipt($this->owner,$this->business,$case==='online'?['method'=>'online']:[]);
    if ($case==='cancelled') $payment->booking->update(['status'=>'cancelled']);
    $this->actingAs($this->owner)->postJson('/api/admin/payments/confirm',['booking_id'=>$payment->booking_id,
        'payment_method'=>'cash','total_amount'=>$case==='underpaid'?0:100])->assertUnprocessable();
    expect($payment->fresh()->status)->toBe('pending')->and($this->wallet->entries()->count())->toBe(0);
})->with(['cancelled','online','underpaid']);
