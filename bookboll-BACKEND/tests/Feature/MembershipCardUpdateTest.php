<?php

use App\Models\{Business, BusinessWalletEntry, ClassProgram, MembershipCardSetup, MembershipCollection, Payment, ProviderMember, User, Venue};
use App\Services\{AutomaticMembershipBilling, MembershipCardUpdates, MembershipCheckoutGateway, StripeService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Stripe\{ApiRequestor, Event};
use Stripe\HttpClient\ClientInterface;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['app.frontend_url'=>'https://bookboll-marketplace-preview.up.railway.app']);
    $this->buyer = User::factory()->create(['status'=>'active']);
    $this->owner = User::factory()->create(['status'=>'active']);
    $this->business = Business::create(['owner_id'=>$this->owner->id,'name'=>'Card Club','username'=>'card-club','status'=>'active']);
    $venue = Venue::create(['owner_user_id'=>$this->owner->id,'business_id'=>$this->business->id,'name'=>'Hall','status'=>'active']);
    $this->program = ClassProgram::create(['owner_user_id'=>$this->owner->id,'mapped_owner_user_id'=>$this->owner->id,'venue_id'=>$venue->id,'name'=>'Three instalments','status'=>'active']);
    $this->member = ProviderMember::create(['program_id'=>$this->program->id,'name'=>'Buyer','starts_on'=>today()->toDateString(),'ends_on'=>today()->addMonths(3)->toDateString(),
        'status'=>'active','billing_interval'=>'monthly','agreed_fee'=>80,'currency'=>'QAR','created_by'=>$this->buyer->id]);
    $this->sub = ['id'=>'sub_target','customer'=>'cus_shared','livemode'=>false,'status'=>'active','default_payment_method'=>'pm_old',
        'current_period_end'=>now()->addMonth()->timestamp,'cancel_at'=>now()->addMonths(3)->timestamp];
    $this->contract = MembershipCollection::create(['reference'=>(string)Str::uuid(),'program_id'=>$this->program->id,'business_id'=>$this->business->id,
        'member_id'=>$this->member->id,'customer_id'=>$this->buyer->id,'title'=>'Three instalments','channel'=>'marketplace','interval'=>'monthly','currency'=>'QAR',
        'amount_minor'=>8000,'status'=>'subscribed','stripe_subscription_id'=>'sub_target','terms'=>['sale_quote'=>['regular_amount'=>80,'first_amount'=>80,'offer_cycles'=>0]],
        'billing_state'=>['stripe_customer'=>'cus_shared','status'=>'active','period_end'=>$this->sub['current_period_end'],'cancel_at'=>$this->sub['cancel_at'],'trial_end'=>0,'term_end'=>0]]);
    $this->member->update(['automatic_contract_id'=>$this->contract->id]);
    $this->sub['metadata']=['source'=>'member_subscription','reference'=>$this->contract->reference];
    $this->path='/api/marketplace/my-online-memberships/'.$this->member->id.'/card-setup';
    $this->gateway=Mockery::mock(MembershipCheckoutGateway::class);
    app()->instance(MembershipCheckoutGateway::class,$this->gateway);
    $this->gateway->shouldReceive('subscription')->with('sub_target')->andReturnUsing(fn()=>$this->sub)->byDefault();
    $this->sessions = new ArrayObject();
    $this->gateway->shouldReceive('createCardSetup')->andReturnUsing(function ($customer,$currency,$metadata,$return) {
        expect($customer)->toBe('cus_shared')->and($currency)->toBe('QAR');
        $id='cs_test_'.str_replace('-','',$metadata['reference']);
        $this->sessions[$id]=['id'=>$id,'status'=>'open','mode'=>'setup','customer'=>$customer,'livemode'=>false,
            'metadata'=>$metadata,'url'=>'https://checkout.stripe.com/c/pay/'.$id,'return'=>$return];
        return $this->sessions[$id];
    })->byDefault();
    $this->gateway->shouldReceive('cardSetup')->andReturnUsing(fn($id)=>$this->sessions[$id])->byDefault();
    $this->actingAs($this->buyer);
});

function startMembershipCard($test,array $input=[]): MembershipCardSetup
{
    $body=$input+['request_id'=>(string)Str::uuid(),'consent_future_charges'=>true];
    $test->postJson($test->path,$body)->assertOk();
    return MembershipCardSetup::where('reference',$body['request_id'])->sole();
}

function confirmMembershipCard($test,$record,array $input=[])
{
    return $test->postJson($test->path.'/'.$record->reference.'/confirm',$input);
}

