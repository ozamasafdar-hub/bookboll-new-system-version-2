<?php

use App\Models\{Business, Listing, User, Venue};
use App\Services\{BookingService, ProviderRewards, ProviderRewardRules};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use App\Models\{ClassProgram, MembershipCollection, Payment};
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    Role::findOrCreate('provider_admin', 'web');
    $owner = User::factory()->create(['status'=>'active']);
    $owner->assignRole('provider_admin');
    $business = Business::create(['name'=>'Club', 'username'=>uniqid('club'), 'owner_id'=>$owner->id, 'status'=>'active']);
    $this->venue = Venue::forceCreate(['name'=>'Test', 'business_id'=>$business->id, 'owner_user_id'=>$owner->id,
        'status'=>'active', 'operator_type'=>'provider', 'currency_override'=>'QAR']);
    $this->listing = Listing::create(['name'=>'Court', 'venue_id'=>$this->venue->id, 'status'=>'active',
        'base_price'=>100, 'capacity'=>10, 'slot_duration'=>60, 'commission_rate'=>10,
        'max_bookings_per_slot'=>1, 'payment_options'=>['online_payment_enabled'=>true]])->fresh('venue');
    $this->buyer = User::factory()->create(['uuid'=>(string) Str::uuid()]);
    $this->rewards = app(ProviderRewards::class);
    $this->rules = ['currency'=>'QAR', 'rules'=>ProviderRewardRules::DEFAULTS, 'revision'=>0, 'published'=>true];
    $this->actingAs($owner)->putJson('/api/admin/provider-rewards', $this->rules)->assertOk();
    $this->owner = $owner;
    $this->offer = fn () => $this->rewards->quote($this->buyer, $this->listing, 'QAR', 10000, true);
    $this->sale = function (int $day, bool $use = false) {
        $offer = ($this->offer)();
        $booking = app(BookingService::class)->createSingleBooking($this->buyer, [
            'venue_id'=>$this->venue->id, 'listing_id'=>$this->listing->id, 'payment_method'=>'online_payment',
            'quantity'=>1, 'add_ons'=>[],
        ], now()->addDays($day)->format('Y-m-d'), '10:00', '11:00', 100.0,
            $use ? $offer['discount_minor']/100 : 0, 0.0, null, null, null, $this->listing, new Request(), 0);
        $this->rewards->record($offer, [$booking->id=>(int)round($booking->total_price*100)], $use);
        return $booking->fresh();
    };
});

it('advertises only current rewards on public eligible listings', function () {
    $url = '/api/marketplace/provider-rewards';
    $this->listing->forceFill(['show_on_customer'=>true,'show_on_marketplace'=>true,'approval_status'=>'approved'])->save();
    $this->getJson($url)->assertOk()->assertJsonPath('data.programmes.0.services.0.id', $this->listing->id);
    $this->listing->forceFill(['show_on_marketplace'=>false])->save();
    $this->getJson($url)->assertOk()->assertJsonCount(0,'data.programmes');
    $this->listing->forceFill(['show_on_marketplace'=>true])->save();
    $this->putJson('/api/admin/provider-rewards', array_replace($this->rules, ['revision'=>1,'published'=>false]))->assertOk();
    $this->getJson($url)->assertOk()->assertJsonCount(0,'data.programmes');
});

it('shows only the buyer their pending and earned checkout points', function () {
    $booking = ($this->sale)(2);
    $url = '/api/customer/provider-rewards?booking_activity=1';
    $this->getJson($url)->assertOk()->assertJsonCount(0,'data.entries');
    $this->actingAs($this->buyer)->getJson($url)->assertOk()->assertJsonPath("data.entries.$booking->id.pending",100);
    $booking->payments()->update(['status'=>'paid']);
    $booking->update(['payment_status'=>'fully_paid']);
    $this->getJson($url)->assertOk()->assertJsonPath("data.entries.$booking->id.earned",100)
        ->assertJsonPath("data.entries.$booking->id.pending",0);
});

