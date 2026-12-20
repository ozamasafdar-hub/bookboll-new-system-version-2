<?php

use App\Models\Booking;
use App\Models\Business;
use App\Models\BusinessMembership;
use App\Models\City;
use App\Models\ClassProgram;
use App\Models\HostedGame;
use App\Models\User;
use App\Models\Venue;
use App\Support\ServiceRuleOverrides as Rules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Nnjeim\World\Models\Country;
use Nnjeim\World\Models\State;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->freezeSecond();
    foreach (['super_admin','provider_admin','admin'] as $role) Role::findOrCreate($role,'web');
    $this->admin = User::factory()->create(['status'=>'active'])->assignRole('super_admin');
    $this->owner = User::factory()->create(['status'=>'active'])->assignRole('provider_admin');
    $this->country = Country::create(['name'=>'Rules Country','iso2'=>'ZQ','iso3'=>'ZQA','phone_code'=>'0','region'=>'Asia','subregion'=>'Asia','status'=>1]);
    $state = State::create(['name'=>'Rules State','country_id'=>$this->country->id,'country_code'=>'ZQA']);
    $this->city = City::create(['name'=>'Rules City','country_id'=>$this->country->id,'country_code'=>'ZQA','state_id'=>$state->id,'status'=>1]);
    $this->business = Business::create(['name'=>'Rules Business','username'=>'rules-business','owner_id'=>$this->owner->id,'country_id'=>$this->country->id,'plan'=>'free','status'=>'active']);
    BusinessMembership::create(['business_id'=>$this->business->id,'user_id'=>$this->owner->id,'role'=>'owner','scope'=>'all','status'=>'active']);
    $this->pool = courtPool(2,['court'=>['max'=>1]]);
    $this->venue = $this->pool['listings']['court']->venue;
    $this->venue->forceFill(['business_id'=>$this->business->id,'owner_user_id'=>$this->owner->id,'city_id'=>$this->city->id,'country_id'=>$this->country->id])->save();
    $this->url = '/api/admin/service-rules';
    $this->actingAs($this->admin,'sanctum');
});

it('isolates simultaneous overrides by scope AND target even when numeric IDs coincide',function(){
    $first = $this->business;
    $second = Business::create(['name'=>'Second club','username'=>'second-club','owner_id'=>User::factory()->create()->id,'plan'=>'free','status'=>'active']);
    $a = ['booking_hold_minutes'=>16,'membership_checkout_notice'=>'First club','event_join_notice'=>'First event'];
    $b = ['booking_hold_minutes'=>18,'membership_checkout_notice'=>'Second club','event_join_notice'=>'Second event'];
    $this->postJson($this->url,ruleBatch($this,'business',$a))->assertOk();
    $this->business = $second;
    $this->postJson($this->url,ruleBatch($this,'business',$b))->assertOk();
    expect(Rules::venue($this->venue))->toMatchArray($a);
    $program = (new ClassProgram)->forceFill(['operator_type'=>'provider','operating_business_id'=>$first->id])->setRelation('venue',null);
    expect(Rules::membership($program)['membership_checkout_notice'])->toBe('First club');
    $program->operating_business_id = $second->id;
    expect(Rules::membership($program)['membership_checkout_notice'])->toBe('Second club');
    $game = (new HostedGame)->setRelation('eventVenue',$this->venue);
    expect(Rules::event($game)['event_join_notice'])->toBe('First event');

    $defaults = \App\Support\BookingPolicies::published();
    foreach (['country','city'] as $scope) {
        $this->postJson($this->url,ruleBatch($this,$scope,$a))->assertOk();
        $id = $this->$scope->id;
        $different = [$scope=>$id+9000000];
        expect(Rules::resolve($different)['rules'])->toBe($defaults);
        $other = $scope === 'city' ? 'country' : 'city';
        expect(Rules::resolve($different + [$other=>$id])['sources']['event_join_notice'])->not->toBe($scope);
    }
    $this->actingAs($this->owner,'sanctum')->getJson($this->url)
        ->assertOk()->assertJsonPath('data.rules.membership_checkout_notice','First club');
});