function completeMembershipCard($test,$record): void
{
    $session=$test->sessions[$record->session_id]; $session['status']='complete';
    $session['setup_intent']=['id'=>'seti_valid','customer'=>'cus_shared','livemode'=>false,'status'=>'succeeded','usage'=>'off_session',
        'metadata'=>$session['metadata'],'payment_method'=>['id'=>'pm_replacement','customer'=>'cus_shared','type'=>'card','livemode'=>false,
            'card'=>['brand'=>'visa','last4'=>'4242']]];
    $test->sessions[$record->session_id]=$session;
}

function membershipCardEvent($test,$record): void
{
    $session=$test->sessions[$record->session_id];
    app(StripeService::class)->handleWebhookEvent(Event::constructFrom(['type'=>'checkout.session.completed','data'=>['object'=>[
        'id'=>$session['id'],'object'=>'checkout.session','metadata'=>$session['metadata']]]]));
}

it('applies only the explicitly consented subscription card on return or signed event, preserving due invoices, dates and wallet', function (bool $viaWebhook) {
    $this->sub['status']=$viaWebhook ? 'past_due' : 'active';
    $before = $this->contract->billing_state;
    $second=$this->contract->replicate(['reference','stripe_subscription_id','member_id']);
    $second->reference=(string)Str::uuid(); $second->stripe_subscription_id='sub_other'; $second->save();
    $record=startMembershipCard($this,$viaWebhook ? ['brand_owner'=>(string)$this->owner->id] : []);
    $return=$this->sessions[$record->session_id]['return'];
    parse_str(parse_url($return,PHP_URL_QUERY),$query);
    expect($query['member'])->toEqual($this->member->id)->and($query['card_setup'])->toBe($record->reference)
        ->and($query['b'] ?? null)->toBe($viaWebhook?'card-club':null)->and($record->consent_version)->toBe('membership-future-charges-v1')
        ->and($record->consented_at)->not->toBeNull()->and(AutomaticMembershipBilling::presentation($this->contract)['can_change_payment_card'])->toBeTrue();
    startMembershipCard($this,['request_id'=>$record->reference]);
    expect($this->sessions)->toHaveCount(1);
    confirmMembershipCard($this,$record)->assertOk()->assertJsonPath('data.status','open');
    completeMembershipCard($this,$record);
    $this->gateway->shouldReceive('updateSubscriptionCard')->once()->with('sub_target','pm_replacement',$record->reference)
        ->andReturn(array_replace($this->sub,['default_payment_method'=>'pm_replacement']));
    if ($viaWebhook) membershipCardEvent($this,$record);
    confirmMembershipCard($this,$record)->assertOk()->assertJsonPath('data.status','applied')->assertJsonPath('data.card_last4','4242')->assertJsonPath('data.card_brand','visa');
    membershipCardEvent($this,$record);
    confirmMembershipCard($this,$record,['cancelled'=>true])->assertOk()->assertJsonPath('data.status','applied');
    expect($this->contract->fresh()->billing_state)->toEqual($before)->and($second->fresh()->billing_state)->toEqual($before)
        ->and(MembershipCollection::count())->toBe(2)->and(Payment::count())->toBe(0)->and(BusinessWalletEntry::count())->toBe(0)
        ->and($this->member->charges()->count())->toBe(0);
})->with([false,true]);

it('requires affirmative consent and the authenticated member on a matching storefront for creation and confirmation', function () {
    $body=['request_id'=>(string)Str::uuid(),'consent_future_charges'=>true];
    $this->postJson($this->path,['request_id'=>$body['request_id']])->assertUnprocessable();
    $this->postJson($this->path,array_replace($body,['consent_future_charges'=>false]))->assertUnprocessable();
    $this->postJson($this->path,$body+['brand_owner'=>'other'])->assertNotFound();
    $this->actingAs($this->owner)->postJson($this->path,$body)->assertNotFound();
    $this->actingAs($this->buyer);
    $record=startMembershipCard($this);
    confirmMembershipCard($this,$record,['brand_owner'=>'other'])->assertNotFound();
    $this->actingAs($this->owner); confirmMembershipCard($this,$record)->assertNotFound();
    $this->gateway->shouldNotReceive('updateSubscriptionCard');
});