it('issues once on payment, holds points during checkout and charges commission on the net sale', function () {
    $sale = ($this->sale)(2);
    expect(($this->offer)()['available'])->toBe(0);
    $sale->payments()->update(['status'=>'paid']);
    $sale->update(['payment_status'=>'fully_paid']);
    expect(($this->offer)()['available'])->toBe(100)
        ->and(($this->offer)()['available'])->toBe(100)
        ->and($this->rewards->available($this->buyer, $this->venue->business_id, 'CAD'))->toBe([])
        ->and($this->rewards->available($this->buyer, 99999, 'QAR'))->toBe([])
        ->and($this->rewards->available(User::factory()->create(), $this->venue->business_id, 'QAR'))->toBe([]);
    $next = ($this->sale)(3, true);
    expect((float)$next->total_price)->toBe(95.0)
        ->and((int)$next->commission_fee_minor)->toBe(950)
        ->and((int)$next->merchant_share_minor)->toBe(8550)
        ->and(($this->offer)()['available'])->toBe(0);
    $next->payments()->update(['status'=>'paid']);
    $next->update(['payment_status'=>'fully_paid']);
    expect(($this->offer)()['available'])->toBe(95);
    $next->payments()->update(['status'=>'refunded']);
    expect(($this->offer)()['available'])->toBe(100);
    $this->travel(13)->months();
    expect(($this->offer)()['available'])->toBe(0);
});

it('releases cancelled holds, invalidates stale quotes and retains existing points while paused', function () {
    $sale = ($this->sale)(2);
    $sale->payments()->update(['status'=>'paid']);
    $sale->update(['payment_status'=>'fully_paid']);
    $proof = ($this->offer)()['proof'];
    $next = ($this->sale)(3, true);
    expect(($this->offer)()['proof'])->not->toBe($proof);
    $next->update(['status'=>'cancelled']);
    expect($this->rewards->statement($this->buyer,$this->venue->business_id,'QAR'))
        ->toMatchArray(['released'=>100,'restored'=>0,'reversed'=>0]);
    expect(($this->offer)()['available'])->toBe(100);
    $this->putJson('/api/admin/provider-rewards', array_replace($this->rules, ['revision'=>1,'published'=>false]))->assertOk();
    expect(($this->offer)())->toBeNull()
        ->and(array_sum($this->rewards->available($this->buyer, $this->venue->business_id, 'QAR')))->toBe(100);
});

it('counts a card-only membership receipt once and releases a void first invoice', function () {
    $this->rules['rules']['memberships'] = true;
    $this->rules['revision'] = 1;
    $this->putJson('/api/admin/provider-rewards', $this->rules)->assertOk();
    $sale = ($this->sale)(2);
    $sale->payments()->update(['status'=>'paid']);
    $sale->update(['payment_status'=>'fully_paid']);
    $program = ClassProgram::create(['name'=>'Club', 'venue_id'=>$this->venue->id, 'owner_user_id'=>$this->venue->owner_user_id,
        'status'=>'active', 'currency'=>'QAR', 'monthly_price'=>100, 'is_draft'=>false, 'billing_interval'=>'monthly']);
    $offer = $this->rewards->quote($this->buyer, $program, 'QAR', 10000, true);
    $order = MembershipCollection::create(['reference'=>(string)Str::uuid(), 'customer_id'=>$this->buyer->id,
        'channel'=>'marketplace', 'business_id'=>$this->venue->business_id, 'program_id'=>$program->id,
        'title'=>'Club', 'currency'=>'QAR', 'amount_minor'=>9500, 'interval'=>'monthly', 'status'=>'open', 'terms'=>[]]);
    $this->rewards->record($offer, [$order->id=>9500], true);
    expect(($this->offer)()['available'])->toBe(0);
    $order->update(['status'=>'void']);
    expect(($this->offer)()['available'])->toBe(100);
    $receipt = Payment::forceCreate(['payment_id'=>'MEM-'.$order->id, 'source_type'=>'membership', 'date'=>now(),
        'user_id'=>$this->buyer->id,'amount'=>95,'currency'=>'QAR','type'=>'full','method'=>'online','status'=>'paid']);
    $order->update(['status'=>'paid', 'payment_id'=>$receipt->id]);
    expect(($this->offer)()['available'])->toBe(95)
        ->and(($this->offer)()['available'])->toBe(95);
});

