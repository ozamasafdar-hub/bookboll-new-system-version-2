<?php

use App\Models\{Booking, Business, BusinessMembership, Payment, ProviderMember, ClassProgram, User, Venue};
use App\Support\Capabilities;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\{Permission, Role};
use Spatie\Permission\PermissionRegistrar;



uses(RefreshDatabase::class);

beforeEach(function () {
    foreach (['super_admin','provider_admin','staff'] as $name) {
        $caps = Capabilities::roleMap()[$name];
        foreach ($caps as $cap) Permission::findOrCreate($cap,'web');
        Role::findOrCreate($name,'web')->syncPermissions($caps);
    }
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->admin = User::factory()->create(['status'=>User::ACTIVE]);
    $this->admin->assignRole('super_admin');
    $this->actingAs($this->admin);
    $this->base = '/api/admin/payments/export/payments/';
    $this->customer = User::factory()->create(['name'=>'=SUM(1,2)']);
    $this->venue = Venue::create(['name'=>'Stadium','currency_override'=>'QAR','status'=>'active']);
});

it('ties the two tenders for one booking back to their own receipts',function(){
    $booking = Booking::create(['venue_id'=>$this->venue->id,'user_id'=>$this->customer->id,'date'=>'2026-12-10',
        'start_time'=>'18:00','end_time'=>'19:00','subtotal'=>100,'total_price'=>100,'currency'=>'QAR',
        'status'=>'confirmed','payment_status'=>'fully_paid','origin'=>'bookboll_web']);
    foreach (['account_credit'=>40,'online'=>60] as $method=>$amount) {
        $p = Payment::withoutEvents(fn()=>Payment::forceCreate(['booking_id'=>$booking->id,'user_id'=>$booking->user_id,
            'type'=>'full','amount'=>$amount,'method'=>$method,'status'=>'paid','currency'=>'QAR','date'=>'2026-12-10',
            'payment_id'=>uniqid(),'financial_context'=>['operator'=>'bookboll']]));
    }
    $csv = exportRegisterFile($this,$this->base,2,['booking_id','card','credit','amount']);
    expect($csv)->toContain($booking->id.',60,0,60')->toContain($booking->id.',0,40,40');
});

it('exports a large register in independent pages without duplicating checkouts',function(){
    $rows = [];
    for ($i=0;$i<501;$i++) {
        $rows[] = ['payment_id'=>'csv-'.$i,'amount'=>15,'currency'=>'QAR','date'=>'2026-12-12',
            'method'=>'cash','status'=>'paid','type'=>'full','user_id'=>$this->customer->id];
    }
    Payment::insert($rows);
    $ticket = $this->postJson($this->base.'prepare',['scope'=>'all','expected'=>501,'format'=>'csv','columns'=>['reference','amount']])
        ->assertOk()->assertJsonPath('data.batches',2)->json('data');
    foreach ([0,0,1] as $batch) $this->postJson($this->base.'next',$ticket+compact('batch'))->assertOk()
        ->assertJsonPath('data.count',$batch ? 1:500);
    $lines = explode("\n",trim($this->postJson($this->base.'download',$ticket)->assertOk()->streamedContent()));
    expect(array_unique($lines))->toHaveCount(502);
});

function exportRegisterFile($test,$path,$count,$columns,$filters=[])
{
    $input = ['scope'=>'filtered','filters'=>$filters];
    $options = $test->postJson($path.'options',$input)->assertOk()->assertJsonPath('data.count',$count)->json('data');
    $columns ??= array_keys(array_merge(...array_values($options['groups'])));
    $ticket = $test->postJson($path.'prepare',$input+['format'=>'csv','expected'=>$count,'columns'=>$columns])->assertOk()->json('data');
    return $test->postJson($path.'download',$ticket)->assertOk()->streamedContent();
}

it('keeps the checkout total on one row and permits allocation detail separately',function(){
    $ids = [];
    foreach ([25,20] as $amount) {
        $b = Booking::create(['venue_id'=>$this->venue->id,'user_id'=>$this->customer->id,'date'=>'2026-12-10',
            'start_time'=>'18:00','end_time'=>'19:00','subtotal'=>100,'total_price'=>100,'currency'=>'QAR',
            'status'=>'confirmed','payment_status'=>'fully_paid','origin'=>'bookboll_web']);
        $p = Payment::withoutEvents(fn()=>Payment::create(['booking_id'=>$b->id,'user_id'=>$b->user_id,
            'type'=>'deposit','amount'=>$amount,'method'=>'online','status'=>'paid','currency'=>'QAR','date'=>'2026-12-10','payment_id'=>uniqid()]));
        $ids[] = $p->id;
        $p->forceFill(['charge_id'=>'ch_group','payment_intent_id'=>'pi_group'])->saveQuietly();
    }
    $csv = exportRegisterFile($this,$this->base,1,null);
    expect($csv)->toContain('ch_group')->toContain('45');
    $csv = exportRegisterFile($this,$this->base,1,['payments']);
    $exported = explode(' | ',trim(explode("\n",$csv)[1],'"'));
    expect($exported)->toEqualCanonicalizing(array_map('strval',$ids));
    $csv = exportRegisterFile($this,'/api/admin/payments/export/allocations/',2,['reference','amount']);
    expect($csv)->toContain('25')->toContain('20');
});