it('can withdraw a scheduled change without deleting the approval or altering live terms', function () {
    $batch = ruleBatch($this,'city',['trial_cancel_policy'=>'Scheduled trial'],[
        'start'=>now('UTC')->addHours(3)->format('Y-m-d\TH:i:s\Z'),
    ]);
    $this->postJson($this->url,$batch)->assertOk();
    $url = $this->url.'?scope=city&target='.$this->city->id;
    $id = $this->getJson($url)->assertOk()->assertJsonPath('data.approvals.0.value','Scheduled trial')->json('data.approvals.0.id');
    $this->postJson($this->url,['scope'=>'city','target'=>$this->city->id,'changes'=>[
        ['key'=>'trial_cancel_policy','action'=>'cancel','expected'=>$id],
    ]])->assertOk();
    $this->travel(4)->hours();
    $this->getJson($url)->assertJsonCount(0,'data.approvals')->assertJsonPath('data.sources.trial_cancel_policy','platform');
    $this->assertDatabaseHas(Rules::TABLE,['id'=>$id,'approved_by'=>$this->admin->id,'revoked_by'=>$this->admin->id]);
});

it('uses the selected venue for city inheritance and applies business changes across venues', function () {
    $other = Venue::create(['name'=>'Second','status'=>'active','owner_user_id'=>$this->owner->id,'country_id'=>$this->country->id]);
    $this->postJson($this->url,ruleBatch($this,'country',['event_hold_minutes'=>18]))->assertOk();
    $this->postJson($this->url,ruleBatch($this,'city',['event_hold_minutes'=>17]))->assertOk();
    $this->postJson($this->url,ruleBatch($this,'business',['trial_cancel_policy'=>'Club trial']))->assertOk();
    foreach ([[$this->venue,17],[$other,18]] as [$venue,$hold]) {
        $this->getJson($this->url.'?scope=business&target='.$this->business->id.'&venue='.$venue->id)
            ->assertOk()->assertJsonPath('data.rules.event_hold_minutes',$hold)
            ->assertJsonPath('data.rules.trial_cancel_policy','Club trial');
    }
});

function ruleBatch($test, string $scope, array $values, array $extra = [])
{
    $changes = [];
    foreach ($values as $key=>$value) $changes[] = ['key'=>$key,'value'=>$value,'action'=>'set','expected'=>null];
    return ['scope'=>$scope,'target'=>$test->$scope->id,'changes'=>$changes] + $extra;
}