it('explains holds, refunds and expiry using the same points as checkout', function () {
    $read = fn () => $this->rewards->statement($this->buyer, $this->venue->business_id, 'QAR');
    $sale = ($this->sale)(2);
    $sale->payments()->update(['status'=>'paid']);
    $sale->update(['payment_status'=>'fully_paid']);
    expect($read()['next_expiry']['points'])->toBe(100);
    $next = ($this->sale)(3, true);
    expect($read())->toMatchArray(['held'=>100,'used'=>0,'points'=>0,'next_expiry'=>null]);
    $next->payments()->update(['status'=>'paid']);
    $next->update(['payment_status'=>'fully_paid']);
    expect($read())->toMatchArray(['held'=>0,'used'=>100,'points'=>95,'earned'=>195]);
    $next->payments()->update(['processor_adjustment'=>json_encode(['loss_minor'=>4750])]);
    expect($read())->toMatchArray(['restored'=>50,'used'=>50,'points'=>97,'earned'=>147]);
    expect($read()['entries'][0]['state'])->toBe('adjusted');
    $next->payments()->update(['status'=>'refunded']);
    expect($read())->toMatchArray(['restored'=>100,'used'=>0,'points'=>100]);
    expect($read()['entries'][0]['state'])->toBe('reversed');
    $this->travel(13)->months();
    expect($read())->toMatchArray(['expired'=>100,'points'=>0,'next_expiry'=>null]);
});

it('limits reward activity to the buyer or the actual owner and currency', function () {
    ($this->sale)(2);
    $url = '/api/admin/provider-rewards/activity?currency=QAR';
    $this->getJson($url)->assertOk()->assertJsonPath('data.accounts.0.id',$this->buyer->id)
        ->assertJsonMissingPath('data.accounts.0.email');
    $this->getJson($url.'&customer='.$this->buyer->id)->assertOk()->assertJsonPath('data.entries.0.state','pending');
    $this->getJson($url.'&customer='.$this->owner->id)->assertNotFound();
    $this->getJson($url.'&business_id=123')->assertStatus(422);
    $this->getJson('/api/admin/provider-rewards/activity?currency=USD')->assertStatus(422);
    $this->actingAs($this->buyer)->getJson($url)->assertForbidden();
    $this->getJson('/api/customer/provider-rewards')->assertOk()->assertJsonPath('data.accounts.0.entries.0.state','pending');
    $this->actingAs(User::factory()->create())->getJson('/api/customer/provider-rewards?business_id='.$this->venue->business_id)
        ->assertOk()->assertJsonCount(0,'data.accounts');
});

it('audits corrections once and reconciles refunds without buying points for cash', function(){
    $sale = ($this->sale)(2);
    $sale->payments()->update(['status'=>'paid']);
    $sale->update(['payment_status'=>'fully_paid']);
    $other = ($this->sale)(3,true);
    $other->payments()->update(['status'=>'paid']);
    $other->update(['payment_status'=>'fully_paid']);
    $path='/api/admin/provider-rewards/';
    $this->getJson($path.'analytics')->assertOk()->assertJsonPath('data.sales_minor',19500)
        ->assertJsonPath('data.discount_minor',500)->assertJsonPath('data.returning',1);
    $other->payments()->update(['status'=>'refunded']);
    $this->getJson($path.'analytics')->assertOk()->assertJsonPath('data.restored',100)->assertJsonPath('data.reversed',95)
        ->assertJsonPath('data.outstanding',100)->assertJsonPath('data.discount_minor',0);
    $request=['currency'=>'QAR','customer'=>$this->buyer->id,'points'=>-30,'reason'=>'Duplicate award','request_id'=>(string)Str::uuid()];
    foreach ([1,2] as $i) $this->postJson($path.'adjust',$request)->assertOk()->assertJsonPath('data.points',70);
    $this->postJson($path.'adjust',['points'=>10]+$request)->assertStatus(409);
    $this->postJson($path.'adjust',['points'=>-80,'request_id'=>(string)Str::uuid()]+$request)->assertStatus(422);
    $this->postJson($path.'adjust',['points'=>30,'request_id'=>(string)Str::uuid()]+$request)->assertOk()->assertJsonPath('data.points',100);
    $this->get($path.'export')->assertOk()->assertDownload('rewards-QAR.csv');
});

