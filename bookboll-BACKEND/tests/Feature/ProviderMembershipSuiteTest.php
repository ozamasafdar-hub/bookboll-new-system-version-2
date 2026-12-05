<?php
use App\Models\{User,Business,BusinessMembership,Venue,ClassProgram,ProviderMember,ProviderMemberPlan,ProviderMemberClass};
use App\Services\ProviderMemberLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
uses(RefreshDatabase::class);
beforeEach(function(){
    foreach(['super_admin','provider_admin','provider_viewer'] as $r)Role::findOrCreate($r,'web');
    $this->owner=User::factory()->create(['status'=>'active']);$this->owner->assignRole('provider_admin');
    $this->business=Business::create(['name'=>'Suite QA','username'=>'suite-qa','owner_id'=>$this->owner->id,'plan'=>'free']);
    $this->venue=Venue::create(['name'=>'Suite venue','business_id'=>$this->business->id,'owner_user_id'=>$this->owner->id,'timezone_override'=>'Asia/Qatar','status'=>'active']);
    $this->program=ClassProgram::create(['name'=>'Suite academy','venue_id'=>$this->venue->id,'owner_user_id'=>(string)$this->owner->id,'mapped_owner_user_id'=>$this->owner->id,'currency'=>'QAR','status'=>'active']);
    $this->actingAs($this->owner)->withHeader('from','admin-web');
    $this->travelTo(\Carbon\Carbon::parse('2026-01-31 12:00:00','Asia/Qatar'));
});
function suiteMember($t,array $extra=[]){return ProviderMember::create(array_merge(['program_id'=>$t->program->id,'name'=>'Monthly member','starts_on'=>'2026-01-31','status'=>'active','billing_interval'=>'monthly','agreed_fee'=>100,'currency'=>'QAR','created_by'=>$t->owner->id],$extra));}
function suitePlan($t,array $extra=[]){return ProviderMemberPlan::create(array_merge(['program_id'=>$t->program->id,'name'=>'Monthly access','interval'=>'monthly','amount'=>100,'currency'=>'QAR','active'=>true,'created_by'=>$t->owner->id],$extra));}
function suiteClass($t,array $extra=[]){return ProviderMemberClass::create(array_merge(['program_id'=>$t->program->id,'name'=>'Saturday class','starts_on'=>'2026-01-01','starts_at'=>'17:00','ends_at'=>'18:00','weekdays'=>[6],'active'=>true,'created_by'=>$t->owner->id],$extra));}
it('accrues monthly periods without month-end drift and preserves each month when paying',function(){
    $m=suiteMember($this);$ledger=app(ProviderMemberLedger::class);$ledger->sync($m);$ledger->sync($m);expect($m->charges()->count())->toBe(1);
    $charge=$m->charges()->first();$receipt=['request_id'=>(string)Str::uuid(),'charge_id'=>$charge->id,'amount'=>100,'method'=>'cash','paid_on'=>'2026-01-31'];
    $this->postJson('/api/admin/provider-members/'.$m->id.'/payments',$receipt)->assertOk();$this->postJson('/api/admin/provider-members/'.$m->id.'/payments',$receipt)->assertOk();
    $this->travelTo(\Carbon\Carbon::parse('2026-03-31 12:00:00'));
    $response=$this->getJson('/api/admin/provider-members/'.$m->id)->assertOk()->assertJsonPath('data.member.balance',200)->assertJsonPath('data.member.received',100)->assertJsonPath('data.member.next_due_on','2026-04-30');
    expect(array_column($response->json('data.member.charges'),'period_start'))->toBe(['2026-01-31','2026-02-28','2026-03-31']);
    $this->getJson('/api/admin/provider-members?payment_status=overdue')->assertOk()->assertJsonPath('data.total',1);
    $this->assertDatabaseCount('payments',0);$this->assertDatabaseCount('provider_member_payments',1);
});
it('uses server-owned plan terms and snapshots them for future periods',function(){
    $p=suitePlan($this);
    $r=$this->postJson('/api/admin/provider-members',['program_id'=>$this->program->id,'plan_id'=>$p->id,'name'=>'Joined member','starts_on'=>'2026-01-31','agreed_fee'=>1,'currency'=>'USD','billing_interval'=>'weekly'])->assertOk()->assertJsonPath('data.member.agreed_fee','100.00')->assertJsonPath('data.member.currency','QAR');
    $p->update(['amount'=>500,'interval'=>'yearly']);$this->travelTo(\Carbon\Carbon::parse('2026-02-28 12:00:00'));
    $this->getJson('/api/admin/provider-members/'.$r->json('data.member.id'))->assertOk()->assertJsonPath('data.member.balance',200)->assertJsonPath('data.member.billing_interval','monthly');
});
it('stops accrual on pause cancellation and end date without erasing amounts already owed',function(){
    $m=suiteMember($this);$url='/api/admin/provider-members/'.$m->id;
    $this->postJson($url.'/state',['status'=>'paused','reason'=>'Away'])->assertOk();
    $this->travelTo(\Carbon\Carbon::parse('2026-04-10 12:00:00'));$this->getJson($url)->assertOk()->assertJsonPath('data.member.balance',100)->assertJsonPath('data.member.next_due_on',null);
    $this->postJson($url.'/state',['status'=>'active','reason'=>'Returned'])->assertOk();$this->getJson($url)->assertOk()->assertJsonPath('data.member.balance',200)->assertJsonPath('data.member.next_due_on','2026-05-10');
    $this->postJson($url.'/state',['status'=>'cancelled','reason'=>'Ended'])->assertOk();$this->travelTo(\Carbon\Carbon::parse('2027-01-01'));$this->getJson($url)->assertOk()->assertJsonPath('data.member.balance',200);
    $ended=suiteMember($this,['ends_on'=>'2026-02-27']);app(ProviderMemberLedger::class)->sync($ended);expect($ended->charges()->count())->toBe(1);
});
it('handles weekly yearly and future-start plans and migrates a legacy one-time receipt exactly once',function(){
    $ledger=app(ProviderMemberLedger::class);
    expect($ledger->next('2024-02-29','2024-02-29','yearly'))->toBe('2025-02-28')->and($ledger->next('2027-02-28','2024-02-29','yearly'))->toBe('2028-02-29')->and($ledger->next('2026-01-31','2026-01-31','weekly'))->toBe('2026-02-07');
    $future=suiteMember($this,['starts_on'=>'2026-03-01']);$this->getJson('/api/admin/provider-members/'.$future->id)->assertOk()->assertJsonPath('data.member.balance',0)->assertJsonPath('data.member.next_due_on','2026-03-01');
    $old=suiteMember($this,['billing_interval'=>'once']);$old->payments()->create(['request_id'=>(string)Str::uuid(),'amount'=>30,'method'=>'cash','paid_on'=>'2026-01-31','recorded_by'=>$this->owner->id]);
    $ledger->sync($old);$ledger->sync($old);expect($old->charges()->count())->toBe(1)->and($old->payments()->first()->charge_id)->not->toBeNull();
    $this->getJson('/api/admin/provider-members/'.$old->id)->assertOk()->assertJsonPath('data.member.balance',70);
});
it('rejects foreign fee periods overpayment invalid phones and changed idempotent payloads',function(){
    $m=suiteMember($this);$other=suiteMember($this);$ledger=app(ProviderMemberLedger::class);$ledger->sync($m);$ledger->sync($other);
    $d=['request_id'=>(string)Str::uuid(),'charge_id'=>$other->charges()->first()->id,'amount'=>20,'method'=>'cash','paid_on'=>'2026-01-31'];$url='/api/admin/provider-members/'.$m->id.'/payments';
    $this->postJson($url,$d)->assertNotFound();$d['charge_id']=$m->charges()->first()->id;$d['amount']=101;$this->postJson($url,$d)->assertUnprocessable();
    $d['amount']=20;$this->postJson($url,$d)->assertOk();$d['amount']=21;$this->postJson($url,$d)->assertStatus(409);
    $this->postJson('/api/admin/provider-members',['program_id'=>$this->program->id,'name'=>'Bad phone','phone'=>'not a number','starts_on'=>'2026-01-31','agreed_fee'=>0,'currency'=>'QAR'])->assertUnprocessable();
});
it('shows eligible class members and records distinct idempotent attendance with cancel and restore',function(){
    $m=suiteMember($this);$c=suiteClass($this);$url='/api/admin/membership-classes/'.$c->id.'/2026-01-31';
    $this->getJson('/api/admin/membership-calendar?from=2026-01-31&to=2026-02-06')->assertOk()->assertJsonCount(1,'data.sessions');
    $this->getJson($url)->assertOk()->assertJsonCount(1,'data.members')->assertJsonPath('data.members.0.balance',100);
    foreach(['present','present','absent'] as $status)$this->postJson($url.'/attendance',['member_id'=>$m->id,'status'=>$status])->assertOk();
    $this->assertDatabaseCount('provider_member_attendance',1);
    $this->postJson($url.'/state',['cancelled'=>true,'reason'=>'Coach absent'])->assertOk();$this->postJson($url.'/attendance',['member_id'=>$m->id,'status'=>'present'])->assertUnprocessable();
    $this->postJson($url.'/state',['cancelled'=>false,'reason'=>'Replacement coach'])->assertOk();$this->getJson($url)->assertOk()->assertJsonPath('data.members.0.attendance','absent');
    $this->postJson('/api/admin/membership-classes/'.$c->id.'/2026-02-07/attendance',['member_id'=>$m->id,'status'=>'present'])->assertUnprocessable();
    $this->postJson('/api/admin/membership-classes/'.$c->id.'/2026-02-07/attendance',['member_id'=>$m->id,'status'=>'cancelled'])->assertOk();
    $this->assertDatabaseCount('class_sessions',0);$this->assertDatabaseCount('payments',0);
});
it('uses the calendar register for scheduled members and retains the marking account and visit note',function(){
    $member=suiteMember($this);
    $profile='/api/admin/provider-members/'.$member->id;
    $this->getJson($profile)->assertOk()->assertJsonPath('data.member.allows_drop_in',true);
    $class=suiteClass($this);
    $path='/api/admin/membership-classes/'.$class->id.'/2026-01-31/attendance';
    $this->postJson($path,['member_id'=>$member->id,'status'=>'absent','note'=>'Called ahead'])->assertOk();
    $this->postJson($path,['member_id'=>$member->id,'status'=>'excused'])->assertOk();
    $detail=$this->getJson($profile)->assertOk()->assertJsonPath('data.member.allows_drop_in',false)
        ->assertJsonCount(1,'data.attendance')->assertJsonPath('data.attendance.0.note','Called ahead');
    $event=$detail->json('data.activity.0');
    expect((int)$event['actor_id'])->toBe($this->owner->id)
        ->and(json_decode($event['details'],true)['attribution'])->toMatchArray([
            'role'=>'provider_admin','channel'=>'provider_dashboard','name'=>$this->owner->name,
        ]);
});
it('limits class rosters to the selected plan and membership dates',function(){
    $p=suitePlan($this);$c=suiteClass($this,['plan_id'=>$p->id]);suiteMember($this);suiteMember($this,['plan_id'=>$p->id,'starts_on'=>'2026-02-01']);$expected=suiteMember($this,['plan_id'=>$p->id]);
    $this->getJson('/api/admin/membership-classes/'.$c->id.'/2026-01-31')->assertOk()->assertJsonCount(1,'data.members')->assertJsonPath('data.members.0.id',$expected->id);
});
it('counts each class visit once across attendance entry points and filters exhausted passes separately',function(){
    $m=suiteMember($this,['billing_interval'=>'once','access_terms'=>['access_type'=>'drop_in','session_count'=>1,'timezone'=>'Asia/Qatar','cancel_mode'=>'period_end']]);
    $c=suiteClass($this);
    $date='2026-01-31';
    $label='Class #'.$c->id.' '.$c->name;
    $register='/api/admin/provider-members';
    $staff=fn ($status)=>$this->postJson($register.'/'.$m->id.'/attendance',['attended_on'=>$date,'session'=>$label,'status'=>$status]);
    $calendar=fn ($status)=>$this->postJson('/api/admin/membership-classes/'.$c->id.'/'.$date.'/attendance',['member_id'=>$m->id,'status'=>$status]);
    $staff('present')->assertOk();
    $calendar('present')->assertOk();
    $calendar('present')->assertOk();
    $this->getJson($register.'?status=active')->assertOk()->assertJsonCount(0,'data.members');
    $this->getJson($register.'?status=exhausted')->assertOk()->assertJsonCount(1,'data.members')->assertJsonPath('data.members.0.sessions_remaining',0);
    $calendar('absent')->assertOk();
    $this->getJson($register.'?status=active')->assertOk()->assertJsonCount(1,'data.members');
    $calendar('present')->assertOk();
    $staff('present')->assertOk();
    $this->assertDatabaseCount('provider_member_attendance',1);
});
it('enforces tenant and viewer scope for plans schedules rosters attendance and cancellations',function(){
    $p=suitePlan($this);$c=suiteClass($this);$m=suiteMember($this);$foreign=User::factory()->create(['status'=>'active']);$foreign->assignRole('provider_admin');Business::create(['name'=>'Foreign','username'=>'foreign-suite','owner_id'=>$foreign->id]);$this->actingAs($foreign);
    $this->getJson('/api/admin/membership-suite')->assertOk()->assertJsonCount(0,'data.plans')->assertJsonCount(0,'data.classes');
    $url='/api/admin/membership-classes/'.$c->id.'/2026-01-31';$this->getJson($url)->assertNotFound();
    $this->postJson($url.'/state',['cancelled'=>true,'reason'=>'Bad actor'])->assertNotFound();$this->postJson($url.'/attendance',['member_id'=>$m->id,'status'=>'present'])->assertNotFound();
    $this->postJson('/api/admin/membership-plans',['program_id'=>$this->program->id,'name'=>'Foreign','interval'=>'monthly','amount'=>100,'currency'=>'QAR','active'=>true])->assertNotFound();
    $viewer=User::factory()->create(['provider_id'=>$this->owner->id]);$viewer->assignRole('provider_viewer');
    BusinessMembership::create(['business_id'=>$this->business->id,'user_id'=>$viewer->id,'role'=>'provider_viewer','scope'=>'all','status'=>'active','version'=>1]);$this->actingAs($viewer->fresh());
    $this->getJson('/api/admin/membership-suite')->assertOk()->assertJsonCount(1,'data.plans');
    foreach(['/api/admin/membership-plans','/api/admin/membership-classes',$url.'/state',$url.'/attendance'] as $endpoint)$this->postJson($endpoint,[])->assertForbidden();
    $admin=User::factory()->create(['status'=>'active']);$admin->assignRole('super_admin');$this->actingAs($admin);$this->getJson($url)->assertOk();
});