it('resolves all three modules per field and uses the venue instead of the visitor location',function(){
    foreach (['country','city','business'] as $level) {
        $this->getJson($this->url.'?lookup='.$level.'&q=Rules')->assertOk()->assertJsonPath('data.options.0.id',$this->$level->id);
    }
    $this->postJson($this->url,ruleBatch($this,'country',[
        'booking_hold_minutes'=>21,'event_hold_minutes'=>22,'cancellation_hours'=>72,'event_join_notice'=>'National',
        'membership_checkout_notice'=>'National membership','trial_cancel_policy'=>'Trial',
    ]))->assertOk();
    $this->postJson($this->url,ruleBatch($this,'city',[
        'event_hold_minutes'=>27,'cancellation_hours'=>24,'event_join_notice'=>'Local','trial_cancel_policy'=>'Local trial',
    ]))->assertOk();
    $this->postJson($this->url,ruleBatch($this,'business',[
        'cancellation_hours'=>0,'membership_checkout_notice'=>'','event_join_notice'=>'Club','deposit_payment_timeout_minutes'=>8,
    ]))->assertOk();
    $result = $this->getJson($this->url.'?scope=business&target='.$this->business->id)
        ->assertOk()->assertJsonPath('data.sources.event_hold_minutes','city')->assertJsonPath('data.rules.cancellation_hours',0)
        ->assertJsonPath('data.parents.cancellation_hours',24)->assertJsonPath('data.sources.booking_hold_minutes','country')
        ->assertJsonPath('data.approvals.0.by',$this->admin->name)->json('data');
    $this->getJson('/api/marketplace/listings/'.$this->pool['listings']['court']->id)
        ->assertOk()->assertJsonPath('data.detail.holdMinutes',21)->assertJsonPath('data.detail.serviceRules.cancellation_hours',0)
        ->assertJsonMissingPath('data.detail.serviceRules.payment_timeout_grace_minutes')->assertJsonMissingPath('data.detail.serviceRules.approvals');
    $program = (new ClassProgram)->forceFill(['operator_type'=>'provider','operating_business_id'=>$this->business->id])->setRelation('venue',$this->venue);
    expect(Rules::membership($program))->toMatchArray(['membership_checkout_notice'=>'','trial_cancel_policy'=>'Local trial']);
    $program->operator_type = 'bookboll';
    expect(Rules::membership($program)['membership_checkout_notice'])->toBe('National membership');
    $game = (new HostedGame)->setRelation('eventVenue',$this->venue);
    expect(Rules::event($game)['event_join_notice'])->toBe('Club');
    $event = \App\Support\TransactionTerms::event($this->venue, ['game_date'=>'2027-07-01', 'start_time'=>'12:00']);
    expect($event['values']['event_join_notice'])->toBe('Club')
        ->and($event['sources']['event_hold_minutes'])->toBe('city')
        ->and($event['values']['event_credit_hours'])->toBe(48)
        ->and($event['sources']['event_credit_hours'])->toBe('platform');
    $game->setRelation('eventVenue',null)->forceFill(['city_id'=>$this->city->id]);
    expect(Rules::event($game)['event_join_notice'])->toBe('Local');
    $expires = $this->postJson('/api/lock-slot',['listing_id'=>$this->pool['listings']['court']->id,'date'=>$this->pool['date'],
        'hold_purpose'=>'event','start_time'=>'20:00','end_time'=>'20:30'])->assertOk()->json('data.locked_until');
    expect(\Carbon\Carbon::parse($expires)->timestamp)->toBe(now()->addMinutes(27)->timestamp);
    $booking = Booking::create(['user_id'=>$this->owner->id,'venue_id'=>$this->venue->id,'date'=>now()->addDay()->toDateString(),
        'start_time'=>'20:00','end_time'=>'21:00','status'=>BookingStatus::CONFIRMED,'subtotal'=>45,'total_price'=>45]);
    $checkout = \App\Support\CustomerServiceTerms::checkout($this->venue, [
        ['date'=>$booking->date,'start_time'=>'20:00'], ['date'=>$booking->date,'start_time'=>'21:00'],
    ], 'online_payment');
    expect($checkout['rules'])->toHaveCount(4)->not->toHaveKey('payment_timeout_grace_minutes')
        ->and($checkout['deadlines'])->toHaveCount(2)
        ->and($checkout['deadlines'][0]['deadline'])->toContain('20:00')
        ->and($checkout['deadlines'][1]['deadline'])->toContain('21:00');
    $this->postJson($this->url,['scope'=>'business','target'=>$this->business->id,'changes'=>[
        ['key'=>'cancellation_hours','action'=>'inherit','expected'=>$result['own']['cancellation_hours']],
    ]])->assertOk();
    expect(Rules::venue($this->venue)['cancellation_hours'])->toBe(24)
        ->and($booking->fresh()->creation_context['refundable_window']['hours'])->toBe(0)
        ->and($booking->fresh()->creation_context['payment_minutes'])->toBe(8);
    $terms = $booking->fresh()->financial_context['service_terms'];
    expect($terms['values']['cancellation_hours'])->toBe(0)
        ->and($terms['sources']['booking_hold_minutes'])->toBe('country')
        ->and($terms['sources']['cancellation_hours'])->toBe('business')
        ->and($terms['override_ids']['cancellation_hours'])->toEqual($result['own']['cancellation_hours'])
        ->and($terms['override_ids']['booking_hold_minutes'])->toBeGreaterThan(0)
        ->and($terms['version'])->not->toBe(\App\Support\TransactionTerms::booking($this->venue)['version']);
    $this->venue->forceFill(['timezone_override'=>'Pacific/Auckland'])->save();
    $booking->refresh()->forceFill(['payment_method'=>'online_payment'])->saveQuietly();
    $deadline = $checkout['deadlines'][0]['deadline'];
    expect(\App\Support\CustomerServiceTerms::booking($booking))->toContain($deadline);
    $docs = app(\App\Services\CustomerDocuments::class);
    $doc = $docs->issue($booking)->document;
    $html = view('documents.show', ['doc'=>$doc, 'd'=>$docs->display($doc), 'notice'=>null, 'pdf'=>false, 'nonce'=>'test'])->render();
    expect(substr_count($html, $deadline))->toBe(1);
    expect($doc->snapshot['details']['Cancellation'])->toContain($deadline)
        ->and(\App\Services\ServiceNotices::bookingSummary($booking))->toContain($deadline)
        ->and($docs->bytes($doc))->toStartWith('%PDF');
});