it('limits rewards by role, assigned service and explicit grants', function(string $role){
    $b = ($this->sale)(2);
    Role::findOrCreate($role,'web');
    $actor=User::factory()->create(['status'=>'active']);
    $actor->assignRole($role);
    \App\Models\BusinessMembership::create(['user_id'=>$actor->id,'business_id'=>$this->venue->business_id,'role'=>$role,'scope'=>'all','status'=>'active']);
    $path='/api/admin/provider-rewards';
    $this->actingAs($actor)->getJson($path)->assertOk()->assertJsonPath('data.access.configure',$role==='facility_admin');
    $this->getJson($path.'/activity')->assertOk()->assertJsonPath('data.accounts.0.id',$this->buyer->id);
    $this->getJson($path.'/export')->assertForbidden();
    $this->postJson($path.'/adjust',[])->assertForbidden();
    $this->putJson($path,['published'=>false,'revision'=>1]+$this->rules)->assertForbidden();
    $actor->forceFill(['assigned_listing_ids'=>[$this->listing->id+99],'custom_permissions'=>['grant'=>['export_rewards','adjust_points','configure_rewards']]])->save();
    $this->actingAs($actor->fresh())->getJson($path.'/activity?customer='.$this->buyer->id)->assertNotFound();
    $this->getJson($path.'/export')->assertForbidden();
    $actor->forceFill(['assigned_listing_ids'=>[$this->listing->id]])->save();
    $this->actingAs($actor->fresh())->getJson($path.'/activity?customer='.$this->buyer->id)->assertOk()->assertJsonPath('data.points',null);
    $actor->forceFill(['assigned_listing_ids'=>[]])->save();
    $this->actingAs($actor->fresh())->getJson($path)->assertOk()->assertJsonPath('data.access.configure',in_array($role,['provider_supervisor','facility_admin']))
        ->assertJsonPath('data.access.adjust',$role==='facility_admin');
})->with(['facility_admin','provider_supervisor','staff','provider_viewer']);

it('keeps the card contribution separate from credit and points on a mixed refund',function(){
    $sale=($this->sale)(2);
    $sale->payments()->update(['status'=>'paid']);
    $sale->update(['payment_status'=>'fully_paid']);
    $next=($this->sale)(3,true);
    $next->forceFill(['loyalty_policy'=>['provider_rule_id'=>1]])->save();
    $card=$next->payments()->first();
    $card->update(['method'=>'online','status'=>'paid','amount'=>65]);
    $credit=$card->replicate();
    $credit->forceFill(['payment_id'=>'mixed_credit','method'=>'account_credit','amount'=>30])->save();
    $next->update(['payment_status'=>'fully_paid']);
    expect(\App\Services\RewardSettlement::forPayment($card))->toMatchArray(['original'=>10000,'net'=>9500,'credit'=>3000,'card'=>6500,'discount'=>500]);
    $read = fn () => $this->rewards->statement($this->buyer,$this->venue->business_id,'QAR');
    $card->update(['status'=>'refunded']);
    expect($read())->toMatchArray(['reversed'=>65,'restored'=>68,'points'=>98]);
    $credit->update(['status'=>'refunded']);
    expect($read())->toMatchArray(['reversed'=>95,'restored'=>100,'points'=>100]);
});
