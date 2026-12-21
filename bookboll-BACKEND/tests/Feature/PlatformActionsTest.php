<?php

use App\Models\{Business,Listing,User,Venue};
use App\Services\{PlatformActions,NotificationOutbox,PayoutNotifications,BusinessWalletLedger};
use App\Support\{AdminAlerts,ApprovalReview};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withoutMiddleware(\App\Http\Middleware\RequirePaymentRelease::class);
    config(['preview.workspace'=>true,'broadcasting.default'=>'null']);
    foreach (['super_admin','platform_viewer','platform_staff','provider_admin'] as $role) Role::findOrCreate($role,'web');
    $this->reviewer=User::factory()->create(['status'=>'active','email'=>'alerts@example.com','email_verified_at'=>now(),
        'notification_preferences'=>['email_platform_listing'=>true]])->assignRole('super_admin');
    $this->actingAs($this->reviewer,'sanctum')->withHeader('from','admin-web');
    $this->venue=Venue::create(['name'=>'Review court','status'=>'active','approval_status'=>'approved']);
    $this->item=Listing::create(['venue_id'=>$this->venue->id,'name'=>'Court A','base_price'=>100,'capacity'=>1,
        'slot_duration'=>60,'payment_options'=>[],'status'=>'active','approval_status'=>'pending','eligibility_status'=>'eligible','submitted_at'=>now()->subDays(4)])->fresh();
    $this->url='/api/admin/notifications/';
});

it('uses the transition time for transfer exceptions and skips processing requests',function () {
    $biz=Business::create(['name'=>'Transfer QA','username'=>'transferqa','status'=>'active']);
    $wallet=app(BusinessWalletLedger::class)->wallet($biz->id,'AUD');
    $p=$wallet->payouts()->create(['cycle'=>'2026-11','amount_minor'=>10000,'bank_snapshot'=>[],'sandbox_only'=>true]);
    PayoutNotifications::changed($p);
    $since=now()->subDays(5)->toIso8601String();
    $transfer=$p->wiseTransfer()->create(['request_key'=>(string)\Illuminate\Support\Str::uuid(),'profile_id'=>1,'balance_id'=>1,
        'bank_snapshot'=>[],'debit_minor'=>10000,'created_by'=>$this->reviewer->id,'status'=>'processing','submitted_at'=>now()->subDays(6)]);
    $this->getJson($this->url.'feed')->assertJsonPath('data.actionCounts.payout',0)->assertJsonCount(0,'data.items');
    $transfer->update(['status'=>'needs_review','history'=>[['status'=>'needs_review','at'=>$since]],'synced_at'=>now()]);
    PayoutNotifications::changed($p);
    $this->getJson($this->url.'feed')->assertJsonPath('data.actionCounts.transfer',1)->assertJsonCount(1,'data.items');
    $this->getJson($this->url.'actions')->assertJsonPath('data.items.0.since',$since)->assertJsonPath('data.items.0.overdue',true);
    $transfer->update(['resolved_at'=>now()]);
    $this->getJson($this->url.'feed')->assertJsonPath('data.actionCounts.transfer',0)->assertJsonCount(0,'data.items');
});

it('limits review rows and dispatch to assigned businesses even after reassignment',function () {
    $b=Business::create(['name'=>'Assigned','username'=>'assignedqa','status'=>'active']);
    $this->venue->forceFill(['business_id'=>$b->id])->save();
    expect($this->venue->fresh()->business_id)->toEqual($b->id);
    $staff=User::factory()->create(['status'=>'active'])->assignRole('platform_staff');
    expect(PlatformActions::types($staff))->toBeEmpty();
    $staff->forceFill(['custom_permissions'=>['grant'=>['approve_listings']],'assigned_business_ids'=>[$b->id],'platform_scope_all'=>false])->save();
    $this->actingAs($staff->fresh(),'sanctum');
    PlatformActions::submission('listing',$this->item->id);
    $this->getJson($this->url.'actions')->assertOk()->assertJsonPath('data.counts.listing',1)->assertJsonMissingPath('data.counts.business');
    $this->getJson($this->url.'feed')->assertJsonCount(1,'data.items');
    $staff->forceFill(['assigned_business_ids'=>[$b->id+1]])->save();
    $this->actingAs($staff->fresh(),'sanctum')->getJson($this->url.'feed')->assertJsonCount(0,'data.items')->assertJsonPath('data.actionCounts.listing',0);
    $this->postJson('/api/admin/approvals/listing/'.$this->item->id.'/approve',
        ['review_version'=>ApprovalReview::version($this->item->fresh())])->assertForbidden();
});

it('preserves the old combined preference for split approval switches',function () {
    $this->reviewer->forceFill(['notification_preferences'=>['platform_approval'=>false]])->save();
    $this->getJson($this->url.'center')->assertJsonPath('data.preferences.platform_listing',false)
        ->assertJsonPath('data.preferences.platform_program',false);
    PlatformActions::submission('listing',$this->item->id);
    $this->getJson($this->url.'feed')->assertJsonCount(0,'data.items')->assertJsonPath('data.actionCounts.listing',1);
});

