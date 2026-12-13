<?php

use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\User;
use App\Services\BusinessWalletLedger;
use App\Services\ProviderPayoutSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);
beforeEach(function () {
    config(['business_wallet.enabled'=>true,'preview.workspace'=>false,'preview.enabled'=>false]);
    foreach (['provider_admin','super_admin','admin'] as $role) Role::findOrCreate($role, 'web');
    $this->owner = User::factory()->create(['status'=>'active'])->assignRole('provider_admin');
    $this->admin = User::factory()->create(['status'=>'active'])->assignRole('super_admin');
    $this->business = Business::create(['name'=>'Schedule QA','username'=>'schedule-qa','owner_id'=>$this->owner->id,'status'=>'active']);
    $this->wallet = BusinessWallet::create(['business_id'=>$this->business->id,'currency'=>'AUD','timezone'=>'Asia/Qatar',
        'bank_details'=>['country'=>'AU','account'=>'12345678'],'auto_payout'=>true]);
    $this->ledger = app(BusinessWalletLedger::class);
    $this->at = function (string $date) {
        $this->travelTo(CarbonImmutable::parse($date,$this->wallet->timezone)->setTimezone(config('app.timezone')));
    };
    $this->postEntry = function (string $key, int $amount, string $date) {
        $this->ledger->entry($this->wallet,$key,$amount>0?'online_payment':'refund',$amount,
            CarbonImmutable::parse($date,$this->wallet->timezone),['stripe_settlement_required'=>false]);
    };
    DB::table('provider_payout_schedules')->where('business_id',0)->update(['effective_month'=>'2027-01']);
});

it('closes the old month once and schedules two approval requests without sending money',function () {
    $w=$this->wallet;
    ($this->at)('2027-01-01');
    ($this->postEntry)('dec',5000,'2026-12-31 23:59:59');
    $old=$this->ledger->requestDue($w);
    expect($old->period_label)->toBe('1–31 Dec 2026');
    ($this->postEntry)('first',2000,'2027-01-15 23:59:59');
    ($this->postEntry)('second',3000,'2027-01-16 00:00:00');
    ($this->at)('2027-01-15 23:59:59');
    expect($this->ledger->requestDue($w))->toBeNull();
    ($this->at)('2027-01-16 00:00:00');
    $this->artisan('business-wallets:month-end')->assertSuccessful();
    $this->artisan('business-wallets:month-end')->assertSuccessful();
    $first=$w->payouts()->where('cycle','2027-01')->sole();
    expect($first->amount_minor)->toBe(2000)->and($first->period_label)->toBe('1–15 Jan 2027');
    ($this->at)('2027-02-01');
    $last=$this->ledger->requestDue($w);
    expect($last->period_label)->toBe('16–31 Jan 2027')->and($last->amount_minor)->toBe(3000)
        ->and($last->statement_snapshot['total'])->toBe(3000)
        ->and(array_column($last->statement_snapshot['rows'],'amount'))->toBe([3000])
        ->and($last->statement_snapshot['adjustments']['Other pending payouts'])->toBe(-7000)
        ->and($w->payouts()->where('status','pending')->count())->toBe(3)
        ->and($w->entries()->where('type','payout')->count())->toBe(0)
        ->and($last->wiseTransfer)->toBeNull()
        ->and($this->ledger->balances($w)['available_minor'])->toBe(0);
    $this->actingAs($this->admin)->getJson('/api/admin/business-wallets/'.$w->id.'/report?payout_id='.$last->id)
        ->assertOk()->assertJsonPath('data.total',3000);
});

it('pauses all new requests without releasing existing reservations or overriding bank settings',function () {
    ($this->at)('2027-01-16');
    ($this->postEntry)('first',4000,'2027-01-14');
    $first=$this->ledger->requestDue($this->wallet);
    $url='/api/admin/business-wallets/schedule';
    $rules=['business_id'=>0,'frequency'=>'twice_monthly','paused'=>true,'effective_month'=>'2027-02','minimum_minor'=>0];
    $this->actingAs($this->admin)->putJson($url,$rules)->assertOk();
    $this->getJson($url.'?business_id='.$this->business->id)->assertOk()->assertJsonPath('data.platform_paused',true);
    ($this->at)('2027-02-01');
    ($this->postEntry)('second',6000,'2027-01-31');
    expect($this->ledger->requestDue($this->wallet))->toBeNull()->and($first->fresh()->status)->toBe('pending');
    $this->wallet->update(['auto_payout'=>false]);
    $rules['paused']=false;
    $rules['effective_month']='2027-03';
    $this->putJson($url,$rules)->assertOk();
    expect($this->ledger->requestDue($this->wallet))->toBeNull();
    $this->wallet->update(['auto_payout'=>true]);
    expect($this->ledger->requestDue($this->wallet)->amount_minor)->toBe(6000);
});