it('keeps one member per enrolment with attendance and a separate receipt view',function(){
    $program = ClassProgram::create(['name'=>'Club','venue_id'=>$this->venue->id,'owner_user_id'=>$this->admin->id,
        'status'=>'active','currency'=>'QAR','monthly_price'=>100,'billing_interval'=>'monthly']);
    $member = ProviderMember::create(['program_id'=>$program->id,'name'=>'Export member','currency'=>'QAR',
        'starts_on'=>today()->toDateString(),'agreed_fee'=>100,'billing_interval'=>'monthly','status'=>'active','created_by'=>$this->admin->id]);
    app(\App\Services\ProviderMemberLedger::class)->sync($member);
    foreach ([25,35] as $amount) $member->payments()->create(['charge_id'=>$member->charges()->first()->id,
        'amount'=>$amount,'paid_on'=>today()->toDateString(),'method'=>'cash','request_id'=>(string)\Illuminate\Support\Str::uuid(),'recorded_by'=>$this->admin->id]);
    $base = '/api/admin/provider-members/export/';
    $csv = exportRegisterFile($this,$base.'members/',1,null,['search'=>'Export member']);
    expect($csv)->toContain('Export member')->toContain('60')->toContain('40');
    expect(exportRegisterFile($this,$base.'collections/',2,null))->toContain('MR-');
});

it('prevents a provider from requesting internal fields, allocations or exporting after downgrade',function(){
    $user = User::factory()->create(['status'=>User::ACTIVE]);
    $user->assignRole('provider_admin');
    $business = Business::create(['name'=>'Export QA','username'=>'exportqa','owner_id'=>$user->id,'status'=>'active']);
    $business->forceFill(['plan'=>'premium'])->saveQuietly();
    BusinessMembership::create(['business_id'=>$business->id,'user_id'=>$user->id,'role'=>'provider_admin','scope'=>'all','status'=>'active','version'=>1]);
    $this->venue->forceFill(['business_id'=>$business->id,'operator_type'=>'provider','owner_user_id'=>$user->id])->saveQuietly();
    $booking = Booking::create(['venue_id'=>$this->venue->id,'user_id'=>$this->customer->id,'date'=>'2026-12-10',
        'start_time'=>'18:00','end_time'=>'19:00','subtotal'=>100,'total_price'=>100,'currency'=>'QAR',
        'status'=>'confirmed','payment_status'=>'fully_paid','origin'=>'bookboll_web']);
    $payment = Payment::withoutEvents(fn()=>Payment::create(['booking_id'=>$booking->id,'user_id'=>$booking->user_id,
        'type'=>'full','amount'=>100,'method'=>'online','status'=>'paid','currency'=>'QAR','date'=>'2026-12-10','payment_id'=>uniqid()]));
    $payment->forceFill(['charge_id'=>'ch_partial','financial_context'=>['operator'=>'provider','business_id'=>$business->id,
        'tax'=>\App\Support\CheckoutTax::line(10000,['pricing'=>'inclusive','components'=>[['name'=>'VAT','rate_bps'=>500]]])],
        'processor_adjustment'=>['state'=>'refunded','loss_minor'=>2500,'fee_loss_minor'=>175,'provider_loss_minor'=>2325]])->saveQuietly();
    foreach (['platform'=>700,'venue'=>9300] as $bucket=>$minor) {
        $payment->ownedAllocations()->create(['bucket'=>$bucket,'amount_minor'=>$minor,'currency'=>'QAR',
            'fee_rate'=>7,'basis'=>'provider_booking_quote']);
    }
    foreach ([$this->admin,$user->fresh()] as $actor) {
        $this->actingAs($actor);
        $csv = exportRegisterFile($this,$this->base,1,['amount','paid','returned','refunded','tax','tax_returned','tax_net']);
        expect(trim($csv))->toEndWith('100,75,25,25,4.76,1.19,3.57');
        expect(trim(exportRegisterFile($this,'/api/admin/payments/export/refunds/',1,['currency','amount'])))->toEndWith('QAR,25');
    }
    $data = ['scope'=>'all'];
    $this->postJson($this->base.'options',$data)->assertOk()->assertJsonMissingPath('data.groups.Wallets.treasury');
    $this->postJson($this->base.'prepare',$data+['expected'=>1,'format'=>'csv','columns'=>['net']])->assertForbidden();
    $this->postJson('/api/admin/payments/export/allocations/options',$data)->assertForbidden();
    $business->forceFill(['plan'=>'free'])->saveQuietly();
    foreach ([$this->base,'/api/admin/provider-members/export/members/'] as $base) {
        $this->postJson($base.'options',$data)->assertStatus(402);
    }
});