it('deduplicates revisions and keeps a task across reads until another reviewer decides',function () {
    $other=User::factory()->create(['status'=>'active'])->assignRole('super_admin');
    $id=$this->item->id;
    $link='/approvals?type=listing&review='.$id;
    foreach ([1,2] as $_) AdminAlerts::toPlatform('approval','info','Review','',$link);
    $this->getJson($this->url.'feed')->assertOk()->assertJsonPath('data.actionCounts.listing',1)->assertJsonCount(1,'data.items');
    $this->postJson($this->url.'read-all')->assertOk();
    $this->getJson($this->url.'feed')->assertJsonPath('data.unread',0)->assertJsonPath('data.actionCounts.listing',1);
    $this->getJson($this->url.'actions')->assertOk()->assertJsonPath('data.items.0.to',$link);
    $this->actingAs($other,'sanctum')->postJson('/api/admin/approvals/listing/'.$id.'/approve',
        ['review_version'=>ApprovalReview::version($this->item)])->assertOk();
    $this->actingAs($this->reviewer,'sanctum')->getJson($this->url.'feed')->assertJsonPath('data.actionCounts.listing',0)->assertJsonCount(0,'data.items');
});

it('rechecks the submission and permissions at delivery and feed time',function () {
    foreach ([1,2] as $_) PlatformActions::submission('listing',$this->item->id);
    $row=DB::table(NotificationOutbox::TABLE)->where('event','staff_submission')->sole();
    expect(PlatformActions::message($row)['body'])->toContain('review='.$this->item->id);
    $this->item->update(['submitted_at'=>now()]);
    PlatformActions::submission('listing',$this->item->id);
    expect(PlatformActions::message($row))->toBeNull();
    $this->getJson($this->url.'feed')->assertJsonCount(1,'data.items');
    $new=DB::table(NotificationOutbox::TABLE)->where('event','staff_submission')->latest('id')->first();
    expect(PlatformActions::message($new))->not->toBeNull();
    $this->reviewer->syncRoles(['platform_viewer']);
    expect(PlatformActions::message($new))->toBeNull();
    $this->actingAs($this->reviewer->fresh(),'sanctum')->getJson($this->url.'actions')->assertForbidden();
    $this->getJson($this->url.'feed')->assertJsonCount(0,'data.items');
});

it('routes optional emails separately from required actions and prevents unprivileged routing',function () {
    $v=$this->getJson($this->url.'center')->assertOk()->json('data.version');
    $this->putJson($this->url.'center',['version'=>$v,'staffRoutes'=>['listing'=>false]])->assertOk();
    PlatformActions::submission('listing',$this->item->id);
    expect(DB::table(NotificationOutbox::TABLE)->where('event','staff_submission')->exists())->toBeFalse();
    $this->getJson($this->url.'feed')->assertJsonCount(1,'data.items');
    $staff=User::factory()->create(['status'=>'active'])->assignRole('platform_staff');
    $this->actingAs($staff,'sanctum')->putJson($this->url.'center',['version'=>$v,'staffRoutes'=>['listing'=>true]])->assertForbidden();
    expect(PlatformActions::types($staff))->not->toContain('payout');
    $provider=User::factory()->create(['status'=>'active'])->assignRole('provider_admin');
    $this->actingAs($provider,'sanctum')->getJson($this->url.'actions')->assertForbidden();
});

it('escalates once per UTC day and clears withdrawn work',function () {
    PlatformActions::remind();
    PlatformActions::remind();
    $this->getJson($this->url.'feed')->assertJsonCount(1,'data.items');
    $this->travel(1)->days();
    PlatformActions::remind();
    expect($this->reviewer->notifications()->count())->toBe(2);
    $this->getJson($this->url.'feed')->assertJsonCount(1,'data.items');
    $this->item->update(['approval_status'=>'approved']);
    $this->getJson($this->url.'feed')->assertJsonCount(0,'data.items');
});

it('separates signups from decisions and keeps the payout route restricted',function () {
    $b=Business::create(['name'=>'Business','username'=>'businessqa','status'=>Business::STATUS_ACTIVE]);
    PlatformActions::submission('business',$b->id);
    PlatformActions::submission('business',$b->id);
    $this->getJson($this->url.'feed')->assertJsonMissingPath('data.actionCounts.business')->assertJsonCount(1,'data.items')
        ->assertJsonPath('data.items.0.to','/team/businesses?business='.$b->id)->assertJsonPath('data.items.0.action',false);
    expect(PlatformActions::preferences($this->reviewer)[0])->toHaveKey('platform_signup');
    expect(collect(PlatformActions::queue($this->reviewer)['items'])->contains('type','business'))->toBeFalse();
    $wallet=app(BusinessWalletLedger::class)->wallet($b->id,'AUD');
    $p=$wallet->payouts()->create(['cycle'=>'2026-11','amount_minor'=>10000,'bank_snapshot'=>[],'sandbox_only'=>true]);
    PayoutNotifications::changed($p);
    PayoutNotifications::changed($p);
    $this->getJson($this->url.'feed')->assertJsonMissingPath('data.actionCounts.business')->assertJsonPath('data.actionCounts.payout',1)->assertJsonCount(2,'data.items');
    $p->update(['status'=>'cancelled']);
    $this->getJson($this->url.'feed')->assertJsonPath('data.actionCounts.payout',0)->assertJsonCount(1,'data.items');
    $b->update(['status'=>Business::STATUS_SUSPENDED]);
    $this->getJson($this->url.'feed')->assertJsonCount(0,'data.items');
});
