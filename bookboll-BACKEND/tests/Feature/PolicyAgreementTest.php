<?php

use App\Models\{Business, BusinessMembership, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

function agreementRelease(string $document, int $version = 1, int $delay = -10): int
{
    return DB::table('platform_policies')->insertGetId([
        'workspace'=>'main','document'=>$document,'version'=>$version,
        'snapshot'=>'{}','content'=>json_encode(['summary'=>'Update '.$version]),
        'effective_at'=>now('UTC')->addSeconds($delay),
    ]);
}

beforeEach(function () {
    $this->buyer = User::factory()->create(['status'=>User::ACTIVE]);
    $this->actingAs($this->buyer);
    $this->url = '/api/customer/agreements';
    $this->action = '/api/customer/bookings/create';
    $this->payload = [
        'accepted'=>true, 'surface'=>'marketplace','locale'=>'en',
        'subject_id'=>$this->buyer->id, 'user_id'=>$this->buyer->id,
    ];
});

it('never prompts for a privacy, provider or future release and checks the next action', function () {
    agreementRelease('privacy');
    agreementRelease('provider');
    agreementRelease('customer',1,60);
    $this->getJson($this->url)->assertOk()->assertJsonPath('data.pending',false);
    $this->travel(61)->seconds();
    $this->postJson($this->action)->assertStatus(428);
    $this->getJson($this->url)->assertOk()->assertJsonPath('data.pending',true);
    $this->getJson('/api/customer/bookings/upcoming')->assertStatus(428);
    $this->postJson('/api/customer/bookings/cancel')->assertStatus(428);
    $this->postJson('/api/customer/booking-credits/refunds/999999/choice')->assertStatus(428);
    $this->assertDatabaseCount('policy_agreements',0);
    $this->postJson($this->url,['policy_id'=>DB::table('platform_policies')->where('document','customer')->value('id')]+$this->payload)
        ->assertOk()->assertJsonPath('data.pending',false);
    $this->postJson('/api/customer/bookings/cancel')->assertStatus(422);
    $this->postJson('/api/customer/booking-credits/refunds/999999/choice')->assertStatus(422);
    $this->assertDatabaseCount('policy_agreements',1);
});

it('rechecks open sessions against effective terms without sending acceptance history', function () {
    $check = $this->url.'?check=1';
    $this->getJson($check)->assertOk()->assertExactJson(['success'=>true,'data'=>['pending'=>false,'policy_id'=>null]]);
    $first = agreementRelease('customer');
    $this->postJson($this->url,['policy_id'=>$first]+$this->payload)->assertOk();
    $second = agreementRelease('customer',2,60);
    $this->getJson($check)->assertExactJson(['success'=>true,'data'=>['pending'=>false,'policy_id'=>$first]]);
    $this->travel(61)->seconds();
    $this->getJson($check)->assertExactJson(['success'=>true,'data'=>['pending'=>true,'policy_id'=>$second]]);
    $this->getJson('/api/customer/bookings/upcoming')->assertStatus(428)->assertJsonPath('data.version',2);
    $this->postJson($this->action)->assertStatus(428);
    $this->postJson($check,['policy_id'=>$first]+$this->payload)->assertStatus(409);
    $this->assertDatabaseCount('policy_agreements',1);
    $this->postJson($this->url,['policy_id'=>$second]+$this->payload)->assertOk()->assertJsonCount(2,'data.history');
    $this->getJson($check)->assertExactJson(['success'=>true,'data'=>['pending'=>false,'policy_id'=>$second]]);
});

it('requires only the current terms on first acceptance and compares subsequent releases to that signature',function(){
    agreementRelease('customer',1);
    agreementRelease('customer',2);
    $latest = agreementRelease('customer',3);
    $this->getJson($this->url)->assertOk()->assertJsonPath('data.pending',true)
        ->assertJsonPath('data.current.id',$latest)->assertJsonPath('data.previous_version',0)
        ->assertJsonPath('data.changes.0.summary','Update 3')
        ->assertJsonCount(0,'data.history');
    $this->postJson($this->action)->assertStatus(428);
    $this->postJson($this->url,['policy_id'=>$latest]+$this->payload)->assertOk()
        ->assertJsonPath('data.pending',false)->assertJsonCount(1,'data.history')
        ->assertJsonPath('data.history.0.version',3);
    agreementRelease('customer',4);
    $this->getJson($this->url)->assertJsonPath('data.pending',true)
        ->assertJsonPath('data.previous_version',3)
        ->assertJsonCount(1,'data.changes')->assertJsonPath('data.changes.0.version',4);
});

it('retains the first decision across sites, rejects stale submissions and handles skipped releases',function(){
    $this->payload['policy_id']=agreementRelease('customer');
    $this->postJson($this->url,['locale'=>'ar']+$this->payload)->assertStatus(422);
    $this->postJson($this->url,['accepted'=>false]+$this->payload)->assertStatus(422);
    $this->postJson($this->url,['user_id'=>123456]+$this->payload)->assertStatus(409);
    $this->postJson($this->url,['surface'=>'provider_site']+$this->payload)->assertOk()->assertJsonPath('data.pending',false);
    $this->postJson($this->url,$this->payload)->assertOk()->assertJsonPath('data.history.0.surface','provider_site');
    $this->assertDatabaseCount('policy_agreements',1);
    agreementRelease('customer',2);
    agreementRelease('customer',3);
    $this->getJson($this->url)->assertJsonCount(2,'data.changes')->assertJsonPath('data.changes.0.version',3);
    $this->postJson($this->url,$this->payload)->assertStatus(409);
    config(['preview.workspace'=>true]);
    $this->postJson($this->action,[],['X-Policy-Rehearsal'=>str_repeat('d',32)])->assertStatus(428);
});

it('separates a provider business from other businesses and personal acceptance',function(){
    $url='/api/business/agreements';
    $id=agreementRelease('provider');
    agreementRelease('customer');
    foreach (['provider_admin','staff'] as $role) Role::findOrCreate($role,'web');
    $this->buyer->assignRole('provider_admin');
    $staff=User::factory()->create(['status'=>User::ACTIVE])->assignRole('staff');
    $other=User::factory()->create(['status'=>User::ACTIVE])->assignRole('provider_admin');
    $a=Business::create(['name'=>'One','username'=>'first-business','status'=>'active']);
    $b=Business::create(['name'=>'Two','username'=>'other-business','status'=>'active']);
    foreach ([[$a,$this->buyer,'owner'],[$a,$staff,'staff'],[$b,$other,'owner']] as [$business,$user,$role]) {
        BusinessMembership::create(['user_id'=>$user->id,'business_id'=>$business->id,'status'=>'active','role'=>$role]);
    }
    $data=['policy_id'=>$id,'subject_id'=>$a->id,'surface'=>'dashboard']+$this->payload;
    $this->actingAs($staff)->getJson($url)->assertOk()->assertJsonPath('data.subject.can_sign',false);
    $this->postJson($url,['user_id'=>$staff->id]+$data)->assertForbidden();
    $this->actingAs($this->buyer)->putJson('/api/business/brand')->assertStatus(428);
    $this->getJson('/api/business/settings')->assertStatus(428);
    $this->getJson('/api/admin/bookings/dashboard')->assertStatus(428);
    $this->postJson('/api/admin/bookings/dashboard-cancel')->assertStatus(428);
    $this->postJson($url,['subject_id'=>$b->id]+$data)->assertStatus(409);
    $this->postJson($url,$data)->assertOk()->assertJsonPath('data.pending',false);
    $this->getJson($this->url)->assertJsonPath('data.pending',true);
    $this->actingAs($staff)->getJson($url)->assertJsonPath('data.pending',false);
    $this->actingAs($other)->getJson($url)->assertJsonPath('data.pending',true);
    $next = agreementRelease('provider',2);
    $this->actingAs($other)->getJson($url)->assertJsonPath('data.current.id',$next)
        ->assertJsonPath('data.pending',true)->assertJsonPath('data.previous_version',0)
        ->assertJsonPath('data.changes.0.summary','Update 2');
    foreach ([$staff,$this->buyer] as $viewer) {
        $this->actingAs($viewer)->getJson($url.'?check=1')->assertExactJson(['success'=>true,'data'=>['pending'=>true,'policy_id'=>$next]]);
        $this->getJson($url)->assertJsonPath('data.previous_version',1)
            ->assertJsonCount(1,'data.changes')->assertJsonPath('data.changes.0.version',2);
    }
    $this->postJson('/api/admin/bookings/dashboard')->assertStatus(428);
    $this->postJson($url,['policy_id'=>$next]+$data)->assertOk()->assertJsonCount(2,'data.history');
    $this->actingAs($staff)->getJson($url.'?check=1')->assertJsonPath('data.pending',false);
    $this->assertDatabaseHas('policy_agreements',['business_id'=>$a->id,'user_id'=>$this->buyer->id,'role'=>'owner']);
});

it('does not let support sessions sign or guests claim agreements',function(){
    agreementRelease('customer');
    $r=Illuminate\Http\Request::create($this->url,'POST');
    $r->attributes->set('business_support_actor',$this->buyer);
    expect(fn()=>app(App\Http\Controllers\PolicyAgreementController::class)($r,app(App\Services\PolicyAgreements::class)))
        ->toThrow(Symfony\Component\HttpKernel\Exception\HttpException::class);
    auth()->forgetGuards();
    $this->postJson($this->url,$this->payload)->assertUnauthorized();
});
