<?php

use App\Models\{User,Business,AuditLog};
use App\Services\{NotificationOutbox,DeliveryOperations};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function(){
    config(['preview.workspace'=>true,'preview.enabled'=>true,'cache.default'=>'array']);
    foreach(['super_admin','provider_admin','admin'] as $role) Role::findOrCreate($role,'web');
    $this->actor=User::factory()->create(['status'=>'active'])->assignRole('super_admin');
    $this->owner=User::factory()->create(['status'=>'active'])->assignRole('provider_admin');
    $this->biz=Business::create(['name'=>'Delivery QA','username'=>'delivery-qa','owner_id'=>$this->owner->id,'status'=>'active']);
    $this->customer=User::factory()->create(['status'=>'active','email'=>'safe-qa@example.com']);
    $this->actingAs($this->actor,'sanctum');
    $this->api='/api/admin/notifications/';
    app(NotificationOutbox::class)->service('access_changed','team_access',417,'1',$this->customer->id,null);
    $this->q=DB::table(NotificationOutbox::TABLE)->where('source_id',417);
    $this->q->update(['state'=>'failed','attempts'=>4]);
    $this->postAction=function($action,$version,$code=200,$extra=[]){
        $this->postJson($this->api.'deliveries/'.$this->q->value('id'),[
            'version'=>$version,'action'=>$action,'confirmed'=>true]+$extra)->assertStatus($code);
    };
});

it('queues one retry, checks eligibility again and never creates another record',function(){
    $response=$this->getJson($this->api.'deliveries?filter=attention&q=417')->assertOk();
    $response->assertJsonCount(1,'data.rows')->assertDontSee('safe-qa')->assertDontSee('example.com');
    $version=$response->json('data.rows.0.version');
    ($this->postAction)('retry',$version);
    ($this->postAction)('retry',$version,409);
    expect(AuditLog::where('action','notification.retry')->count())->toBe(1)
        ->and($this->q->count())->toBe(1)->and($this->q->value('recoveries'))->toBe(1);
    $this->customer->forceFill(['status'=>'inactive'])->save();
    app(NotificationOutbox::class)->attempt($this->q->value('id'));
    expect($this->q->value('state'))->toBe('suppressed');
});

it('never retries a possible handoff and requires a sender reference for confirmation',function(){
    $this->q->update(['state'=>'uncertain']);
    $stamp=DeliveryOperations::stamp($this->q->first());
    ($this->postAction)('retry',$stamp,409);
    ($this->postAction)('delivered',$stamp,422);
    ($this->postAction)('bounced',$stamp,200,['reference'=>'test-verified-77']);
    expect($this->q->value('state'))->toBe('bounced');
    ($this->postAction)('retry',DeliveryOperations::stamp($this->q->first()),409);
    expect(AuditLog::where('action','notification.bounced')->first()->toJson())->not->toContain('test-verified-77');
});

it('filters business history and protects superadmin controls from guessed IDs',function(){
    app(NotificationOutbox::class)->service('team_invite','team_access',418,'1',$this->owner->id,$this->biz->id);
    $this->actingAs($this->owner,'sanctum');
    $this->getJson($this->api.'deliveries?category=team')->assertOk()->assertJsonCount(1,'data.rows')
        ->assertJsonPath('data.rows.0.reference','Team access #418')->assertJsonPath('data.export',false);
    $this->getJson($this->api.'operations')->assertForbidden();
    ($this->postAction)('retry',DeliveryOperations::stamp($this->q->first()),403);
    $this->actingAs(User::factory()->create()->assignRole('admin'),'sanctum');
    $this->putJson($this->api.'operations',[])->assertForbidden();
});

it('pauses a single category, rejects stale control changes and releases queued work once',function(){
    $this->getJson($this->api.'operations')->assertOk()->assertJsonCount(6,'data.controls');
    $data=['category'=>'team','confirmed'=>true,'paused'=>true,'version'=>1];
    $this->putJson($this->api.'operations',$data)->assertOk();
    $this->putJson($this->api.'operations',$data)->assertStatus(409);
    ($this->postAction)('retry',DeliveryOperations::stamp($this->q->first()),409);
    $this->q->update(['state'=>'pending','attempts'=>0]);
    app(NotificationOutbox::class)->run();
    expect($this->q->value('state'))->toBe('pending');
    $this->putJson($this->api.'operations',['version'=>2,'paused'=>false]+$data)->assertOk();
    app(NotificationOutbox::class)->run();
    expect($this->q->value('state'))->toBe('preview')->and($this->q->value('attempts'))->toBe(1);
});

it('checks active and revoked invitations and current approval recipients at handoff',function(){
    \App\Console\Commands\VerifyNotificationDelivery::requestChecks($this->biz,$this->owner,
        fn($ok,$reason)=>$this->assertTrue($ok,$reason));
});

it('uses the submission date for overdue reviews even after unrelated edits',function(){
    $old=now()->subDays(4);
    foreach ([null,$old,now()] as $date) {
        \App\Models\Venue::withoutEvents(fn()=>\App\Models\Venue::forceCreate(['name'=>'Queue QA','status'=>'active',
            'approval_status'=>'pending','business_id'=>$this->biz->id,'submitted_at'=>$date,'created_at'=>$old,'updated_at'=>now()]));
    }
    // Only the old explicit submission needs attention. A legacy default pending flag does not.
    expect(DeliveryOperations::issues($this->actor)['approvals'])->toBe(1);
});

it('rehearses enabling only one outbound category at a time',function(){
    \App\Console\Commands\VerifyNotificationDelivery::rolloutChecks(fn($ok,$reason)=>$this->assertTrue($ok,$reason));
});

it('honours the manual retry limit and category pauses in the worker command',function(){
    $id=$this->q->value('id');
    $controls=DB::table('notification_controls')->where('category','team');
    $controls->update(['paused'=>true]);
    $this->artisan('notifications:deliver',['--retry-failed'=>$id])->assertFailed();
    $controls->update(['paused'=>false]);
    $this->q->update(['recoveries'=>3]);
    $this->artisan('notifications:deliver',['--retry-failed'=>(string)$id])->assertFailed();
    expect($this->q->value('state'))->toBe('failed');
    $this->q->update(['recoveries'=>2]);
    $this->artisan('notifications:deliver',['--retry-failed'=>$id])->assertSuccessful();
    expect($this->q->value('recoveries'))->toBe(3);
});
