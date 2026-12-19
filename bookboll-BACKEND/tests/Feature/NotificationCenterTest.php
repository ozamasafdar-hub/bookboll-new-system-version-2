<?php

use App\Models\{Booking,Business,User,Venue,Listing};
use App\Services\{NotificationTeam,NotificationOutbox};
use App\Support\AdminAlerts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['preview.workspace'=>true,'preview.enabled'=>true]);
    $this->url='/api/admin/notifications/center';
    $this->account=function($role,$owner=null){
        Role::findOrCreate($role,'web');
        return User::factory()->create(['owner_user_id'=>$owner])->assignRole($role);
    };
    $this->owner=($this->account)('provider_admin');
    $this->biz=Business::create(['name'=>'Center','username'=>'centerqa','owner_id'=>$this->owner->id,'status'=>'active']);
    $this->actingAs($this->owner,'sanctum');
});

it('separates personal and business controls for each role',function($role,$team){
    $user=($this->account)($role,$this->owner->id);
    $this->actingAs($user,'sanctum');
    $data=$this->getJson($this->url)->assertOk()->json('data');
    expect($data['team'])->toBe($team)->and($data['manage'])->toBe($team);
    $this->putJson($this->url,['version'=>$data['version'],'preferences'=>['booking_new'=>false]])->assertOk();
    expect($user->fresh()->notification_preferences['booking_new'])->toBeFalse()
        ->and($this->owner->fresh()->notification_preferences)->toBeEmpty();
    if (!$team) $this->putJson($this->url,['version'=>$data['version'],'routes'=>[]])->assertForbidden();
})->with([['staff',false],['provider_viewer',false],['facility_admin',true]]);

it('keeps platform accounts separate from provider routing',function ($role) {
    $this->actingAs(($this->account)($role),'sanctum');
    $data=$this->getJson($this->url)->assertOk()->json('data');
    expect($data['platform'])->toBeTrue()->and($data['team'])->toBeFalse()->and($data['people'])->toBeEmpty();
})->with(['super_admin','admin','platform_staff','platform_viewer']);

it('routes once by role and person and rechecks membership before mail',function () {
    $staff=($this->account)('staff',$this->owner->id);
    $version=$this->getJson($this->url)->assertOk()->json('data.version');
    $rule=['roles'=>['staff'],'people'=>[$staff->id]];
    $this->putJson($this->url,['version'=>$version,'routes'=>['booking_confirmation'=>$rule]])->assertOk();
    $this->putJson($this->url,['version'=>$version,'routes'=>[]])->assertStatus(409);
    $v=Venue::forceCreate(['owner_user_id'=>$this->owner->id,'business_id'=>$this->biz->id,'name'=>'Test','status'=>'active']);
    $l=Listing::create(['name'=>'Court','venue_id'=>$v->id,'status'=>'active','base_price'=>100,'capacity'=>4,'slot_duration'=>60,'payment_options'=>[]]);
    $booking=Booking::forceCreate(['venue_id'=>$v->id,'user_id'=>User::factory()->create()->id,'listing_id'=>$l->id,
        'date'=>now()->addWeek()->toDateString(),'start_time'=>'10:00','end_time'=>'11:00','duration'=>1,
        'status'=>'confirmed','subtotal'=>100,'total_price'=>100,'currency'=>'QAR']);
    $rows=DB::table('notification_deliveries')->where('event','booking_confirmation')->where('audience','provider');
    expect($rows->pluck('recipient_id')->all())->toBe([$staff->id]);
    $staff->forceFill(['status'=>'inactive'])->save();
    app(NotificationOutbox::class)->run();
    expect($rows->value('state'))->toBe('suppressed');
});

it('rejects foreign recipients and arbitrary test addresses',function () {
    $foreign=($this->account)('provider_admin');
    $version=$this->getJson($this->url)->assertOk()->json('data.version');
    $this->putJson($this->url,['version'=>$version,'routes'=>['payment_receipt'=>['people'=>[$foreign->id]]]])->assertStatus(422);
    $this->postJson('/api/admin/notifications/sample',['event'=>'booking_confirmation','to'=>'qa@example.invalid'])->assertStatus(422);
    $this->postJson('/api/admin/notifications/sample',['event'=>'booking_confirmation'])->assertOk()->assertJsonPath('data.preview',true);
});

it('keeps pending actions after reading and refuses another inbox',function () {
    AdminAlerts::toUser($this->owner->id,'wallet','warn','Add bank details');
    $id=$this->getJson('/api/admin/notifications/feed')->assertOk()->json('data.items.0.id');
    $url='/api/admin/notifications/read/'.$id;
    $this->postJson($url)->assertOk();
    $this->getJson('/api/admin/notifications/feed')->assertJsonPath('data.items.0.read',true)->assertJsonPath('data.items.0.action',true);
    $this->actingAs(($this->account)('staff',$this->owner->id),'sanctum')->postJson($url)->assertNotFound();
});

it('keeps offers separate and cancels only an optional customer reminder',function () {
    $customer=User::factory()->create(['notification_preferences'=>['booking_new'=>false]]);
    $this->actingAs($customer,'sanctum');
    $this->putJson('/api/customer/messages/preferences',[
        'email'=>true,'whatsapp'=>false,'booking_reminders'=>false,'event_reminders'=>false
    ])->assertOk()->assertJsonPath('data.reminders.event_reminders',false);
    $customer=$customer->fresh();
    $b=Booking::make(['user_id'=>$customer->id]);
    $audience=app(\App\Services\NotificationAudience::class);
    expect($audience->allowed($customer,$b,null,'client','booking_reminder'))->toBeFalse()
        ->and($audience->allowed($customer,$b,null,'client','booking_cancelled'))->toBeTrue()
        ->and($customer->notification_preferences['booking_new'])->toBeFalse();
});
