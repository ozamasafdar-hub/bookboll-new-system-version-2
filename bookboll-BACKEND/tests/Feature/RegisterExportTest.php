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

function exportRegisterFile($test,$path,$count,$columns,$filters=[])
{
    $input = ['scope'=>'filtered','filters'=>$filters];
    $options = $test->postJson($path.'options',$input)->assertOk()->assertJsonPath('data.count',$count)->json('data');
    $columns ??= array_keys(array_merge(...array_values($options['groups'])));
    $ticket = $test->postJson($path.'prepare',$input+['format'=>'csv','expected'=>$count,'columns'=>$columns])->assertOk()->json('data');
    return $test->postJson($path.'download',$ticket)->assertOk()->streamedContent();
}

it('keeps the checkout total on one row and permits allocation detail separately',function(){
    foreach ([25,20] as $amount) {
        $b = Booking::create(['venue_id'=>$this->venue->id,'user_id'=>$this->customer->id,'date'=>'2026-12-10',
            'start_time'=>'18:00','end_time'=>'19:00','subtotal'=>100,'total_price'=>100,'currency'=>'QAR',
            'status'=>'confirmed','payment_status'=>'fully_paid','origin'=>'bookboll_web']);
        $p = Payment::withoutEvents(fn()=>Payment::create(['booking_id'=>$b->id,'user_id'=>$b->user_id,
            'type'=>'deposit','amount'=>$amount,'method'=>'online','status'=>'paid','currency'=>'QAR','date'=>'2026-12-10','payment_id'=>uniqid()]));
        $p->forceFill(['charge_id'=>'ch_group','payment_intent_id'=>'pi_group'])->saveQuietly();
    }
    $csv = exportRegisterFile($this,$this->base,1,null);
    expect($csv)->toContain('ch_group')->toContain('45');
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
    $this->actingAs($user->fresh());
    $data = ['scope'=>'all'];
    $this->postJson($this->base.'options',$data)->assertOk()->assertJsonMissingPath('data.groups.Wallets.treasury');
    $this->postJson($this->base.'prepare',$data+['expected'=>1,'format'=>'csv','columns'=>['net']])->assertForbidden();
    $this->postJson('/api/admin/payments/export/allocations/options',$data)->assertForbidden();
    $business->forceFill(['plan'=>'free'])->saveQuietly();
    foreach ([$this->base,'/api/admin/provider-members/export/members/'] as $base) {
        $this->postJson($base.'options',$data)->assertStatus(402);
    }
});