it('retains the saved card when setup is cancelled, expires, becomes stale, or the contract ends', function (string $scenario) {
    $record=startMembershipCard($this);
    $this->gateway->shouldNotReceive('updateSubscriptionCard');
    if ($scenario==='cancelled') {
        confirmMembershipCard($this,$record,['cancelled'=>true])->assertOk()->assertJsonPath('data.status','cancelled');
    } elseif ($scenario==='expired') {
        $s=$this->sessions[$record->session_id]; $s['status']='expired'; $this->sessions[$record->session_id]=$s;
        confirmMembershipCard($this,$record)->assertOk()->assertJsonPath('data.status','expired');
    } elseif ($scenario==='newer setup') {
        startMembershipCard($this);
    } elseif ($scenario==='changed externally') {
        $this->sub['default_payment_method']='pm_newer';
    } elseif ($scenario==='ended') {
        $this->sub['status']='canceled';
    } else {
        $this->sub['current_period_end']=$this->sub['cancel_at'];
    }
    completeMembershipCard($this,$record);
    membershipCardEvent($this,$record);
    $expected=match ($scenario) {'cancelled','expired'=>$scenario,'ended','last period'=>'ended',default=>'superseded'};
    confirmMembershipCard($this,$record)->assertOk()->assertJsonPath('data.status',$expected);
    expect($record->fresh()->applied_at)->toBeNull();
})->with(['cancelled','expired','newer setup','changed externally','ended','last period']);

it('rejects mismatched Stripe setup identities, incomplete authentication or unsupported saved cards', function (string $field, $value) {
    $record=startMembershipCard($this);
    completeMembershipCard($this,$record);
    $session=$this->sessions[$record->session_id];
    data_set($session,$field,$value); $this->sessions[$record->session_id]=$session;
    $this->gateway->shouldNotReceive('updateSubscriptionCard');
    confirmMembershipCard($this,$record)->assertConflict();
    expect($record->fresh()->applied_at)->toBeNull();
})->with([
    ['customer','cus_other'], ['metadata.subscription','sub_other'], ['setup_intent.customer','cus_other'],
    ['setup_intent.status','requires_action'], ['setup_intent.usage','on_session'], ['setup_intent.metadata.reference','wrong'],
    ['setup_intent.payment_method.customer','cus_other'], ['setup_intent.payment_method.type','us_bank_account'], ['setup_intent.livemode',true],
]);

it('offers card changes only for future automatic billing and sends a setup-only Checkout and one subscription-scoped update', function () {
    expect(MembershipCardUpdates::eligible(['status'=>'trialing','period_end'=>200,'cancel_at'=>0]))->toBeTrue()
        ->and(MembershipCardUpdates::eligible(['status'=>'past_due','period_end'=>200,'cancel_at'=>300]))->toBeTrue()
        ->and(MembershipCardUpdates::eligible(['status'=>'canceled','period_end'=>200,'cancel_at'=>0]))->toBeFalse()
        ->and(MembershipCardUpdates::eligible(['status'=>'active','period_end'=>300,'cancel_at'=>300]))->toBeFalse();
    $this->sub['current_period_end']=$this->sub['cancel_at'];
    $this->postJson($this->path,['request_id'=>(string)Str::uuid(),'consent_future_charges'=>true])->assertConflict();
    expect(MembershipCardSetup::count())->toBe(0);
    config(['preview.enabled'=>false,'preview.workspace'=>false,'services.stripe.secret'=>'sk_test_fixture']);
    $prior=ApiRequestor::httpClient(); $http=Mockery::mock(ClientInterface::class);
    $metadata=['source'=>'membership_card_setup','reference'=>'ref_test','contract'=>'contract_test','subscription'=>'sub_target'];
    $return='https://market.example/my-memberships?member=1&card_setup=ref_test';
    $http->shouldReceive('request')->twice()->andReturnUsing(function ($method,$url,$headers,$params) use ($return,$metadata) {
        expect($method)->toBe('post');
        if (str_ends_with($url,'/checkout/sessions')) {
            expect($params['mode'])->toBe('setup')->and($params['customer'])->toBe('cus_shared')->and($params['metadata'])->toEqual($metadata)
                ->and($params['setup_intent_data']['metadata'])->toEqual($metadata)->and($params['cancel_url'])->toBe($return.'&card_setup_cancelled=1')
                ->and($params)->not->toHaveKey('line_items')->and($headers)->toContain('Idempotency-Key: membership-card-setup:ref_test');
            return [json_encode(['id'=>'cs_test_1','object'=>'checkout.session','status'=>'open']),200,[]];
        }
        expect(parse_url($url,PHP_URL_PATH))->toBe('/v1/subscriptions/sub_target')->and($params)->toBe(['default_payment_method'=>'pm_replacement'])
            ->and($headers)->toContain('Idempotency-Key: membership-card-apply:ref_test');
        return [json_encode(['id'=>'sub_target','object'=>'subscription','default_payment_method'=>'pm_replacement']),200,[]];
    });
    ApiRequestor::setHttpClient($http);
    try {
        $gateway=new MembershipCheckoutGateway;
        $gateway->createCardSetup('cus_shared','QAR',$metadata,$return);
        $gateway->updateSubscriptionCard('sub_target','pm_replacement','ref_test');
    } finally { ApiRequestor::setHttpClient($prior); }
});