it('keeps undated legacy requests closed even after cancellation',function () {
    ($this->at)('2027-01-01');
    ($this->postEntry)('prior',5000,'2026-12-15');
    $old=$this->wallet->payouts()->create(['cycle'=>'2026-12','amount_minor'=>5000,
        'status'=>'cancelled','bank_snapshot'=>$this->wallet->bank_details]);
    expect($old->period_label)->toBe('1–31 Dec 2026')->and($this->ledger->requestDue($this->wallet))->toBeNull();
    ($this->at)('2027-01-16');
    expect($this->ledger->requestDue($this->wallet)->amount_minor)->toBe(5000);
});

it('uses local calendar boundaries over short months and leap years',function ($now,$start,$end,$next) {
    $this->wallet->update(['timezone'=>'America/New_York']);
    $s=app(ProviderPayoutSchedule::class)->periods($this->wallet,CarbonImmutable::parse($now,'UTC'));
    expect([$s['closed_start'],$s['closed_end'],$s['request_date']])->toBe([$start,$end,$next]);
})->with([
    ['2027-02-16 04:59:59','2027-01-16','2027-01-31','2027-02-16'],
    ['2027-02-16 05:00:00','2027-02-01','2027-02-15','2027-03-01'],
    ['2027-03-16 03:59:59','2027-02-16','2027-02-28','2027-03-16'],
    ['2027-03-16 04:00:00','2027-03-01','2027-03-15','2027-04-01'],
    ['2027-03-01 07:00:00','2027-02-16','2027-02-28','2027-03-16'],
    ['2028-03-01 07:00:00','2028-02-16','2028-02-29','2028-03-16'],
    ['2028-01-01 07:00:00','2027-12-16','2027-12-31','2028-01-16'],
]);

it('carries small amounts and holds forward and nets late refunds before reserving',function () {
    DB::table('provider_payout_schedules')->update(['minimum_minor'=>5000]);
    ($this->at)('2027-01-16');
    ($this->postEntry)('sale',4000,'2027-01-14');
    ($this->postEntry)('held',2500,'2027-01-23');
    expect($this->ledger->requestDue($this->wallet))->toBeNull();
    ($this->at)('2027-02-02');
    ($this->postEntry)('refund',-900,'2027-02-01');
    $p=$this->ledger->requestDue($this->wallet);
    expect($p->amount_minor)->toBe(5600)->and($p->statement_snapshot['total'])->toBe(5600);
});

it('does not reserve a late transfer twice and leaves replacement periods unchanged',function () {
    $w=$this->wallet;
    ($this->at)('2027-01-16');
    ($this->postEntry)('sale',4000,'2027-01-14');
    $p=$this->ledger->requestDue($w);
    $p->update(['status'=>'cancelled']);
    expect($this->ledger->requestDue($w))->toBeNull();
    ($this->postEntry)('more',2000,'2027-01-20');
    ($this->at)('2027-02-02');
    $replacement=$this->ledger->replacement($p);
    expect($replacement->period_label)->toBe('1–15 Jan 2027')->and($replacement->amount_minor)->toBe(4000);
    $this->ledger->markPaid($replacement,$this->admin->id,'Test only',null);
    expect($this->ledger->requestDue($w)->amount_minor)->toBe(2000);
});

it('restricts settings to super admins, honors pause immediately and applies overrides from next month',function () {
    ($this->at)('2027-01-16');
    ($this->postEntry)('sale',4000,'2027-01-14');
    $url='/api/admin/business-wallets/schedule';
    $input=['business_id'=>$this->business->id,'frequency'=>'monthly','paused'=>true,'effective_month'=>'2027-02','minimum_minor'=>100];
    $admin=User::factory()->create(['status'=>'active'])->assignRole('admin');
    foreach ([$this->owner,$admin] as $actor) $this->actingAs($actor)->putJson($url,$input)->assertForbidden();
    $this->actingAs($this->admin)->putJson($url,$input)->assertOk()->assertJsonPath('data.current.frequency','twice_monthly')
        ->assertJsonPath('data.next.frequency','monthly');
    expect($this->ledger->requestDue($this->wallet))->toBeNull();
    $input['paused']=false;
    $this->putJson($url,$input)->assertOk();
    expect($this->ledger->requestDue($this->wallet)->amount_minor)->toBe(4000);
    ($this->at)('2027-02-16');
    ($this->postEntry)('second',3000,'2027-02-08');
    expect($this->ledger->requestDue($this->wallet))->toBeNull();
    $this->putJson($url,$input)->assertConflict();
    $input['effective_month']='2027-03';
    $input['frequency']='inherit';
    $this->putJson($url,$input)->assertOk()->assertJsonPath('data.next.frequency','twice_monthly');
    ($this->at)('2027-03-01');
    expect($this->ledger->requestDue($this->wallet)->period_label)->toBe('1–28 Feb 2027');
});