it('returns scoped class slots across a six-week calendar grid and preserves the dated cancellation', function () {
    $class = suiteClass($this);
    $foreignOwner = User::factory()->create();
    $foreignVenue = Venue::create(['name'=>'Other venue', 'owner_user_id'=>$foreignOwner->id, 'status'=>'active']);
    $foreignProgram = ClassProgram::create(['name'=>'Other program', 'venue_id'=>$foreignVenue->id, 'owner_user_id'=>(string)$foreignOwner->id]);
    suiteClass($this, ['program_id'=>$foreignProgram->id]);
    $this->postJson("/api/admin/membership-classes/{$class->id}/2026-01-31/state", [
        'cancelled'=>true, 'reason'=>'Coach away',
    ])->assertOk();

    $response = $this->getJson('/api/admin/membership-schedule?from=2026-01-26&to=2026-03-08')
        ->assertOk()->assertJsonCount(6, 'data.sessions')->assertJsonCount(1, 'data.programs')
        ->assertJsonPath('data.programs.0.venue_name', 'Suite venue')
        ->assertJsonPath('data.sessions.0.held_on', '2026-01-31')->assertJsonPath('data.sessions.0.cancelled', true)
        ->assertJsonPath('data.sessions.1.cancelled', false);
    expect($response->json('data.sessions.0'))->not->toHaveKeys(['members', 'reason', 'created_by']);
    $this->getJson('/api/admin/membership-schedule?from=2026-01-26&to=2026-03-09')->assertUnprocessable();
});