it('activates and expires scheduled changes on exact UTC boundaries without touching other markets',function(){
    $this->postJson($this->url,ruleBatch($this,'country',['event_join_notice'=>'Parent']))->assertOk();
    $batch = ruleBatch($this,'city',['event_join_notice'=>'Temporary'],[
        'start'=>now('UTC')->addHour()->format('Y-m-d\TH:i:s\Z'),'end'=>now('UTC')->addHours(2)->format('Y-m-d\TH:i:s\Z'),
    ]);
    $this->postJson($this->url,$batch)->assertOk();
    $this->postJson($this->url,$batch)->assertStatus(409);
    expect(Rules::venue($this->venue)['event_join_notice'])->toBe('Parent');
    $this->travel(1)->hours();
    expect(Rules::venue($this->venue)['event_join_notice'])->toBe('Temporary')
        ->and(Rules::resolve(['country'=>$this->country->id])['rules']['event_join_notice'])->toBe('Parent');
    $this->travel(1)->hours();
    expect(Rules::venue($this->venue)['event_join_notice'])->toBe('Parent');
    $this->postJson($this->url,$batch)->assertUnprocessable();
});

it('limits providers to their own venue rules and rejects forbidden keys and stale writes atomically',function(){
    $batch = ruleBatch($this,'business',['event_hold_minutes'=>29]);
    $this->postJson($this->url,$batch)->assertOk();
    $this->postJson($this->url,ruleBatch($this,'business',['cancellation_hours'=>36,'event_hold_minutes'=>24]))->assertStatus(409);
    foreach ([['event_credit_hours'=>0],['payment_timeout_grace_minutes'=>4],['event_hold_minutes'=>0],['event_join_notice'=>str_repeat('a',501)]] as $values) {
        $this->postJson($this->url,ruleBatch($this,'country',$values))->assertUnprocessable();
    }
    expect(DB::table(Rules::TABLE)->count())->toBe(1);
    $this->actingAs($this->owner,'sanctum')->getJson($this->url)->assertOk()
        ->assertJsonPath('data.rules.event_hold_minutes',29)->assertJsonPath('data.can_edit',false)
        ->assertJsonMissingPath('data.approvals')->assertJsonMissingPath('data.rules.payment_timeout_grace_minutes');
    $this->getJson($this->url.'?lookup=business')->assertForbidden();
    $this->getJson($this->url.'?venue=99999999')->assertForbidden();
    $this->postJson($this->url,$batch)->assertForbidden();
});
