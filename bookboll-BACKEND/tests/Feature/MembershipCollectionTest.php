<?php

use App\Models\Business;
use App\Models\BusinessWalletDebt;
use App\Models\BusinessWalletEntry;
use App\Models\ClassProgram;
use App\Models\MembershipCollection;
use App\Models\Payment;
use App\Models\ProviderMember;
use App\Models\ProviderMemberPayment;
use App\Models\ProviderMemberPlan;
use App\Models\User;
use App\Models\Venue;
use App\Services\BookbollEarnings;
use App\Services\MembershipCheckoutGateway;
use App\Services\MembershipCollections;
use App\Services\ProviderMemberLedger;
use App\Services\StripeService;
use App\Support\PaymentReportRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Stripe\ApiRequestor;
use Stripe\Event;
use Stripe\HttpClient\ClientInterface;

uses(RefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    foreach (['provider_admin', 'customer'] as $role) {
        Role::findOrCreate($role, 'web');
    }
    $this->owner = User::factory()->create(['status' => 'active']);
    $this->owner->assignRole('provider_admin');
    $this->buyer = User::factory()->create(['status' => 'active']);
    $this->buyer->assignRole('customer');
    $this->business = Business::create(['owner_id' => $this->owner->id, 'name' => 'Member club', 'username' => 'member-club', 'status' => 'active']);
    $venue = Venue::create(['business_id' => $this->business->id, 'owner_user_id' => $this->owner->id, 'name' => 'Court', 'status' => 'active']);
    $this->program = ClassProgram::create(['name' => 'Junior club', 'venue_id' => $venue->id, 'owner_user_id' => (string) $this->owner->id,
        'mapped_owner_user_id' => $this->owner->id, 'status' => 'active', 'currency' => 'QAR', 'monthly_price' => 100, 'is_draft' => false,
        'approval_status' => 'approved', 'show_on_marketplace' => true, 'show_on_provider_site' => true, 'contact_phone' => '+97440000000', 'billing_interval' => 'monthly']);
    $this->gateway = Mockery::mock(MembershipCheckoutGateway::class);
    app()->instance(MembershipCheckoutGateway::class, $this->gateway);
    $this->publicPath = '/api/marketplace/programs/'.$this->program->uuid.'/purchase';
});

function membershipSession($order, $settled = true, $paid = true): array
{
    $metadata = ['source' => 'member_dues', 'reference' => $order->reference];
    if (($order->terms['stripe_terms_version'] ?? 0) >= 1) $metadata['terms_fingerprint'] = $order->terms['sale_quote']['fingerprint'];
    return ['id' => $order->session_id, 'metadata' => $metadata, 'status' => $paid ? 'complete' : 'open',
        'currency' => 'qar', 'amount_total' => $order->amount_minor, 'payment_status' => $paid ? 'paid' : 'unpaid', 'payment_intent' => ['id' => 'pi_test_member', 'status' => 'succeeded',
            'latest_charge' => ['id' => 'ch_test_member', 'created' => now()->timestamp, 'currency' => 'qar', 'amount_captured' => $order->amount_minor, 'paid' => true, 'captured' => true,
                'balance_transaction' => $settled ? ['id' => 'txn_test_member', 'currency' => 'aud', 'amount' => 4200, 'fee' => 213, 'net' => 3987] : null]]];
}

function membershipOpen($t)
{
    $t->gateway->shouldReceive('create')->once()->andReturn(['id' => 'cs_test_member', 'url' => 'https://checkout.stripe.com/test-member']);
}

function membershipMember($t)
{
    $member = ProviderMember::create(['program_id' => $t->program->id, 'name' => 'Cash member', 'currency' => 'QAR', 'starts_on' => now()->toDateString(),
        'agreed_fee' => 100, 'billing_interval' => 'monthly', 'status' => 'active', 'created_by' => $t->owner->id]);

    return app(ProviderMemberLedger::class)->sync($member);
}

function membershipPromo($t, string $payer='provider', array $extra=[]): \App\Models\Promocode
{
    return \App\Models\Promocode::create($extra + ['code'=>strtoupper(uniqid('MEM')),'description'=>'First membership payment',
        'status'=>'active','applicable_to'=>'program','program_ids'=>[$t->program->id],'discount_type'=>'percentage','discount_value'=>20,
        'recipient'=>$payer,'owner_user_id'=>$payer==='provider'?$t->owner->id:null,'payment_methods'=>'online_only',
        'currency'=>'QAR','channels'=>['marketplace','site']]);
}

it('allocates a first membership promotion once using actual settlement and preserves the regular renewal price', function (string $payer, string $channel) {
    $promo=membershipPromo($this,$payer);
    $query=['promocode'=>$promo->code];
    if ($channel==='provider_site') $query['brand_owner']=(string)$this->owner->id;
    $quote=$this->actingAs($this->buyer)->getJson('/api/marketplace/programs/'.$this->program->uuid.'/billing-quote?'.http_build_query($query))->assertOk()->json('data');
    $net=$payer==='provider'?8000:9000; $fee=$payer==='provider'?800:0;
    expect($quote['promotion_snapshot'])->toMatchArray(['customer_minor'=>$net,'fee_minor'=>$fee,'provider_minor'=>$net-$fee,'funded_by'=>$payer]);
    membershipOpen($this);
    $this->postJson($this->publicPath,$query+['request_id'=>(string)Str::uuid(),'accepted_terms'=>true,'terms_fingerprint'=>$quote['fingerprint']])->assertOk();
    $order=MembershipCollection::sole();
    expect($order->amount_minor)->toBe($net)->and($promo->fresh()->used_count)->toBe(1);
    $this->gateway->shouldReceive('retrieve')->andReturn(membershipSession($order));
    $service=app(MembershipCollections::class);
    expect($service->refresh($order))->toBe('paid')->and($service->refresh($order))->toBe('paid');
    $payment=Payment::sole(); $member=ProviderMember::sole();
    expect($payment->financial_context['promotion_snapshot'])->toMatchArray($quote['promotion_snapshot'])
        ->and((int)$payment->ownedAllocations()->sum('amount_minor'))->toBe($net)
        ->and((int)BusinessWalletEntry::sum('amount_minor'))->toBe(4200-213-($payer==='provider'?420:0))
        ->and(ProviderMemberPayment::sole()->platform_fee_minor)->toBe($fee)
        ->and((float)$member->agreed_fee)->toBe(100.0)->and((float)$member->charges()->sole()->amount)->toBe((float)($net/100))
        ->and(\App\Models\PromocodeRedemption::where('promocode_id',$promo->id)->count())->toBe(1);
    $this->travel(32)->days();
    app(ProviderMemberLedger::class)->sync($member);
    expect((float)$member->charges()->latest('id')->first()->amount)->toBe(100.0);
})->with(['provider','bookboll'])->with(['marketplace','provider_site']);

it('uses the independent membership operator for promo funding and routes owned membership income only to Bookboll', function () {
    $this->program->forceFill(['operator_type'=>'bookboll','operating_business_id'=>null])->save();
    $promo=membershipPromo($this,'bookboll');
    $quote=$this->actingAs($this->buyer)->getJson('/api/marketplace/programs/'.$this->program->uuid.'/billing-quote?promocode='.$promo->code)->assertOk()->json('data');
    expect($quote['promotion_snapshot'])->toMatchArray(['operator'=>'bookboll','customer_minor'=>8000,'bookboll_minor'=>8000,'provider_minor'=>0,'fee_minor'=>0])
        ->and($quote['promotion_snapshot']['owner']['business_id'])->toBeNull();
    membershipOpen($this);
    $this->postJson($this->publicPath,['promocode'=>$promo->code,'request_id'=>(string)Str::uuid(),'accepted_terms'=>true,'terms_fingerprint'=>$quote['fingerprint']])->assertOk();
    $order=MembershipCollection::sole();
    $this->gateway->shouldReceive('retrieve')->andReturn(membershipSession($order));
    app(MembershipCollections::class)->refresh($order);
    expect($order->fresh()->business_id)->toBeNull()->and(BusinessWalletEntry::count())->toBe(0)
        ->and(Payment::sole()->ownedAllocations()->count())->toBe(0)->and(ProviderMemberPayment::sole()->platform_fee_minor)->toBe(0)
        ->and(Payment::sole()->processing_cost['payer'])->toBe('bookboll');
});

it('keeps unknown membership checkout outcomes held and only reuses the exact plan and channel', function () {
    $promo=membershipPromo($this,'provider',['usage_limit'=>1,'per_user_limit'=>1]);
    $url='/api/marketplace/programs/'.$this->program->uuid.'/billing-quote?promocode='.$promo->code;
    $quote=$this->actingAs($this->buyer)->getJson($url)->assertOk()->json('data');
    $consent=['promocode'=>$promo->code,'accepted_terms'=>true,'terms_fingerprint'=>$quote['fingerprint']];
    $ref=(string)Str::uuid();
    $this->gateway->shouldReceive('create')->once()->andThrow(new RuntimeException('Unknown transport result'));
    try { app(MembershipCollections::class)->purchase($this->program,$this->buyer,null,$ref,null,$consent); } catch (RuntimeException $e) { expect($e->getMessage())->toBe('Unknown transport result'); }
    expect($promo->fresh()->used_count)->toBe(1)->and(MembershipCollection::sole()->status)->toBe('open');
    $this->getJson($url)->assertOk()->assertJsonPath('data.fingerprint',$quote['fingerprint']);
    $this->getJson($url.'&brand_owner='.$this->owner->id)->assertUnprocessable();
    $plan=ProviderMemberPlan::create(['program_id'=>$this->program->id,'name'=>'Other plan','amount'=>100,'currency'=>'QAR','interval'=>'monthly','active'=>true,'public_sale'=>true,'created_by'=>$this->owner->id]);
    $this->getJson($url.'&plan_id='.$plan->id)->assertUnprocessable();
    $other=User::factory()->create(['status'=>'active']);
    $this->actingAs($other)->actingAs($other,'sanctum')->getJson($url)->assertUnprocessable();
    $this->gateway->shouldReceive('create')->once()->andReturn(['id'=>'cs_retry','url'=>'https://checkout.stripe.com/retry']);
    expect(app(MembershipCollections::class)->purchase($this->program,$this->buyer,null,$ref,null,$consent))->toBe('https://checkout.stripe.com/retry');
    $order=MembershipCollection::sole();
    expect($promo->fresh()->used_count)->toBe(1);
    $session=membershipSession($order,false,false);$session['status']='expired';
    $this->gateway->shouldReceive('retrieve')->andReturn($session);
    app(MembershipCollections::class)->refresh($order);app(MembershipCollections::class)->refresh($order);
    expect($promo->fresh()->used_count)->toBe(0)->and(\Illuminate\Support\Facades\DB::table('membership_promotion_reservations')->sole()->status)->toBe('released');
});

it('accepts the authenticated bearer customer on the public membership promo quote endpoint', function () {
    $promo=membershipPromo($this,'provider');
    $token=$this->buyer->createToken('membership-quote')->plainTextToken;
    $this->withToken($token)->getJson('/api/marketplace/programs/'.$this->program->uuid.'/billing-quote?promocode='.$promo->code)
        ->assertOk()->assertJsonPath('data.promotion_snapshot.funded_by','provider');
});

it('reverses only the paid membership promotion shares on partial and full refunds without restoring code usage', function (string $payer) {
    $promo=membershipPromo($this,$payer);
    $quote=\App\Support\MembershipPromotion::quote($this->program,\App\Support\MembershipBillingQuote::for($this->program,null,false),$this->buyer,$promo->code,'marketplace');
    membershipOpen($this);
    app(MembershipCollections::class)->purchase($this->program,$this->buyer,null,(string)Str::uuid(),null,
        ['promocode'=>$promo->code,'accepted_terms'=>true,'terms_fingerprint'=>$quote['fingerprint']]);
    $order=MembershipCollection::sole();$session=membershipSession($order);
    $this->gateway->shouldReceive('retrieve')->andReturn($session);
    app(MembershipCollections::class)->refresh($order);
    $payment=Payment::sole();$net=$order->amount_minor;
    $charge=$session['payment_intent']['latest_charge']+['amount'=>$net];
    $charge['amount_refunded']=$net/2;$charge['refunds']['data']=[['id'=>'re_half','amount'=>$net/2,'status'=>'succeeded']];
    $ledger=app(\App\Services\MembershipWalletLedger::class);
    $ledger->reconcile($payment,$charge);$ledger->reconcile($payment,$charge);
    expect((int)BusinessWalletEntry::sum('amount_minor'))->toBe(($payer==='provider'?3780:4200)/2-213)
        ->and((float)ProviderMemberPayment::sole()->reversed_amount)->toBe((float)($net/200));
    $charge['amount_refunded']=$net;$charge['refunds']['data'][]=['id'=>'re_rest','amount'=>$net/2,'status'=>'succeeded'];
    $ledger->reconcile($payment,$charge);$ledger->reconcile($payment,$charge);
    expect((int)BusinessWalletEntry::sum('amount_minor'))->toBe(-213)
        ->and((float)ProviderMemberPayment::sole()->reversed_amount)->toBe((float)($net/100))
        ->and($promo->fresh()->used_count)->toBe(1)
        ->and(\Illuminate\Support\Facades\DB::table('membership_promotion_reservations')->sole()->status)->toBe('redeemed');
})->with(['provider','bookboll']);

it('rejects membership promo scope currency and offer stacking before starting checkout', function () {
    $promo=membershipPromo($this,'provider');
    $url='/api/marketplace/programs/'.$this->program->uuid.'/billing-quote?promocode='.$promo->code;
    $this->actingAs($this->buyer)->getJson($url)->assertOk();
    $promo->update(['currency'=>'AUD']);$this->getJson($url)->assertUnprocessable();
    $promo->update(['currency'=>'QAR','program_ids'=>[999999]]);$this->getJson($url)->assertUnprocessable();
    $promo->update(['program_ids'=>[$this->program->id],'channels'=>['site']]);$this->getJson($url)->assertUnprocessable();
    $promo->update(['channels'=>['marketplace'],'owner_user_id'=>$this->buyer->id]);$this->getJson($url)->assertUnprocessable();
    $promo->update(['owner_user_id'=>$this->owner->id]);
    $this->program->update(['listing_details'=>['promotion'=>'offer','offer_price'=>80]]);$this->getJson($url)->assertUnprocessable();
    $this->program->update(['listing_details'=>['promotion'=>'trial','trial_days'=>7]]);$this->getJson($url.'&start_trial=1')->assertUnprocessable();
    expect(MembershipCollection::count())->toBe(0)->and($promo->fresh()->used_count)->toBe(0);
});

it('discounts only the first automatic membership invoice and never a recurring renewal', function () {
    $this->program->update(['listing_details'=>['billing_mode'=>'automatic']]);
    $promo=membershipPromo($this,'provider');
    $q=$this->actingAs($this->buyer)->getJson('/api/marketplace/programs/'.$this->program->uuid.'/billing-quote?promocode='.$promo->code)->assertOk()->json('data');
    expect($q['offer_cycles'])->toBe(1);
    membershipOpen($this);
    $this->postJson($this->publicPath,['request_id'=>(string)Str::uuid(),'promocode'=>$promo->code,'accepted_terms'=>true,'terms_fingerprint'=>$q['fingerprint']])->assertOk();
    $contract=MembershipCollection::sole();$start=now()->timestamp;$end=now()->addMonthNoOverflow()->timestamp;
    $sub=['id'=>'sub_promo','status'=>'active','start_date'=>$start,'current_period_end'=>$end,'latest_invoice'=>'in_promo',
        'metadata'=>['source'=>'member_subscription','reference'=>$contract->reference,'terms_fingerprint'=>$q['fingerprint']],
        'items'=>['data'=>[['price'=>['currency'=>'qar','unit_amount'=>10000]]]]];
    $invoice=['id'=>'in_promo','currency'=>'qar','subscription'=>'sub_promo','status'=>'paid','amount_due'=>8000,'amount_paid'=>8000,
        'billing_reason'=>'subscription_create','lines'=>['data'=>[['type'=>'subscription','period'=>['start'=>$start,'end'=>$end]]]],
        'payment_intent'=>membershipSession($contract)['payment_intent']];
    $this->gateway->shouldReceive('subscription')->with('sub_promo')->andReturnUsing(function () use (&$sub) {return $sub;});
    $this->gateway->shouldReceive('invoice')->with('in_promo')->andReturnUsing(function () use (&$invoice) {return $invoice;});
    $billing=app(\App\Services\AutomaticMembershipBilling::class);
    expect($billing->invoice('in_promo'))->toBe('paid')->and($billing->invoice('in_promo'))->toBe('paid');
    expect(ProviderMemberPayment::sole()->platform_fee_minor)->toBe(800)->and($promo->fresh()->used_count)->toBe(1);
    $sub['latest_invoice']='in_regular';$sub['current_period_end']=now()->addMonthsNoOverflow(2)->timestamp;
    $regular=$invoice;$regular['id']='in_regular';$regular['billing_reason']='subscription_cycle';$regular['amount_due']=$regular['amount_paid']=10000;
    $regular['lines']['data'][0]['period']=['start'=>$end,'end'=>$sub['current_period_end']];
    $regular['payment_intent']['id']='pi_regular';$regular['payment_intent']['latest_charge']['id']='ch_regular';
    $regular['payment_intent']['latest_charge']['amount_captured']=10000;
    $regular['payment_intent']['latest_charge']['balance_transaction']['id']='txn_regular';
    $this->gateway->shouldReceive('invoice')->with('in_regular')->andReturn($regular);
    expect($billing->invoice('in_regular'))->toBe('paid')->and($billing->invoice('in_regular'))->toBe('paid');
    $receipt=Payment::latest('id')->first();
    expect((float)$receipt->amount)->toBe(100.0)->and($receipt->financial_context)->not->toHaveKey('promotion_snapshot')
        ->and(ProviderMemberPayment::latest('id')->first()->platform_fee_minor)->toBe(1000)
        ->and(\App\Models\PromocodeRedemption::where('promocode_id',$promo->id)->count())->toBe(1)
        ->and((int)BusinessWalletEntry::sum('amount_minor'))->toBe(7134);
});

it('keeps an automatic membership promotion reserved until its initial invoice is confirmed void', function () {
    $this->program->update(['listing_details'=>['billing_mode'=>'automatic']]);
    $promo=membershipPromo($this,'provider',['usage_limit'=>1]);
    $q=\App\Support\MembershipPromotion::quote($this->program,\App\Support\MembershipBillingQuote::for($this->program,null,false),$this->buyer,$promo->code,'marketplace');
    membershipOpen($this);
    app(MembershipCollections::class)->purchase($this->program,$this->buyer,null,(string)Str::uuid(),null,
        ['promocode'=>$promo->code,'accepted_terms'=>true,'terms_fingerprint'=>$q['fingerprint']]);
    $contract=MembershipCollection::sole();
    $sub=['id'=>'sub_unpaid_promo','status'=>'canceled','start_date'=>now()->timestamp,'current_period_end'=>now()->addMonth()->timestamp,'latest_invoice'=>'in_unpaid_promo',
        'metadata'=>['source'=>'member_subscription','reference'=>$contract->reference,'terms_fingerprint'=>$q['fingerprint']],
        'items'=>['data'=>[['price'=>['currency'=>'qar','unit_amount'=>10000]]]]];
    $invoice=['id'=>'in_unpaid_promo','currency'=>'qar','subscription'=>$sub['id'],'status'=>'open','amount_due'=>8000,'amount_paid'=>0,'billing_reason'=>'subscription_create'];
    $this->gateway->shouldReceive('subscription')->with($sub['id'])->andReturn($sub);
    $this->gateway->shouldReceive('invoice')->with($invoice['id'])->andReturnUsing(function () use (&$invoice) {return $invoice;});
    $billing=app(\App\Services\AutomaticMembershipBilling::class);
    $billing->invoice($invoice['id']);
    expect($promo->fresh()->used_count)->toBe(1);
    $invoice['status']='void';$billing->invoice($invoice['id']);$billing->invoice($invoice['id']);
    expect($promo->fresh()->used_count)->toBe(0)->and(Payment::count())->toBe(0)
        ->and(\Illuminate\Support\Facades\DB::table('membership_promotion_reservations')->sole()->status)->toBe('released');
});

it('settles each storefront payment once with a ten percent fee and the actual Stripe charge', function ($channel, $interval) {
    $this->program->update(['billing_interval' => $interval]);
    membershipOpen($this);
    $data = ['request_id' => (string) Str::uuid(), 'amount' => 1, 'fee_rate' => 0];
    if ($channel === 'provider_site') {
        $data['brand_owner'] = (string) $this->owner->id;
    }
    $this->actingAs($this->buyer)->postJson($this->publicPath, $data)->assertOk()->assertJsonPath('data.url', 'https://checkout.stripe.com/test-member');
    $order = MembershipCollection::sole();
    expect($order->amount_minor)->toBe(10000)->and($order->channel)->toBe($channel);
    $this->gateway->shouldReceive('retrieve')->andReturn(membershipSession($order, false), membershipSession($order), membershipSession($order));
    $service = app(MembershipCollections::class);
    expect($service->refresh($order))->toBe('settling')->and(BusinessWalletEntry::count())->toBe(0);
    expect($service->refresh($order))->toBe('paid');
    $event = Event::constructFrom(['type' => 'checkout.session.completed', 'data' => ['object' => ['id' => $order->session_id,
        'object' => 'checkout.session', 'metadata' => ['source' => 'member_dues', 'reference' => $order->reference]]]]);
    app(StripeService::class)->handleWebhookEvent($event);
    expect(ProviderMemberPayment::count())->toBe(1)->and(ProviderMemberPayment::sole()->platform_fee_minor)->toEqual(1000)
        ->and(ProviderMember::sole()->billing_interval)->toBe(in_array($interval, ['session', 'term', 'package', 'day']) ? 'once' : $interval)
        ->and(BusinessWalletEntry::where('type', 'platform_fee')->value('amount_minor'))->toEqual(-420)
        ->and(BusinessWalletEntry::where('type', 'processing_fee')->value('amount_minor'))->toEqual(-213)
        ->and((int) BusinessWalletEntry::sum('amount_minor'))->toBe(3567)->and(BusinessWalletEntry::count())->toBe(3);
    $payment = Payment::with('ownedAllocations')->sole()->toArray();
    expect($payment['processing_cost']['source'])->toBe('Stripe Balance Transaction API')
        ->and($payment['processing_cost']['stripe_net_minor'])->toBe(3987)
        ->and(BusinessWalletEntry::where('type','online_payment')->value('channel'))->toBe($channel==='provider_site'?'site':'marketplace');
    $report = collect(PaymentReportRules::rows([$payment]))->keyBy('category');
    expect($report->get('provider_membership_fee')['amount'])->toEqual(10)
        ->and($report->get('provider_online')['amount'])->toEqual(90)
        ->and($report->get('provider_online')['processing_cost']['amount_minor'])->toBe(507);
})->with(['marketplace', 'provider_site'])->with(['weekly', 'monthly', 'yearly', 'session', 'term', 'package', 'day']);

it('links the wallet, payment, customer and member to the same storefront receipt', function ($channel) {
    membershipOpen($this);
    $input=['request_id'=>(string) Str::uuid()];
    if ($channel==='provider_site') $input['brand_owner']=(string)$this->owner->id;
    $this->actingAs($this->buyer)->postJson($this->publicPath,$input)->assertOk();
    $order=MembershipCollection::sole();
    $this->gateway->shouldReceive('retrieve')->andReturn(membershipSession($order));
    expect(app(MembershipCollections::class)->refresh($order))->toBe('paid');
    $order->refresh();
    $entry=BusinessWalletEntry::where('type','online_payment')->sole();
    $wallet='/api/admin/business-wallets/'.$entry->wallet_id;
    $this->actingAs($this->owner)->withHeader('from','admin-web')->getJson('/api/admin/provider-members/'.$order->member_id)
        ->assertOk()->assertJsonPath('data.contact.customer_id',$this->buyer->id)
        ->assertJsonPath('data.payments.0.payment_id',$order->payment_id)->assertJsonPath('data.payments.0.wallet_record.id',$entry->id);
    $this->getJson($wallet.'/entries/'.$entry->id.'/records')->assertOk()->assertJsonPath('data.member_id',$order->member_id)
        ->assertJsonPath('data.program_id',$this->program->id)->assertJsonPath('data.customer_id',$this->buyer->id);
    $this->getJson('/api/admin/business-wallets/for-payment/'.$order->payment_id)->assertOk()->assertJsonPath('data.wallet.entry',$entry->id);
    $this->getJson($wallet.'/entries?statement=1&entry_id='.$entry->id)->assertOk()->assertJsonPath('data.entries.data.0.id',$entry->id)
        ->assertJsonPath('data.entries.data.0.source_payment_id',$order->payment_id);
    $this->getJson('/api/admin/payments/'.$order->payment_id.'/details')->assertOk()->assertJsonPath('data.records.member_id',$order->member_id)
        ->assertJsonPath('data.document.receipt_id',ProviderMemberPayment::sole()->id);
    $docPath='/api/admin/provider-members/'.$order->member_id.'/payments/'.ProviderMemberPayment::sole()->id.'/receipt/document';
    $link=$this->postJson($docPath,['action'=>'link'])->assertOk()->json('data.url');
    $this->get($link)->assertOk()->assertSee('Membership receipt');
    $this->get($link.'/pdf')->assertOk()->assertHeader('Content-Type','application/pdf');
    expect(\App\Models\CustomerDocument::where('kind','payment')->where('source_id',$order->payment_id)
        ->where('customer_id',$this->buyer->id)->exists())->toBeTrue();
})->with(['marketplace','provider_site']);

it('only shows venue directions from a valid pin on a visible membership for the matching storefront', function () {
    $this->program->update(['listing_details' => ['promotion' => 'trial', 'trial_days' => 7]]);
    $venue = $this->program->venue;
    $venue->update(['maps_url' => 'https://example.test/legacy', 'latitude' => 0, 'longitude' => 37.5]);
    $details = '/api/marketplace/programs/'.$this->program->uuid;
    $account = '/api/marketplace/my-online-memberships';
    $directions = 'https://www.google.com/maps/search/?api=1&query=0.0000000,37.5000000';
    $brand = '?brand_owner='.$this->owner->id;
    $this->getJson($details)->assertOk()->assertJsonPath('data.location.directions_url', $directions);
    $quote = $this->actingAs($this->buyer)->getJson($details.'/billing-quote?start_trial=1')->assertOk()->json('data');
    $this->postJson($details.'/trial', ['accepted_terms' => true, 'terms_fingerprint' => $quote['fingerprint']])->assertOk();
    $this->getJson($account)->assertOk()->assertJsonPath('data.memberships.0.directions_url', $directions);
    $this->getJson($account.'?brand_owner=another')->assertOk()->assertJsonCount(0, 'data.memberships');

    $this->program->update(['show_on_marketplace' => false]);
    $this->getJson($details)->assertNotFound();
    $this->getJson($account)->assertOk()->assertJsonPath('data.memberships.0.listing_visible', false)
        ->assertJsonPath('data.memberships.0.directions_url', null);
    $this->getJson($account.$brand)->assertOk()->assertJsonPath('data.memberships.0.directions_url', $directions);
    $venue->update(['longitude' => null]);
    $this->getJson($details.$brand)->assertOk()->assertJsonPath('data.location.directions_url', null)->assertDontSee('example.test/legacy');
    $this->getJson($account.$brand)->assertOk()->assertJsonPath('data.memberships.0.directions_url', null)->assertDontSee('example.test/legacy');
});

it('discards unusable historical membership venue coordinates', function () {
    foreach ([[null, 35], [0, 0], [91, 5], [55, -181], ['invalid', 22]] as [$lat, $lng]) {
        expect((new Venue(['latitude' => $lat, 'longitude' => $lng]))->directionsUrl())->toBeNull();
    }
});

it('starts one trial across storefronts, allows cancellation and never collects funds for trial access', function () {
    $this->program->update(['listing_details'=>['promotion'=>'trial','trial_days'=>7,'pause_mode'=>'disabled']]);
    $trial = '/api/marketplace/programs/'.$this->program->uuid.'/trial';
    $prefix = '/api/marketplace/programs/'.$this->program->uuid;
    $quote = $this->actingAs($this->buyer)->getJson($prefix.'/billing-quote?start_trial=1')->assertOk()->json('data');
    $consent = ['accepted_terms'=>true,'terms_fingerprint'=>$quote['fingerprint']];
    $this->postJson($trial)->assertConflict();
    $this->postJson($trial, ['accepted_terms'=>false,'terms_fingerprint'=>$quote['fingerprint']])->assertConflict();
    expect(ProviderMember::count())->toBe(0);
    $this->postJson($trial, $consent)->assertOk();
    $this->postJson($trial, $consent+['brand_owner'=>(string)$this->owner->id])->assertOk();
    $member = ProviderMember::sole();
    expect($member->ends_on)->toBe(now()->addDays(6)->toDateString())->and(Payment::count())->toBe(0)->and(BusinessWalletEntry::count())->toBe(0);
    $path = '/api/marketplace/my-online-memberships';
    $this->getJson($path)->assertOk()->assertJsonPath('data.memberships.0.trial',true);
    $this->postJson($path.'/'.$member->id.'/state',['action'=>'pause'])->assertUnprocessable();
    $this->actingAs($this->owner)->postJson($path.'/'.$member->id.'/state',['action'=>'cancel'])->assertNotFound();
    $this->actingAs($this->buyer)->postJson($path.'/'.$member->id.'/state',['action'=>'cancel'])->assertOk();
    $this->postJson($trial, $consent)->assertConflict();
    expect(ProviderMember::sole()->status)->toBe('cancelled');
});

it('charges the standard-plan offer and applies the access and cancellation terms saved at checkout', function () {
    $this->program->update(['listing_details'=>['promotion'=>'offer','offer_price'=>80,'duration_count'=>2,'duration_unit'=>'months','cancel_mode'=>'period_end','pause_mode'=>'allowed','session_count'=>1]]);
    membershipOpen($this);
    $this->actingAs($this->buyer)->postJson($this->publicPath,['request_id'=>(string) Str::uuid()])->assertOk();
    $o = MembershipCollection::sole();
    expect($o->amount_minor)->toBe(8000);
    $this->program->update(['listing_details'=>[]]);
    $this->gateway->shouldReceive('retrieve')->andReturn(membershipSession($o));
    app(MembershipCollections::class)->refresh($o);
    $m = ProviderMember::sole();
    expect((float)$m->agreed_fee)->toBe(80.0)->and($m->ends_on)->toBe(now()->addMonthsNoOverflow(2)->subDay()->toDateString())
        ->and(ProviderMemberPayment::sole()->platform_fee_minor)->toEqual(800);
    $m->attendance()->create(['attended_on'=>now()->toDateString(),'session'=>'First','status'=>'present','recorded_by'=>$this->owner->id]);
    $m->checkSessionLimit(['session'=>'First']);
    expect(fn()=>$m->checkSessionLimit(['session'=>'Second']))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
    $path = '/api/marketplace/my-online-memberships/'.$m->id.'/state';
    foreach (['pause','resume','cancel'] as $action) $this->postJson($path,['action'=>$action])->assertOk();
    expect($m->fresh()->ends_on)->toBe($m->charges()->first()->period_end);
});

it('records offline collections and voids without wallet charges', function () {
    $member = membershipMember($this);
    $path = '/api/admin/provider-members/'.$member->id.'/payments';
    $this->assertDatabaseCount('business_wallet_debts', 0);
    $body = ['request_id' => (string) Str::uuid(), 'charge_id' => $member->charges()->sole()->id, 'amount' => 25, 'method' => 'cash', 'paid_on' => now()->toDateString()];
    $this->actingAs($this->owner)->postJson($path, $body)->assertOk();
    $this->postJson($path, $body)->assertOk();
    expect(BusinessWalletDebt::count())->toBe(0);
    $this->postJson($path.'/'.ProviderMemberPayment::sole()->id.'/void', ['reason' => 'Duplicate receipt'])->assertOk();
    expect(BusinessWalletDebt::whereNull('voided_at')->count())->toBe(0);
});

it('preserves the resolved membership fee at checkout through later rate changes and repeated settlement', function ($channel, $rate, $source) {
    $this->business->forceFill(['website_commission_rate'=>7.5, 'marketplace_commission_rate'=>12])->save();
    $this->program->venue->forceFill(['marketplace_commission_rate'=>8])->save();
    if ($channel === 'dashboard') $this->program->forceFill(['membership_collection_commission_rate'=>0])->save();
    membershipOpen($this);
    if ($channel === 'dashboard') {
        $member = membershipMember($this);
        $this->actingAs($this->owner)->postJson('/api/admin/provider-members/'.$member->id.'/online-link', ['charge_id'=>$member->charges()->sole()->id])
            ->assertOk()->assertJsonPath('data.fee_rate',0);
    } else {
        $data = $channel === 'provider_site' ? ['brand_owner'=>(string)$this->owner->id] : [];
        $this->actingAs($this->buyer)->postJson($this->publicPath, $data+['request_id'=>(string)Str::uuid()])->assertOk();
    }
    $order = MembershipCollection::sole();
    $rules = $order->terms['service_terms'];
    expect($rules['module'])->toBe('membership')->and($rules['targets']['business'])->toEqual($this->business->id)
        ->and($rules['sources']['trial_cancel_policy'])->toBe('platform');
    $this->program->venue->forceFill(['timezone_override'=>'Pacific/Honolulu'])->save();
    $this->program->forceFill(['marketplace_commission_rate'=>25,'website_commission_rate'=>26])->save();
    $pi = membershipSession($order)['payment_intent'];
    app(MembershipCollections::class)->settle($order, $pi);
    app(MembershipCollections::class)->settle($order, $pi);
    $receipt = ProviderMemberPayment::sole();
    $fee = (int) round(100 * $rate);
    expect((float)$receipt->platform_fee_rate)->toBe((float)$rate)->and($receipt->platform_fee_source)->toBe($source)
        ->and((int)$receipt->platform_fee_minor)->toBe($fee)
        ->and(Payment::sole()->financial_context['fee_minor'])->toBe($fee)
        ->and(Payment::sole()->financial_context['terms_version'])->toBe($rules['version'])
        ->and($order->fresh()->terms['service_terms'])->toEqual($rules)
        ->and((int)BusinessWalletEntry::where('type','platform_fee')->sum('amount_minor'))->toBe(-(int)round(42*$rate))
        ->and((int)BusinessWalletEntry::where('type','processing_fee')->sum('amount_minor'))->toBe(-213);
})->with([['marketplace',8,'venue'],['provider_site',7.5,'business'],['dashboard',0,'listing']]);

it('ignores retired offline collection rates even from older dashboards', function () {
    $member = membershipMember($this);
    $path = '/api/admin/provider-members/'.$member->id.'/payments';
    $body = ['charge_id'=>$member->charges()->sole()->id, 'amount'=>40, 'method'=>'bank_transfer', 'paid_on'=>now()->toDateString()];
    $this->business->forceFill(['offline_commission_rate'=>5.5])->save();
    $first = $body + ['request_id'=>(string)Str::uuid()];
    $this->actingAs($this->owner)->postJson($path,$first+['expected_offline_fee_rate'=>4])->assertOk();
    expect(ProviderMemberPayment::count())->toBe(1);
    $this->postJson($path,$first+['expected_offline_fee_rate'=>5.5])->assertOk();
    $this->program->forceFill(['offline_commission_rate'=>0])->save();
    $this->postJson($path,$first)->assertOk();
    $this->postJson($path,$body+['request_id'=>(string)Str::uuid()])->assertOk();
    $this->assertDatabaseHas('provider_member_payments',['request_id'=>$first['request_id'],'platform_fee_rate'=>0,'platform_fee_minor'=>0,'platform_fee_source'=>'no_fee']);
    $this->assertDatabaseHas('provider_member_payments',['platform_fee_rate'=>0,'platform_fee_minor'=>0,'platform_fee_source'=>'no_fee']);
    expect(BusinessWalletDebt::count())->toBe(0);
});

it('applies signed membership link points before collection fees and reduces dues only on settlement',function(){
    $this->program->venue->forceFill(['business_id'=>$this->business->id,'operator_type'=>'provider','currency_override'=>'QAR'])->save();
    \Illuminate\Support\Facades\DB::table('provider_reward_rules')->insert([
        'business_id'=>$this->business->id,'currency'=>'QAR','revision'=>1,'published'=>true,
        'created_by'=>$this->owner->id,'created_at'=>now(),
        'rules'=>json_encode(array_replace(\App\Services\ProviderRewardRules::DEFAULTS,['memberships'=>true,'discount_units'=>20])),
    ]);
    $member=membershipMember($this);
    $member->update(['email'=>$this->buyer->email]);
    $charge=$member->charges()->sole();
    $rewards=app(\App\Services\ProviderRewards::class);
    $first=MembershipCollection::create(['reference'=>(string)Str::uuid(),'customer_id'=>$this->buyer->id,
        'channel'=>'marketplace','business_id'=>$this->business->id,'program_id'=>$this->program->id,
        'title'=>'Club','currency'=>'QAR','amount_minor'=>10000,'interval'=>'monthly','status'=>'paid','terms'=>[]]);
    $payment=\App\Models\Payment::forceCreate(['payment_id'=>'MEM-'.$first->id,'source_type'=>'membership','date'=>now(),
        'user_id'=>$this->buyer->id,'amount'=>100,'currency'=>'QAR','type'=>'full','method'=>'online','status'=>'paid']);
    $first->update(['payment_id'=>$payment->id]);
    $rewards->record($rewards->quote($this->buyer,$this->program,'QAR',10000,true),[$first->id=>10000],false);
    $service=app(\App\Services\MembershipCollections::class);
    $order=$service->periodOrder($member,$charge->id,$this->owner->id);
    $offer=$rewards->periodOffer($order,$this->buyer);
    expect($offer['discount_minor'])->toBe(2000);
    membershipOpen($this);
    $path='/api/membership-payment/'.$order->reference.'/checkout';
    $this->actingAs($this->buyer,'sanctum')->postJson($path,['provider_reward'=>$offer['proof']])->assertOk();
    expect($order->refresh()->amount_minor)->toBe(8000)->and($charge->fresh()->amount)->toEqual(100);
    $this->gateway->shouldReceive('retrieve')->andReturn(membershipSession($order));
    $service->refresh($order);
    expect($charge->fresh()->amount)->toEqual(80)->and($member->payments()->sole()->platform_fee_minor)->toBe(400)
        ->and($rewards->statement($this->buyer,$this->business->id,'QAR')['points'])->toBe(80);
});

it('shares one online checkout per period and prevents duplicate cash collection', function () {
    $member = membershipMember($this);
    $charge = $member->charges()->sole();
    $path = '/api/admin/provider-members/'.$member->id;
    membershipOpen($this);
    $response = $this->actingAs($this->owner)->postJson($path.'/online-link', ['charge_id' => $charge->id])->assertOk();
    $order = MembershipCollection::sole();
    $scan = '/api/membership-pay/'.$order->reference;
    $response->assertJsonPath('data.qr_url', rtrim(config('app.url'), '/').$scan);
    $this->get($scan)->assertRedirect(\App\Support\StorefrontUrl::path('/pay-membership').'#reference='.$order->reference);
    $this->gateway->shouldReceive('retrieve')->andReturn(membershipSession($order, false, false), membershipSession($order));
    $this->postJson($path.'/online-link', ['charge_id' => $charge->id])->assertOk();
    $this->postJson($path.'/payments', ['charge_id' => $charge->id, 'request_id' => (string) Str::uuid(), 'amount' => 100, 'method' => 'cash', 'paid_on' => now()->toDateString()])->assertConflict();
    $this->get('/api/membership-receipts/'.$order->reference)->assertOk()->assertSee('Payment received');
    $this->get($scan)->assertRedirect('/api/membership-receipts/'.$order->reference);
    $this->getJson($path)->assertOk()
        ->assertJsonPath('data.payments.0.collection_origin.channel','provider_dashboard')
        ->assertJsonPath('data.payments.0.collection_origin.link_creator_id',$this->owner->id)
        ->assertJsonPath('data.payments.0.collection_origin.customer_id',null);
    expect(ProviderMember::count())->toBe(1)->and(ProviderMemberPayment::sole()->method)->toBe('stripe');
    expect(\App\Support\StoredPaymentAllocationCheck::inspect())->toBe(['checked_receipts'=>1,'invalid_receipts'=>0]);
    $order->update(['terms'=>null]);
    expect(\App\Support\StoredPaymentAllocationCheck::inspect()['invalid_receipts'])->toBe(0);
    $receipt = ProviderMemberPayment::sole();
    $receipt->update(['platform_fee_minor' => $receipt->platform_fee_minor + 1]);
    $issues = [];
    $result = \App\Support\StoredPaymentAllocationCheck::inspect(function ($kind, $id) use (&$issues) {
        $issues[$id] = $kind;
    });
    $paymentId = $order->fresh()->payment_id;
    expect($result['invalid_receipts'])->toBe(1)->and($issues)->toBe([$paymentId=>'membership_fee']);
    $receipt->decrement('platform_fee_minor');
    $order->refresh()->update(['payment_id'=>null]);
    $issues = [];
    $result = \App\Support\StoredPaymentAllocationCheck::inspect(function ($kind, $id) use (&$issues) {
        $issues[$id] = $kind;
    });
    expect($result['invalid_receipts'])->toBe(1)->and($issues)->toBe([$paymentId=>'membership_order_missing']);
    $order->update(['payment_id'=>$paymentId]);
    $this->postJson($path.'/payments/'.ProviderMemberPayment::sole()->id.'/void', ['reason' => 'Void'])->assertUnprocessable();
});

it('collects an existing recurring member’s next period at the plan price and converts a partial offline fee', function () {
    app(\App\Services\BusinessWalletLedger::class)->wallet($this->business->id,'QAR');
    $plan = ProviderMemberPlan::create(['program_id' => $this->program->id, 'name' => 'Weekly training', 'amount' => 80,
        'currency' => 'QAR', 'interval' => 'weekly', 'public_sale' => false, 'active' => true, 'created_by' => $this->owner->id]);
    $m = membershipMember($this);
    $offline = ['request_id' => (string) Str::uuid(), 'charge_id' => $m->charges()->sole()->id, 'amount' => 25, 'method' => 'cash', 'paid_on' => now()->toDateString()];
    $path = '/api/admin/provider-members/'.$m->id.'/payments';
    $this->actingAs($this->owner)->postJson($path, $offline)->assertOk();
    $cashReceipt = ProviderMemberPayment::where('method', 'cash')->sole();
    expect($cashReceipt->platform_fee_minor)->toBe(0);
    // Exercise conversion and reversal of an outstanding historical fee.
    $cashReceipt->update(['platform_fee_minor'=>100,'platform_fee_rate'=>4]);
    BusinessWalletDebt::create(['business_id'=>$this->business->id,'event_key'=>'member-offline:'.$cashReceipt->id,'type'=>'membership_fee','currency'=>'QAR','amount_minor'=>100]);
    $this->getJson('/api/admin/business-wallets')->assertOk()->assertJsonPath('data.pending_debts.0.member_id', $m->id)
        ->assertJsonPath('data.pending_debts.0.receipt_id', $cashReceipt->id);
    $this->travel(5)->seconds();
    $this->gateway->shouldReceive('create')->twice()->andReturnUsing(fn ($order) => ['id' => 'cs_test_'.$order->id, 'url' => 'https://checkout.stripe.com/example']);
    $this->actingAs($this->buyer);
    $this->postJson($this->publicPath, ['request_id' => (string) Str::uuid(), 'plan_id' => $plan->id])->assertNotFound();
    $plan->update(['public_sale' => true]);
    $this->postJson($this->publicPath, ['request_id' => (string) Str::uuid(), 'plan_id' => $plan->id])->assertOk();
    $first = MembershipCollection::sole();
    expect($first->amount_minor)->toBe(8000);
    $this->gateway->shouldReceive('retrieve')->once()->andReturn(membershipSession($first));
    app(MembershipCollections::class)->refresh($first);
    $first->refresh();
    $debt = BusinessWalletDebt::sole()->fresh();
    expect($debt->wallet_entry_id)->not->toBeNull()->and($debt->conversion['amount_minor'])->toEqual(53);
    expect(app(BookbollEarnings::class)->rows()->first()['amount_minor'])->toBe(420);
    $this->postJson($this->publicPath, ['request_id' => (string) Str::uuid(), 'plan_id' => $plan->id])->assertConflict();
    $this->travel(7)->days();
    $this->postJson($this->publicPath, ['request_id' => (string) Str::uuid(), 'plan_id' => $plan->id])->assertOk();
    $next = MembershipCollection::latest('id')->first();
    expect($next->member_id)->toBe($first->member_id)->and($next->charge_id)->not->toBe($first->charge_id)->and($next->amount_minor)->toBe(8000);
    $this->actingAs($this->owner)->postJson($path.'/'.ProviderMemberPayment::where('method', 'cash')->sole()->id.'/void', ['reason' => 'Duplicate receipt'])->assertOk();
    $feeEntry = BusinessWalletEntry::findOrFail($debt->wallet_entry_id);
    $feeRows = $this->getJson('/api/admin/business-wallets/'.$feeEntry->wallet_id.'/entries?statement=1&type=offline_fee')
        ->assertOk()->json('data.entries.data');
    expect($feeRows)->toHaveCount(2);
    foreach ($feeRows as $row) {
        expect((int) $row['receipt_member_id'])->toBe($m->id)
            ->and((int) $row['metadata']['member_payment_id'])->toBe($cashReceipt->id);
    }
    expect((int) BusinessWalletEntry::where('type', 'offline_fee')->sum('amount_minor'))->toBe(0);
});

it('keeps repeated membership views separate from the shared purchase and renewal limit', function () {
    $this->gateway->shouldReceive('create')->twice()->andReturnUsing(fn ($order) => [
        'id' => 'cs_'.$order->id, 'url' => 'https://checkout.stripe.com/period-'.$order->id,
    ]);
    $this->actingAs($this->buyer)->postJson($this->publicPath, ['request_id' => (string) Str::uuid()])->assertOk();
    $first = MembershipCollection::sole();
    $this->gateway->shouldReceive('retrieve')->once()->andReturn(membershipSession($first));
    app(MembershipCollections::class)->refresh($first);
    $this->travel(32)->days();

    $account = '/api/marketplace/my-online-memberships';
    for ($visit = 0; $visit < 14; $visit++) {
        $member = $this->getJson($account)->assertOk()->json('data.memberships.0');
    }
    $renew = $account.'/'.$member['id'].'/pay';
    $body = ['charge_id' => $member['payment_action']['charge_id'], 'request_id' => (string) Str::uuid()];
    $this->postJson($renew, $body)->assertOk()->assertHeader('X-RateLimit-Remaining', '11');

    // Both checkout entry points share twelve attempts, while account reads keep their own quota.
    for ($attempt = 0; $attempt < 11; $attempt++) {
        $this->postJson($this->publicPath, [])->assertUnprocessable();
    }
    $this->postJson($renew, $body)->assertStatus(429);
    $this->getJson($account)->assertOk();
});

it('offers a paid plan after trial expiry on each storefront without charging or renewing the trial', function ($channel) {
    $this->program->update(['billing_interval' => 'weekly', 'listing_details' => ['promotion' => 'trial', 'trial_days' => 2]]);
    $brand = $channel === 'provider_site' ? ['brand_owner' => (string) $this->owner->id] : [];
    $path = '/api/marketplace/my-online-memberships?'.http_build_query($brand + ['program' => $this->program->uuid]);
    $prefix = '/api/marketplace/programs/'.$this->program->uuid;
    $trial = $this->actingAs($this->buyer)->getJson($prefix.'/billing-quote?'.http_build_query($brand+['start_trial'=>1]))->assertOk()->json('data');
    $this->postJson($prefix.'/trial', $brand+['accepted_terms'=>true,'terms_fingerprint'=>$trial['fingerprint']])->assertOk();
    $this->getJson($path)->assertOk()->assertJsonPath('data.memberships.0.status', 'active');
    $this->travel(2)->days();
    $this->getJson($path)->assertOk()->assertJsonPath('data.memberships.0.status', 'expired')
        ->assertJsonPath('data.memberships.0.payment_action.kind', 'convert_trial');
    expect(Payment::count())->toBe(0)->and(BusinessWalletEntry::count())->toBe(0);
    membershipOpen($this);
    $purchaseBody = $brand + ['request_id'=>(string) Str::uuid(), 'accepted_terms'=>true];
    $this->postJson($this->publicPath, $purchaseBody + ['terms_fingerprint'=>$trial['fingerprint']])->assertConflict();
    $paidTerms = $this->getJson($prefix.'/billing-quote?'.http_build_query($brand))->assertOk()->json('data.fingerprint');
    $this->postJson($this->publicPath, $purchaseBody + ['terms_fingerprint'=>$paidTerms])->assertOk();
    $purchase = MembershipCollection::where('status', 'open')->sole();
    $this->gateway->shouldReceive('retrieve')->once()->andReturn(membershipSession($purchase));
    app(MembershipCollections::class)->refresh($purchase);
    $this->getJson($path)->assertOk()->assertJsonPath('data.memberships.0.status', 'converted')
        ->assertJsonPath('data.memberships.0.payment_action', null)
        ->assertJsonPath('data.memberships.1.status', 'active')->assertJsonPath('data.memberships.1.payment_action', null)
        ->assertJsonPath('data.memberships.1.next_due_on', now()->addWeek()->toDateString());
    expect($purchase->channel)->toBe($channel)->and(BusinessWalletEntry::count())->toBe(3);
})->with(['marketplace', 'provider_site']);

it('renews the exact oldest instalment on each storefront at its remaining agreed price and settles the wallet once', function ($channel) {
    \Illuminate\Support\Facades\DB::table('provider_reward_rules')->insert([
        'business_id'=>$this->business->id,'currency'=>'QAR','revision'=>1,'published'=>true,
        'created_by'=>$this->owner->id,'created_at'=>now(),
        'rules'=>json_encode(array_replace(\App\Services\ProviderRewardRules::DEFAULTS,['memberships'=>true])),
    ]);
    $plan = ProviderMemberPlan::create(['program_id' => $this->program->id, 'name' => 'Weekly training', 'amount' => 80,
        'currency' => 'QAR', 'interval' => 'weekly', 'public_sale' => true, 'active' => true, 'created_by' => $this->owner->id]);
    $this->gateway->shouldReceive('create')->twice()->andReturnUsing(fn ($order) => [
        'id' => 'cs_'.$order->id, 'url' => 'https://checkout.stripe.com/period-'.$order->id,
    ]);
    $paid = true;
    $this->gateway->shouldReceive('retrieve')->andReturnUsing(function ($session) use (&$paid) {
        $order = MembershipCollection::where('session_id', $session)->sole();
        $result = membershipSession($order, true, $paid);
        $result['payment_intent']['id'] = 'pi_'.$order->id;
        $result['payment_intent']['latest_charge']['id'] = 'ch_'.$order->id;
        $result['payment_intent']['latest_charge']['balance_transaction']['id'] = 'txn_'.$order->id;
        return $result;
    });
    $brand = $channel === 'provider_site' ? ['brand_owner' => (string) $this->owner->id] : [];
    $path = '/api/marketplace/my-online-memberships';
    $url = $path.'?'.http_build_query($brand + ['program' => $this->program->uuid]);
    $this->actingAs($this->buyer)->postJson($this->publicPath, $brand + ['request_id' => (string) Str::uuid(), 'plan_id' => $plan->id])->assertOk();
    $service = app(MembershipCollections::class);
    $first = MembershipCollection::sole();
    $service->refresh($first);
    $member = ProviderMember::sole();
    $endpoint = $path.'/'.$member->id.'/pay';
    $this->getJson($url)->assertOk()->assertJsonPath('data.memberships.0.next_amount', 80)->assertJsonPath('data.memberships.0.payment_action', null);
    $plan->update(['public_sale' => false, 'amount' => 130]);
    $this->travel(15)->days();
    $due = $this->getJson($url)->assertOk()->assertJsonPath('data.memberships.0.payment_action.kind', 'renew')
        ->assertJsonPath('data.memberships.0.payment_action.amount', 80)->json('data.memberships.0.payment_action');
    expect($due['due_on'])->toBe(now()->subDays(8)->toDateString());
    $this->actingAs($this->owner)->postJson('/api/admin/provider-members/'.$member->id.'/payments', [
        'charge_id' => $due['charge_id'], 'request_id' => (string) Str::uuid(), 'method' => 'cash', 'paid_on' => now()->toDateString(), 'amount' => 10,
    ])->assertOk();
    $body = ['charge_id' => $due['charge_id'], 'request_id' => (string) Str::uuid()] + $brand;
    $this->postJson($endpoint, $body)->assertNotFound();
    $this->actingAs($this->buyer)->postJson($endpoint, array_merge($body, ['brand_owner' => 'wrong']))->assertNotFound();
    $this->postJson($endpoint, array_merge($body, ['charge_id' => $member->charges()->max('id')]))->assertConflict();
    $this->getJson($url)->assertOk()->assertJsonPath('data.memberships.0.payment_action.amount', 70);
    $paid = false;
    $this->postJson($endpoint, $body)->assertOk();
    $renewal = MembershipCollection::where('status', 'open')->sole();
    $this->postJson($endpoint, $body)->assertOk()->assertJsonPath('data.url', $renewal->url);
    $paid = true;
    $service->refresh($renewal);
    $service->refresh($renewal);
    $statement=app(\App\Services\ProviderRewards::class)->statement($this->buyer,$this->business->id,'QAR');
    expect($statement['points'])->toBe(150)->and($statement['used'])->toBe(0)->and($statement['entries'])->toHaveCount(2);
    $renewal->refresh();
    expect(ProviderMember::count())->toBe(1)->and($renewal->amount_minor)->toBe(7000)
        ->and((int) $renewal->member_id)->toBe($member->id)->and($renewal->channel)->toBe($channel)
        ->and((int) ProviderMemberPayment::where('request_id', $renewal->reference)->sole()->platform_fee_minor)->toBe(700);
    $entries = BusinessWalletEntry::where('payment_id', $renewal->payment_id)->get()->keyBy('type');
    expect($entries)->toHaveCount(3)->and((int) $entries['processing_fee']->amount_minor)->toBe(-213)
        ->and((int) $entries['platform_fee']->amount_minor)->toBe(-420)->and((int) $entries->sum('amount_minor'))->toBe(3567);
    $this->postJson($endpoint, $body)->assertConflict();
    $this->getJson($url)->assertOk()->assertJsonPath('data.memberships.0.payment_action.due_on', now()->subDay()->toDateString())
        ->assertJsonPath('data.memberships.0.payment_action.amount', 80);
})->with(['marketplace', 'provider_site']);

it('requires current accepted terms before starting a saved card trial and reconciles failed and paid renewal invoices without duplicate wallet entries', function (string $channel) {
    $this->program->update(['listing_details' => ['billing_mode'=>'automatic','promotion'=>'trial','trial_policy'=>'auto_charge',
        'trial_months'=>3,'commitment_months'=>3,'cancel_mode'=>'period_end']]);
    $prefix = '/api/marketplace/programs/'.$this->program->uuid;
    $this->actingAs($this->buyer);
    $brand = $channel === 'provider_site' ? ['brand_owner'=>(string) $this->owner->id] : [];
    $q = $this->getJson($prefix.'/billing-quote?'.http_build_query(['start_trial'=>1]+$brand))->assertOk()->json('data');
    expect($q['first_charge_on'])->toBe(now()->addMonthsNoOverflow(3)->toDateString())->and($q['amount_due_today'])->toBe(0);
    $body = ['request_id'=>(string) Str::uuid(),'start_trial'=>true] + $brand;
    $this->postJson($prefix.'/trial')->assertUnprocessable();
    $this->postJson($this->publicPath, $body)->assertConflict();
    $this->postJson($this->publicPath, $body+['terms_fingerprint'=>str_repeat('a',64),'accepted_terms'=>true])->assertConflict();
    membershipOpen($this);
    $this->postJson($this->publicPath,$body+['terms_fingerprint'=>$q['fingerprint'],'accepted_terms'=>true])->assertOk();
    $contract = MembershipCollection::sole();
    $time = now()->timestamp;
    $end = \Carbon\CarbonImmutable::parse($q['trial_ends_at'])->timestamp;
    $sub = ['id'=>'sub_enrol','status'=>'trialing','start_date'=>$time,'trial_end'=>$end,'current_period_end'=>$end,'latest_invoice'=>'in_trial',
        'metadata'=>['source'=>'member_subscription','reference'=>$contract->reference,'terms_fingerprint'=>$q['fingerprint']],'items'=>['data'=>[['price'=>['currency'=>'qar','unit_amount'=>10000]]]]];
    $this->gateway->shouldReceive('subscription')->with('sub_enrol')->andReturnUsing(function () use (&$sub) {return $sub;});
    $this->gateway->shouldReceive('retrieve')->with('cs_test_member')->andReturn(['id'=>'cs_test_member','status'=>'complete','mode'=>'subscription',
        'metadata'=>$sub['metadata'],'subscription'=>'sub_enrol']);
    $this->gateway->shouldReceive('invoice')->with('in_trial')->andReturn(['id'=>'in_trial','subscription'=>'sub_enrol','amount_due'=>0,'currency'=>'qar']);
    $this->get('/api/membership-receipts/'.$contract->reference)->assertOk()->assertSee('free trial');
    $m = ProviderMember::sole();
    $account='/api/marketplace/my-online-memberships';
    $this->getJson($account)->assertOk()->assertJsonPath('data.memberships.0.auto_status','trialing')->assertJsonPath('data.memberships.0.payment_action',null)
        ->assertJsonPath('data.memberships.0.trial_ends_at',$q['trial_ends_at'])->assertJsonPath('data.memberships.0.auto_charge_authorized',true);
    expect($m->automatic_contract_id)->toEqual($contract->id)->and(Payment::count())->toBe(0)->and(BusinessWalletEntry::count())->toBe(0);
    $this->postJson($account.'/'.$m->id.'/state',['action'=>'pause'])->assertUnprocessable();

    $this->travelTo(\Illuminate\Support\Carbon::createFromTimestamp($end)->addMinute());
    $sub['status']='past_due';$sub['latest_invoice']='in_period';$sub['current_period_end']=now()->addMonthNoOverflow()->timestamp;
    $invoice=['id'=>'in_period','currency'=>'qar','subscription'=>'sub_enrol','status'=>'open','amount_due'=>10000,'amount_paid'=>0,
        'hosted_invoice_url'=>'https://invoice.stripe.com/i/example','lines'=>['data'=>[['type'=>'subscription','period'=>['start'=>$end,'end'=>$sub['current_period_end']]]]]];
    $this->program->forceFill(['marketplace_commission_rate'=>22, 'website_commission_rate'=>21])->save();
    $this->gateway->shouldReceive('invoice')->with('in_period')->andReturnUsing(function () use (&$invoice) {return $invoice;});
    $event=fn($type)=>Event::constructFrom(['type'=>$type,'data'=>['object'=>['object'=>'invoice','id'=>'in_period','subscription'=>'sub_enrol','subscription_details'=>['metadata'=>$sub['metadata']]]]]);
    app(StripeService::class)->handleWebhookEvent($event('invoice.payment_failed'));
    $this->getJson($account)->assertOk()->assertJsonPath('data.memberships.0.payment_action.kind','resolve_invoice')->assertJsonPath('data.memberships.0.status','paused');
    expect(BusinessWalletEntry::count())->toBe(0);
    $sub['status']='active';$invoice['status']='paid';$invoice['amount_paid']=10000;
    $invoice['payment_intent']=membershipSession($contract)['payment_intent'];
    app(StripeService::class)->handleWebhookEvent($event('invoice.paid'));
    app(StripeService::class)->handleWebhookEvent($event('invoice.payment_succeeded'));
    $this->getJson($account)->assertOk()->assertJsonPath('data.memberships.0.auto_status','active')->assertJsonPath('data.memberships.0.payment_action',null);
    expect(Payment::count())->toBe(1)->and(ProviderMemberPayment::sole()->platform_fee_minor)->toEqual(1000)
        ->and(BusinessWalletEntry::count())->toBe(3)->and((int) BusinessWalletEntry::sum('amount_minor'))->toBe(3567)
        ->and(BusinessWalletEntry::where('type','online_payment')->sole()->channel)->toBe($channel === 'provider_site' ? 'site' : 'marketplace');
    $origin = app(\App\Services\TransactionRecords::class)->receipts($this->owner,$m)->sole()['collection_origin'];
    expect($origin)->toMatchArray(['channel'=>$channel,'customer_id'=>$contract->customer_id,'subscription_invoice'=>true,'link_creator_id'=>null]);
    $next = $sub['current_period_end'];
    $sub['current_period_end'] = \Carbon\CarbonImmutable::createFromTimestamp($next)->addMonthNoOverflow()->timestamp;
    $sub['latest_invoice'] = 'in_second_period';
    $second = $invoice;
    $second['id'] = 'in_second_period';
    $second['lines']['data'][0]['period'] = ['start'=>$next, 'end'=>$sub['current_period_end']];
    $second['payment_intent']['id']='pi_second';
    $second['payment_intent']['latest_charge']['id']='ch_second';
    $second['payment_intent']['latest_charge']['created']=$next;
    $second['payment_intent']['latest_charge']['balance_transaction']=['id'=>'txn_second','currency'=>'aud','amount'=>4200,'fee'=>197,'net'=>4003];
    $this->gateway->shouldReceive('invoice')->with('in_second_period')->andReturn($second);
    $this->travelTo(\Illuminate\Support\Carbon::createFromTimestamp($next)->addMinute());
    app(\App\Services\AutomaticMembershipBilling::class)->invoice('in_second_period');
    app(\App\Services\AutomaticMembershipBilling::class)->invoice('in_second_period');
    expect(ProviderMember::count())->toBe(1)->and(Payment::count())->toBe(2)
        ->and((int) BusinessWalletEntry::where('type','platform_fee')->sum('amount_minor'))->toBe(-840)
        ->and((int) BusinessWalletEntry::where('type','processing_fee')->sum('amount_minor'))->toBe(-410)
        ->and((int) BusinessWalletEntry::sum('amount_minor'))->toBe(7150);
    $minimum=\Carbon\CarbonImmutable::createFromTimestamp($end,'UTC')->addMonthsNoOverflow(3)->timestamp;
    $this->gateway->shouldReceive('cancelSubscription')->once()->with('sub_enrol',$minimum,true,'cancel-membership:'.$contract->reference)
        ->andReturn(array_merge($sub,['cancel_at'=>$minimum]));
    $this->postJson($account.'/'.$m->id.'/state',['action'=>'cancel'])->assertOk();
    $this->getJson($account)->assertOk()->assertJsonPath('data.memberships.0.cancel_scheduled_for',\Carbon\CarbonImmutable::createFromTimestamp($minimum,config('app.timezone'))->toDateString());
})->with(['marketplace','provider_site']);

it('quotes an introductory monthly commitment and preserves a calendar month trial without a card', function () {
    $this->program->update(['listing_details'=>['billing_mode'=>'automatic','promotion'=>'offer','offer_price'=>70,'offer_cycles'=>3,'commitment_months'=>6]]);
    $prefix='/api/marketplace/programs/'.$this->program->uuid;
    $q=$this->getJson($prefix.'/billing-quote')->assertOk()->json('data');
    expect($q['minimum_total'])->toEqual(510)->and($q['regular_amount'])->toEqual(100)->and($q['first_amount'])->toEqual(70);
    $this->program->update(['listing_details'=>['billing_mode'=>'manual','promotion'=>'trial','trial_policy'=>'expires','trial_months'=>1]]);
    $this->travelTo(\Illuminate\Support\Carbon::parse('2027-01-31 12:00'));
    $trial=$this->getJson($prefix.'/billing-quote?start_trial=1')->assertOk()->json('data');
    expect($trial['trial_end'])->toBe('2027-02-28')->and($trial['first_charge_on'])->toBeNull();
    $this->actingAs($this->buyer)->postJson($prefix.'/trial',['accepted_terms'=>true,'terms_fingerprint'=>$trial['fingerprint']])->assertOk();
    expect(ProviderMember::sole()->ends_on)->toBe('2027-02-27');
});

it('preserves the accepted no-card cutoff and rejects changes to a free trial from either dashboard', function () {
    $terms = ['billing_mode'=>'automatic','promotion'=>'trial','trial_policy'=>'expires','trial_days'=>2,'commitment_months'=>3];
    $this->program->update(['listing_details'=>$terms]);
    $this->program->venue->update(['timezone_override'=>'America/New_York']);
    $this->travelTo(\Illuminate\Support\Carbon::parse('2027-03-13 20:00:00', 'America/New_York'));
    $prefix = '/api/marketplace/programs/'.$this->program->uuid;
    $quote = $this->actingAs($this->buyer)->getJson($prefix.'/billing-quote?start_trial=1')->assertOk()->json('data');
    expect($quote['trial_timing'])->toBe('fixed')->and($quote['trial_ends_at'])->toBe('2027-03-15T00:00:00-04:00')
        ->and($quote['trial_last_free_on'])->toBe('2027-03-14')->and($quote['first_charge_on'])->toBeNull()
        ->and($quote['commitment_months'])->toBe(0)->and($quote['minimum_total'])->toBeNull()->and($quote['requires_card_authorization'])->toBeFalse();
    $consent = ['accepted_terms'=>true,'terms_fingerprint'=>$quote['fingerprint']];
    $this->program->update(['listing_details'=>array_merge($terms, ['trial_days'=>3])]);
    $this->postJson($prefix.'/trial', $consent)->assertConflict();
    $this->program->update(['listing_details'=>$terms]);
    $this->postJson($prefix.'/trial', $consent)->assertOk();
    $contract = MembershipCollection::sole();
    $member = ProviderMember::sole();
    expect($contract->customer_id)->toEqual($this->buyer->id)->and($contract->terms['sale_quote']['fingerprint'])->toBe($quote['fingerprint'])
        ->and($contract->terms['accepted_at'])->not->toBeEmpty()->and($member->starts_on)->toBe('2027-03-13');
    $this->program->update(['listing_details'=>array_merge($terms, ['trial_policy'=>'auto_charge','trial_days'=>5])]);
    $this->program->venue->update(['timezone_override'=>'Asia/Qatar']);
    $admin = '/api/admin/provider-members/'.$member->id;
    $this->actingAs($this->owner)->getJson($admin)->assertOk()->assertJsonPath('data.member.trial_policy','expires');
    $this->actingAs($this->owner)->putJson($admin, ['program_id'=>$this->program->id, 'name'=>$member->name, 'starts_on'=>$member->starts_on,
        'ends_on'=>'2027-04-01','agreed_fee'=>0,'currency'=>'QAR'])->assertUnprocessable();
    $this->postJson($admin.'/state', ['status'=>'paused','reason'=>'Trial pause'])->assertUnprocessable();
    $this->travelTo(\Illuminate\Support\Carbon::parse('2027-03-14 23:59:59', 'America/New_York'));
    $account = '/api/marketplace/my-online-memberships';
    $this->actingAs($this->buyer)->getJson($account)->assertOk()->assertJsonPath('data.memberships.0.status','active')
        ->assertJsonPath('data.memberships.0.trial_policy','expires')->assertJsonPath('data.memberships.0.trial_ends_at',$quote['trial_ends_at'])
        ->assertJsonPath('data.memberships.0.auto_charge_authorized',false);
    $this->travel(1)->seconds();
    $this->getJson($account)->assertOk()->assertJsonPath('data.memberships.0.status','expired')->assertJsonPath('data.memberships.0.payment_action.kind','convert_trial');
    expect($contract->fresh()->terms['sale_quote'])->toEqual($contract->terms['sale_quote'])->and(Payment::count())->toBe(0)->and(BusinessWalletEntry::count())->toBe(0);
});

it('uses the confirmed time for a short card trial and cancels immediately before the first charge with no minimum payment', function () {
    $this->program->update(['listing_details'=>['billing_mode'=>'automatic','promotion'=>'trial','trial_policy'=>'auto_charge','trial_days'=>1,'commitment_months'=>3]]);
    $prefix = '/api/marketplace/programs/'.$this->program->uuid;
    $quote = $this->actingAs($this->buyer)->getJson($prefix.'/billing-quote?start_trial=1')->assertOk()->json('data');
    expect($quote['trial_timing'])->toBe('from_confirmation')->and($quote['trial_ends_at'])->toBeNull()
        ->and($quote['trial_days'])->toBe(1)->and($quote['requires_card_authorization'])->toBeTrue()->and($quote['commitment_ends_on'])->toBeNull();
    membershipOpen($this);
    $this->postJson($this->publicPath, ['start_trial'=>true,'request_id'=>(string) Str::uuid(),'terms_fingerprint'=>$quote['fingerprint'],'accepted_terms'=>true])->assertOk();
    $contract = MembershipCollection::sole();
    $start = now()->addMinutes(8)->timestamp;
    $end = $start + 86400;
    $sub = ['id'=>'sub_short_trial','status'=>'trialing','start_date'=>$start,'trial_end'=>$end,'current_period_end'=>$end,'latest_invoice'=>null,
        'metadata'=>['source'=>'member_subscription','reference'=>$contract->reference,'terms_fingerprint'=>$quote['fingerprint']],
        'items'=>['data'=>[['price'=>['currency'=>'qar','unit_amount'=>10000]]]]];
    $this->gateway->shouldReceive('retrieve')->with('cs_test_member')->andReturn(['id'=>'cs_test_member','status'=>'complete','mode'=>'subscription','metadata'=>$sub['metadata'],'subscription'=>$sub['id']]);
    $this->gateway->shouldReceive('subscription')->with($sub['id'])->andReturnUsing(function () use (&$sub) {return $sub;});
    expect(app(MembershipCollections::class)->refresh($contract))->toBe('trialing');
    $account = '/api/marketplace/my-online-memberships';
    $this->getJson($account)->assertOk()->assertJsonPath('data.memberships.0.trial_ends_at', \Carbon\CarbonImmutable::createFromTimestamp($end, $quote['timezone'])->toIso8601String());
    $this->gateway->shouldReceive('cancelSubscription')->once()->with($sub['id'], null, false, 'cancel-membership:'.$contract->reference)
        ->andReturnUsing(function () use (&$sub) { $sub['status'] = 'canceled'; return $sub; });
    $cancel = $account.'/'.ProviderMember::sole()->id.'/state';
    $this->postJson($cancel,['action'=>'cancel'])->assertOk();
    $this->postJson($cancel,['action'=>'cancel'])->assertOk();
    $this->getJson($account)->assertOk()->assertJsonPath('data.memberships.0.status','cancelled')->assertJsonPath('data.memberships.0.next_due_on',null);
    expect(Payment::count())->toBe(0)->and(BusinessWalletEntry::count())->toBe(0);
});

it('closes the previous hosted checkout before replacing accepted manual or automated terms', function (string $mode) {
    $this->program->update(['listing_details' => ['billing_mode' => $mode]]);
    $this->actingAs($this->buyer);
    $quoteUrl = '/api/marketplace/programs/'.$this->program->uuid.'/billing-quote';
    $oldTerms = $this->getJson($quoteUrl)->assertOk()->json('data.fingerprint');
    $this->gateway->shouldReceive('create')->twice()->andReturn(
        ['id' => 'cs_old', 'url' => 'https://checkout.stripe.com/old'],
        ['id' => 'cs_new', 'url' => 'https://checkout.stripe.com/new'],
    );
    $this->postJson($this->publicPath, ['request_id' => (string) Str::uuid(), 'accepted_terms' => true, 'terms_fingerprint' => $oldTerms])->assertOk();
    $old = MembershipCollection::sole();
    $this->program->update(['monthly_price' => 120]);
    $newTerms = $this->getJson($quoteUrl)->assertOk()->json('data.fingerprint');
    $session = ['id' => 'cs_old', 'status' => 'open', 'mode' => $mode === 'automatic' ? 'subscription' : 'payment',
        'metadata' => ['reference' => $old->reference, 'source' => $mode === 'automatic' ? 'member_subscription' : 'member_dues']];
    $this->gateway->shouldReceive('retrieve')->with('cs_old')->twice()->andReturn($session, array_merge($session, ['status' => 'expired']));
    $this->gateway->shouldReceive('expire')->with('cs_old')->once();
    $this->postJson($this->publicPath, ['request_id' => (string) Str::uuid(), 'accepted_terms' => true, 'terms_fingerprint' => $newTerms])
        ->assertOk()->assertJsonPath('data.url', 'https://checkout.stripe.com/new');
    expect($old->fresh()->status)->toBe('expired')->and(MembershipCollection::where('status','open')->sole()->amount_minor)->toBe(12000);
})->with(['manual','automatic']);

it('settles existing accepted checkouts created before Stripe metadata carried the terms fingerprint', function (string $mode) {
    $this->program->update(['listing_details'=>['billing_mode'=>$mode]]);
    $quote = \App\Support\MembershipBillingQuote::for($this->program, null, false);
    $order = MembershipCollection::create(['program_id'=>$this->program->id,'customer_id'=>$this->buyer->id,'business_id'=>$this->business->id,
        'channel'=>'marketplace','currency'=>'QAR','amount_minor'=>10000,'interval'=>'monthly','title'=>'Club','status'=>'open',
        'terms'=>['sale_quote'=>$quote], 'reference'=>(string) Str::uuid(),'session_id'=>'cs_existing']);
    $session = membershipSession($order);
    if ($mode === 'automatic') {
        $metadata = ['source'=>'member_subscription','reference'=>$order->reference];
        $session = ['id'=>'cs_existing','status'=>'complete','mode'=>'subscription','subscription'=>'sub_existing','metadata'=>$metadata];
        $period = ['start'=>now()->timestamp,'end'=>now()->addMonthNoOverflow()->timestamp];
        $this->gateway->shouldReceive('subscription')->with('sub_existing')->andReturn(['id'=>'sub_existing','status'=>'active','start_date'=>$period['start'],
            'current_period_end'=>$period['end'],'latest_invoice'=>'in_existing','metadata'=>$metadata,
            'items'=>['data'=>[['quantity'=>1,'price'=>['currency'=>'qar','unit_amount'=>10000,'recurring'=>['interval'=>'month']]]]]]);
        $this->gateway->shouldReceive('invoice')->with('in_existing')->andReturn(['id'=>'in_existing','subscription'=>'sub_existing','currency'=>'qar',
            'amount_due'=>10000,'amount_paid'=>10000,'status'=>'paid','lines'=>['data'=>[['type'=>'subscription','period'=>$period]]],
            'payment_intent'=>membershipSession($order)['payment_intent']]);
    }
    $this->gateway->shouldReceive('retrieve')->with('cs_existing')->andReturn($session);
    expect(app(MembershipCollections::class)->refresh($order))->toBe('paid')->and((int) BusinessWalletEntry::sum('amount_minor'))->toBe(3567);
})->with(['manual','automatic']);

it('sends the signed trial schedule and collects card authorization through the installed Stripe SDK', function (int $days) {
    config(['preview.enabled'=>false,'preview.workspace'=>false,'services.stripe.secret'=>'sk_test_fixture']);
    $this->program->update(['listing_details'=>['billing_mode'=>'automatic','promotion'=>'trial','trial_policy'=>'auto_charge','trial_days'=>$days]]);
    $quote = \App\Support\MembershipBillingQuote::for($this->program, null, true);
    $order = new MembershipCollection(['customer_id'=>$this->buyer->id,'reference'=>(string) Str::uuid(),'currency'=>'QAR',
        'amount_minor'=>10000,'interval'=>'monthly','title'=>'Monthly club','terms'=>['sale_quote'=>$quote]]);
    $oldClient = ApiRequestor::httpClient();
    $transport = Mockery::mock(ClientInterface::class);
    $transport->shouldReceive('request')->once()->andReturnUsing(function ($method, $url, $headers, $params) use ($days, $quote) {
        $subscription = $params['subscription_data'];
        expect($url)->toEndWith('/v1/checkout/sessions')->and($params['mode'])->toBe('subscription')
            ->and($params['payment_method_collection'])->toBe('always')
            ->and($subscription['metadata']['terms_fingerprint'])->toBe($quote['fingerprint'])
            ->and($subscription['trial_settings']['end_behavior']['missing_payment_method'])->toBe('cancel');
        if ($days === 1) {
            expect($subscription['trial_period_days'])->toBe(1)->and($subscription)->not->toHaveKey('trial_end');
        } else {
            expect($subscription['trial_end'])->toBe(\Carbon\CarbonImmutable::parse($quote['trial_ends_at'])->timestamp)
                ->and($subscription)->not->toHaveKey('trial_period_days');
        }
        return [json_encode(['object'=>'checkout.session','id'=>'cs_trial','url'=>'https://checkout.stripe.com/test']),200,[]];
    });
    ApiRequestor::setHttpClient($transport);
    try {
        expect((new MembershipCheckoutGateway)->create($order)['id'])->toBe('cs_trial');
    } finally {
        ApiRequestor::setHttpClient($oldClient);
    }
})->with([1,7]);

it('configures a three-installment Stripe coupon against the regular recurring price through the installed SDK', function () {
    config(['preview.enabled' => false, 'preview.workspace' => false, 'services.stripe.secret' => 'sk_test_fixture']);
    $this->program->update(['listing_details' => ['billing_mode'=>'automatic','promotion'=>'offer','offer_cycles'=>3,'offer_price'=>70,'commitment_months'=>3]]);
    $quote = \App\Support\MembershipBillingQuote::for($this->program, null, false);
    $order = new MembershipCollection(['customer_id'=>$this->buyer->id, 'reference'=>(string) Str::uuid(),'currency'=>'QAR',
        'amount_minor'=>7000,'interval'=>'monthly','title'=>'Club membership','terms'=>['sale_quote'=>$quote]]);
    $oldClient = ApiRequestor::httpClient();
    $transport = Mockery::mock(ClientInterface::class);
    $transport->shouldReceive('request')->twice()->andReturnUsing(function ($method, $url, $headers, $params) use ($order) {
        if (str_ends_with($url, '/v1/coupons')) {
            expect($params['amount_off'])->toBe(3000)->and($params['duration'])->toBe('repeating')->and($params['duration_in_months'])->toBe(3)
                ->and($headers)->toContain('Idempotency-Key: member-offer:'.$order->reference);
            return [json_encode(['object'=>'coupon','id'=>'coupon_three']),200,[]];
        }
        expect($url)->toEndWith('/v1/checkout/sessions')->and($params['mode'])->toBe('subscription')
            ->and($params['line_items'][0]['price_data']['unit_amount'])->toBe(10000)
            ->and($params['line_items'][0]['price_data']['recurring']['interval'])->toBe('month')
            ->and($params['discounts'][0]['coupon'])->toBe('coupon_three')
            ->and($params['payment_method_collection'])->toBe('always')->and($params['subscription_data']['metadata'])->toBe($params['metadata']);
        return [json_encode(['object'=>'checkout.session','id'=>'cs_auto_offer','url'=>'https://checkout.stripe.com/test']),200,[]];
    });
    ApiRequestor::setHttpClient($transport);
    try {
        expect((new MembershipCheckoutGateway)->create($order)['id'])->toBe('cs_auto_offer');
    } finally {
        ApiRequestor::setHttpClient($oldClient);
    }
});

it('closes an unused Stripe link before accepting an offline payment', function () {
    $member = membershipMember($this);
    $charge = $member->charges()->sole();
    $data = ['charge_id' => $charge->id];
    $path = '/api/admin/provider-members/'.$member->id;
    membershipOpen($this);
    $this->actingAs($this->owner)->postJson($path.'/online-link', $data)->assertOk();
    $order = MembershipCollection::sole();
    $open = membershipSession($order, false, false);
    $this->gateway->shouldReceive('retrieve')->twice()->andReturn($open, array_merge($open, ['status' => 'expired']));
    $this->gateway->shouldReceive('expire')->once()->with($order->session_id);
    $this->postJson($path.'/close-link', $data)->assertOk();
    $this->postJson($path.'/payments', $data + ['request_id' => (string) Str::uuid(), 'amount' => 100, 'method' => 'cash', 'paid_on' => now()->toDateString()])->assertOk();
    expect(BusinessWalletDebt::count())->toBe(0)->and(BusinessWalletEntry::count())->toBe(0);
});

it('sends the agreed amount and repeat-safe membership reference through the installed Stripe SDK', function () {
    config(['preview.enabled' => false, 'preview.workspace' => false, 'services.stripe.secret' => 'sk_test_fixture']);
    $reference = (string) Str::uuid();
    $order = new MembershipCollection(['reference' => $reference, 'currency' => 'QAR', 'amount_minor' => 8000, 'title' => 'Weekly training']);
    $previous = ApiRequestor::httpClient();
    $transport = Mockery::mock(ClientInterface::class);
    $transport->shouldReceive('request')->once()->andReturnUsing(function ($method, $url, $headers, $params) use ($reference) {
        expect($method)->toBe('post')->and($url)->toEndWith('/v1/checkout/sessions')
            ->and($params['mode'])->toBe('payment')->and($params['line_items'][0]['price_data']['unit_amount'])->toEqual(8000)
            ->and($params['line_items'][0]['price_data']['currency'])->toBe('qar')
            ->and($params['metadata'])->toBe($params['payment_intent_data']['metadata'])
            ->and($params['metadata']['reference'])->toBe($reference)
            ->and($params['success_url'])->toEndWith('/api/membership-receipts/'.$reference)
            ->and($headers)->toContain('Idempotency-Key: membership:'.$reference);

        return [json_encode(['object' => 'checkout.session', 'id' => 'cs_test_contract', 'url' => 'https://checkout.stripe.com/test']), 200, []];
    });
    ApiRequestor::setHttpClient($transport);
    try {
        expect((new MembershipCheckoutGateway)->create($order)['id'])->toBe('cs_test_contract');
    } finally {
        ApiRequestor::setHttpClient($previous);
    }
});

it('honours the signed calendar term from presale through expiry across storefronts', function (string $channel) {
    $this->travelTo(\Illuminate\Support\Carbon::parse('2027-01-25','Asia/Qatar'));
    $this->program->venue->update(['timezone_override'=>'Asia/Qatar']);
    $terms=['type'=>'course','access_window'=>'fixed','billing_mode'=>'manual','term_starts_on'=>'2027-02-01','term_ends_on'=>'2027-02-06',
        'dated_sessions'=>[['date'=>'2027-02-04','start_time'=>'11:00','end_time'=>'12:00']],'cancel_mode'=>'period_end'];
    $this->program->update(['billing_interval'=>'term','listing_details'=>$terms]);
    $other=ProviderMemberPlan::create(['program_id'=>$this->program->id,'name'=>'Named plan','interval'=>'monthly','currency'=>'QAR',
        'amount'=>7,'active'=>true,'public_sale'=>true,'created_by'=>$this->owner->id]);
    $brand=$channel==='marketplace'?[]:['brand_owner'=>(string)$this->owner->id];
    $prefix='/api/marketplace/programs/'.$this->program->uuid;
    $quoteUrl=$prefix.'/billing-quote?'.http_build_query($brand);
    $this->actingAs($this->buyer);
    $this->getJson($prefix.'?'.http_build_query($brand))->assertOk()->assertJsonCount(0,'data.plans');
    $this->getJson($prefix.'/billing-quote?'.http_build_query($brand+['plan_id'=>$other->id]))->assertUnprocessable();
    $this->postJson($this->publicPath,$brand+['plan_id'=>$other->id,'request_id'=>(string)Str::uuid()])->assertUnprocessable();
    $quote=$this->getJson($quoteUrl)->assertOk()->json('data');
    expect($quote['access_type'])->toBe('course_pass')->and($quote['term_starts_on'])->toBe('2027-02-01')
        ->and($quote['access_last_on_if_paid_today'])->toBe('2027-02-06')->and($quote['sales_closed'])->toBeFalse();
    $this->program->update(['listing_details'=>array_replace($terms,['term_starts_on'=>'2027-02-02'])]);
    $makePurchase=fn ($fingerprint)=>$this->postJson($this->publicPath,$brand+['terms_fingerprint'=>$fingerprint,'accepted_terms'=>true,'request_id'=>(string)Str::uuid()]);
    $makePurchase($quote['fingerprint'])->assertConflict();
    $this->program->update(['listing_details'=>$terms]);
    membershipOpen($this);
    $makePurchase($quote['fingerprint'])->assertOk();
    $order=MembershipCollection::sole();
    $session=membershipSession($order);
    $this->gateway->shouldReceive('retrieve')->andReturn($session);
    $this->program->update(['listing_details'=>array_replace($terms,['term_ends_on'=>'2027-02-07'])]);
    foreach ([1,2] as $retry) expect(app(MembershipCollections::class)->refresh($order))->toBe('paid');
    $member=ProviderMember::sole();
    expect($member->starts_on)->toBe('2027-02-01')->and($member->ends_on)->toBe('2027-02-06')->and($member->billing_interval)->toBe('once')
        ->and($member->effectiveStatus())->toBe('upcoming')->and($member->charges()->count())->toBe(1)
        ->and(ProviderMemberPayment::sole()->platform_fee_minor)->toBe(1000);
    $makePurchase($this->getJson($quoteUrl)->json('data.fingerprint'))->assertConflict();
    $this->program->update(['listing_details'=>$terms]);
    $this->travelTo(\Illuminate\Support\Carbon::parse('2027-02-06 23:29','Asia/Qatar'));
    $closed=$this->getJson($quoteUrl)->assertOk()->assertJsonPath('data.sales_closed',true)->json('data');
    $makePurchase($closed['fingerprint'])->assertConflict();
    $account='/api/marketplace/my-online-memberships?'.http_build_query($brand);
    $this->getJson($account)->assertOk()->assertJsonPath('data.memberships.0.status','active')->assertJsonPath('data.memberships.0.payment_action',null)
        ->assertJsonPath('data.memberships.0.dated_sessions.0.date','2027-02-04')->assertJsonPath('data.memberships.0.starts_on','2027-02-01');
    $this->travelTo(\Illuminate\Support\Carbon::parse('2027-02-07','Asia/Qatar'));
    $this->getJson($account)->assertOk()->assertJsonPath('data.memberships.0.status','expired')->assertJsonPath('data.memberships.0.can_repurchase',false);
    expect(app(ProviderMemberLedger::class)->sync($member)->charges()->count())->toBe(1);
})->with(['marketplace','provider_site']);

it('expires the Stripe Checkout session at the local midnight ending the fixed term', function () {
    config(['preview.enabled'=>false,'preview.workspace'=>false,'services.stripe.secret'=>'sk_test_fixture']);
    $this->travelTo(\Illuminate\Support\Carbon::parse('2027-03-14 12:00','America/New_York'));
    $this->program->venue->update(['timezone_override'=>'America/New_York']);
    $this->program->update(['billing_interval'=>'term','listing_details'=>['type'=>'camp','access_window'=>'fixed','term_starts_on'=>'2027-03-14','term_ends_on'=>'2027-03-14']]);
    $quote=\App\Support\MembershipBillingQuote::for($this->program,null,false);
    $order=new MembershipCollection(['reference'=>(string)Str::uuid(),'title'=>'Day camp','currency'=>'QAR','amount_minor'=>10000,'terms'=>['sale_quote'=>$quote]]);
    $order->created_at=now();
    $previous=ApiRequestor::httpClient();
    $transport=Mockery::mock(ClientInterface::class);
    $transport->shouldReceive('request')->once()->andReturnUsing(function ($method,$url,$headers,$params) {
        expect($params['mode'])->toBe('payment')->and((int)$params['expires_at'])->toBe(\Carbon\CarbonImmutable::parse('2027-03-15 04:00 UTC')->timestamp);
        return [json_encode(['object'=>'checkout.session','id'=>'cs_fixed','url'=>'https://checkout.stripe.com/test']),200,[]];
    });
    ApiRequestor::setHttpClient($transport);
    try { expect((new MembershipCheckoutGateway)->create($order)['id'])->toBe('cs_fixed'); }
    finally { ApiRequestor::setHttpClient($previous); }
});

it('settles the upfront price for a dated academy once with no later renewal', function (bool $brandSite) {
    $this->travelTo(\Illuminate\Support\Carbon::parse('2027-01-03 10:00 UTC'));
    $this->program->venue->update(['timezone_override'=>'Asia/Qatar']);
    $terms=['type'=>'course','access_window'=>'fixed','term_starts_on'=>'2027-04-01','term_ends_on'=>'2027-06-30','promotion'=>'package',
        'package_payments'=>'both','package_months'=>3,'package_monthly_price'=>50,'package_upfront_price'=>120,'package_cancel'=>'term_end'];
    $this->program->update(['billing_interval'=>'term','monthly_price'=>150,'listing_details'=>$terms]);
    $brand=$brandSite?['brand_owner'=>(string)$this->owner->id]:[];
    $base='/api/marketplace/programs/'.$this->program->uuid;
    $this->actingAs($this->buyer);
    $q=$this->getJson($base.'/billing-quote?'.http_build_query($brand+['payment_option'=>'upfront']))->assertOk()->json('data');
    $body=$brand+['accepted_terms'=>true,'terms_fingerprint'=>$q['fingerprint'],'request_id'=>(string)Str::uuid()];
    $this->postJson($base.'/purchase',$body)->assertUnprocessable();
    membershipOpen($this);
    $this->postJson($base.'/purchase',$body+['payment_option'=>'upfront'])->assertOk();
    $order=MembershipCollection::sole(); $this->gateway->shouldReceive('retrieve')->andReturn(membershipSession($order));
    foreach ([1,2] as $_) expect(app(MembershipCollections::class)->refresh($order))->toBe('paid');
    $this->getJson('/api/marketplace/my-online-memberships?'.http_build_query($brand))->assertOk()->assertJsonPath('data.memberships.0.status','upcoming')
        ->assertJsonPath('data.memberships.0.term_starts_on','2027-04-01')->assertJsonPath('data.memberships.0.term_ends_on','2027-06-30')
        ->assertJsonPath('data.memberships.0.package_total',120)->assertJsonPath('data.memberships.0.payment_option','upfront')
        ->assertJsonPath('data.memberships.0.billing_interval','once')->assertJsonPath('data.memberships.0.payment_action',null)->assertJsonPath('data.memberships.0.can_cancel',false);
    $member=ProviderMember::sole(); expect($member->charges()->count())->toBe(1)->and($member->ends_on)->toBe('2027-06-30')
        ->and(ProviderMemberPayment::sole()->platform_fee_minor)->toBe(1200)->and(BusinessWalletEntry::count())->toBe(3);
    $monthly=$this->getJson($base.'/billing-quote?'.http_build_query($brand+['payment_option'=>'monthly']))->assertOk()->json('data');
    $this->postJson($base.'/purchase',$brand+['request_id'=>(string)Str::uuid(),'payment_option'=>'monthly','accepted_terms'=>true,'terms_fingerprint'=>$monthly['fingerprint']])->assertConflict();
})->with([false,true]);

it('creates a bounded dated Stripe subscription only for the accepted instalment dates and recovers a prior creation', function (string $scenario) {
    config(['preview.enabled'=>false,'preview.workspace'=>false,'services.stripe.secret'=>'sk_test_fixture']);
    $clock=\Illuminate\Support\Carbon::parse('2027-01-31 11:00 UTC');
    $this->travelTo($clock);
    $terms=['type'=>'camp','access_window'=>'fixed','term_starts_on'=>'2027-02-15','term_ends_on'=>'2027-04-30','promotion'=>'package',
        'package_payments'=>'monthly','package_months'=>3,'package_monthly_price'=>50,'package_cancel'=>'term_end'];
    $this->program->update(['listing_details'=>$terms,'billing_interval'=>'term','monthly_price'=>150]);
    $quote=\App\Support\MembershipBillingQuote::for($this->program,null,false,'monthly');
    $order=MembershipCollection::create(['reference'=>(string)Str::uuid(),'business_id'=>$this->business->id,'program_id'=>$this->program->id,
        'customer_id'=>$this->buyer->id,'title'=>'Camp','currency'=>'QAR','amount_minor'=>5000,'interval'=>'monthly','channel'=>'marketplace','status'=>'open',
        'terms'=>['sale_quote'=>$quote],'billing_state'=>['package_customer'=>'cus_fixture','package_cutoff'=>$clock->copy()->addMonthsNoOverflow(3)->timestamp]]);
    if ($scenario!=='fresh') $this->travelTo($clock->copy()->addDay());
    $prior=ApiRequestor::httpClient();
    $transport=Mockery::mock(ClientInterface::class);
    $created=0; $searched=0;
    $subscription=['object'=>'subscription','id'=>'sub_dated_fixture','metadata'=>['reference'=>$order->reference],'status'=>'incomplete'];
    $transport->shouldReceive('request')->andReturnUsing(function($method,$url,$headers,$params) use ($scenario,$subscription,$order,&$created,&$searched) {
        $path=parse_url($url,PHP_URL_PATH);
        if ($method==='get' && $path==='/v1/subscriptions') {
            $searched++;
            expect($params['customer'])->toBe('cus_fixture');
            $data=($scenario==='recover' && $searched===2) ? [$subscription] : [];
            return [json_encode(['object'=>'list','data'=>$data,'has_more'=>false,'url'=>'/v1/subscriptions']),200,[]];
        }
        if ($method==='post' && $path==='/v1/prices') {
            expect($params['unit_amount'])->toBe(5000)->and($params['currency'])->toBe('qar')->and($params['recurring']['interval'])->toBe('month');
            return [json_encode(['object'=>'price','id'=>'price_fixture']),200,[]];
        }
        expect($method)->toBe('post')->and($path)->toBe('/v1/subscriptions')->and($scenario)->toBe('fresh')
            ->and($params['cancel_at'])->toBe($order->billing_state['package_cutoff'])->and($params['payment_behavior'])->toBe('default_incomplete')
            ->and($params['proration_behavior'])->toBe('none')->and($params['metadata']['terms_fingerprint'])->toBe($order->terms['sale_quote']['fingerprint'])
            ->and($headers)->toContain('Idempotency-Key: fixed-membership:'.$order->reference);
        ++$created;
        return [json_encode($subscription),200,[]];
    });
    ApiRequestor::setHttpClient($transport);
    try {
        $gateway=new MembershipCheckoutGateway;
        if ($scenario==='stale') {
            expect(fn()=>$gateway->fixedSubscription($order))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
            expect($order->fresh()->status)->toBe('expired')->and($created)->toBe(0);
        } else {
            expect($gateway->fixedSubscription($order)['id'])->toBe('sub_dated_fixture')->and($created)->toBe($scenario==='fresh'?1:0);
        }
    } finally {
        ApiRequestor::setHttpClient($prior);
    }
})->with(['fresh','stale','recover']);

it('preserves the paid pass duration and settled percentage price until its last local day on either storefront', function (string $channel) {
    $this->travelTo(\Illuminate\Support\Carbon::parse('2027-01-30 23:00:00','UTC'));
    $this->program->venue->update(['timezone_override'=>'Asia/Qatar']);
    $terms=['type'=>'time_pass','billing_mode'=>'manual','duration_unit'=>'months','duration_count'=>1,'cancel_mode'=>'period_end',
        'promotion'=>'offer','offer_percent'=>12.5,'offer_price'=>1];
    $this->program->update(['billing_interval'=>'term','listing_details'=>$terms]);
    $brand=$channel==='marketplace'?[]:['brand_owner'=>(string)$this->owner->id];
    $prefix='/api/marketplace/programs/'.$this->program->uuid;
    $this->actingAs($this->buyer);
    $quote=$this->getJson($prefix.'/billing-quote?'.http_build_query($brand))->assertOk()->json('data');
    expect($quote['first_amount'])->toEqual(87.5)->and($quote['access_type'])->toBe('time_pass')->and($quote['access_last_on_if_paid_today'])->toBe('2027-02-27');
    $body=['terms_fingerprint'=>$quote['fingerprint'],'accepted_terms'=>true];
    membershipOpen($this);
    $this->postJson($this->publicPath,$body+$brand+['request_id'=>(string)Str::uuid()])->assertOk();
    $order=MembershipCollection::sole();
    $session=membershipSession($order);
    $this->program->update(['listing_details'=>array_merge($terms,['duration_count'=>2])]);
    $this->program->venue->update(['timezone_override'=>'America/Los_Angeles']);
    $this->gateway->shouldReceive('retrieve')->andReturn($session);
    foreach ([1,2] as $repeat) expect(app(MembershipCollections::class)->refresh($order))->toBe('paid');
    $m=ProviderMember::sole();
    expect($m->starts_on)->toBe('2027-01-31')->and($m->ends_on)->toBe('2027-02-27')->and($m->billing_interval)->toBe('once')
        ->and(ProviderMemberPayment::sole()->platform_fee_minor)->toEqual(875)->and(BusinessWalletEntry::count())->toBe(3);
    $account='/api/marketplace/my-online-memberships';
    $fresh=$this->getJson($prefix.'/billing-quote')->assertOk()->json('data.fingerprint');
    $this->postJson($this->publicPath,['request_id'=>(string)Str::uuid(),'accepted_terms'=>true,'terms_fingerprint'=>$fresh])->assertConflict();
    $this->postJson($account.'/'.$m->id.'/state',['action'=>'cancel'])->assertUnprocessable();
    $this->travelTo(\Illuminate\Support\Carbon::parse('2027-02-27 23:59:59','Asia/Qatar'));
    $this->getJson($account)->assertOk()->assertJsonPath('data.memberships.0.status','active')->assertJsonPath('data.memberships.0.can_cancel',false)
        ->assertJsonPath('data.memberships.0.can_repurchase',false);
    $this->travel(1)->seconds();
    $this->getJson($account)->assertOk()->assertJsonPath('data.memberships.0.status','expired')->assertJsonPath('data.memberships.0.can_repurchase',true);
    $this->program->update(['show_on_marketplace'=>false]);
    $this->getJson($account)->assertOk()->assertJsonPath('data.memberships.0.can_repurchase',false);
})->with(['marketplace','provider_site']);

it('releases a new session pass only after all the original visits are used', function (string $type, int $limit) {
    $this->program->update(['billing_interval'=>'session','listing_details'=>['type'=>$type,'session_count'=>$limit,'cancel_mode'=>'period_end','billing_mode'=>'manual']]);
    $this->actingAs($this->buyer);
    $base='/api/marketplace/programs/'.$this->program->uuid;
    $quote=$this->getJson($base.'/billing-quote')->assertOk()->json('data');
    $body=['terms_fingerprint'=>$quote['fingerprint'],'accepted_terms'=>true];
    $this->gateway->shouldReceive('create')->twice()->andReturnUsing(fn ($order)=>['id'=>'cs_'.$order->id,'url'=>'https://checkout.stripe.com/pay']);
    $this->postJson($this->publicPath,$body+['request_id'=>(string)Str::uuid()])->assertOk();
    $order=MembershipCollection::sole();
    $active=membershipSession($order);
    $this->gateway->shouldReceive('retrieve')->with($order->session_id)->andReturn($active);
    app(MembershipCollections::class)->refresh($order);
    $provider=['brand_owner'=>(string)$this->owner->id];
    $this->postJson($this->publicPath,$body+$provider+['request_id'=>(string)Str::uuid()])->assertConflict();
    $m=ProviderMember::sole();
    $account='/api/marketplace/my-online-memberships';
    $this->getJson($account)->assertOk()->assertJsonPath('data.memberships.0.sessions_remaining',$limit)->assertJsonPath('data.memberships.0.can_repurchase',false);
    $this->actingAs($this->owner);
    $attend=fn ($label,$status='present')=>$this->postJson('/api/admin/provider-members/'.$m->id.'/attendance',
        ['attended_on'=>now()->toDateString(),'session'=>$label,'status'=>$status]);
    $attend('Orientation','absent')->assertOk();
    foreach (range(1,$limit) as $n) $attend('Visit '.$n)->assertOk();
    $attend('Visit 1')->assertOk();
    $attend('Extra')->assertUnprocessable();
    $this->actingAs($this->buyer)->getJson($account)->assertOk()->assertJsonPath('data.memberships.0.sessions_remaining',0)
        ->assertJsonPath('data.memberships.0.status','exhausted')->assertJsonPath('data.memberships.0.can_repurchase',true);
    $this->postJson($this->publicPath,$body+$provider+['request_id'=>(string)Str::uuid()])->assertOk();
    $second=MembershipCollection::where('status','open')->sole();
    expect($second->channel)->toBe('provider_site');
    $session=membershipSession($second);
    $session['payment_intent']['id']='pi_next_pack';
    $session['payment_intent']['latest_charge']['id']='ch_next_pack';
    $session['payment_intent']['latest_charge']['balance_transaction']['id']='txn_next_pack';
    $this->gateway->shouldReceive('retrieve')->with($second->session_id)->andReturn($session);
    app(MembershipCollections::class)->refresh($second);
    $this->getJson($account)->assertOk()->assertJsonPath('data.memberships.0.can_repurchase',false);
    // This later attendance correction restores a visit on the older purchase.
    $this->actingAs($this->owner);
    $attend('Visit 1','absent')->assertOk();
    $secondMember=$second->fresh()->member_id;
    foreach (range(1,$limit) as $n) $this->postJson('/api/admin/provider-members/'.$secondMember.'/attendance',
        ['attended_on'=>now()->toDateString(),'session'=>'Visit '.$n,'status'=>'present'])->assertOk();
    $this->actingAs($this->buyer)->getJson($account)->assertOk()->assertJsonPath('data.memberships.0.status','active')->assertJsonPath('data.memberships.1.can_repurchase',false);
    $this->postJson($this->publicPath,$body+['request_id'=>(string)Str::uuid()])->assertConflict();
    $alt=ProviderMemberPlan::create(['program_id'=>$this->program->id,'name'=>'Independent monthly','amount'=>60,'interval'=>'monthly','currency'=>'QAR','created_by'=>$this->owner->id,'public_sale'=>true,'active'=>true]);
    $altQuote=$this->getJson($base.'/billing-quote?plan_id='.$alt->id)->assertOk()->json('data');
    expect($altQuote['access_type']??null)->toBeNull()->and($altQuote['session_count'])->toBeNull()->and($altQuote['first_amount'])->toEqual(60);
})->with([['pack',2],['drop_in',1]]);

it('keeps a prepaid course or camp end date fixed across a pause and protects the paid period until expiry', function (string $type) {
    $this->travelTo(\Illuminate\Support\Carbon::parse('2027-03-13 18:00:00','America/New_York'));
    $this->program->venue->update(['timezone_override'=>'America/New_York']);
    $terms=['type'=>$type,'duration_unit'=>'days','duration_count'=>2,'pause_mode'=>'allowed','cancel_mode'=>'period_end'];
    $this->program->update(['billing_interval'=>'term','listing_details'=>$terms]);
    $base='/api/marketplace/programs/'.$this->program->uuid;
    $quote=$this->actingAs($this->buyer)->getJson($base.'/billing-quote')->assertOk()->json('data');
    expect($quote['access_type'])->toBe($type.'_pass')->and($quote['pause_mode'])->toBe('allowed');
    membershipOpen($this);
    $this->postJson($this->publicPath,['request_id'=>(string)Str::uuid(),'accepted_terms'=>true,'terms_fingerprint'=>$quote['fingerprint']])->assertOk();
    $order=MembershipCollection::sole();
    $this->gateway->shouldReceive('retrieve')->andReturn(membershipSession($order));
    app(MembershipCollections::class)->refresh($order);
    $m=ProviderMember::sole();
    $account='/api/marketplace/my-online-memberships'; $state=$account.'/'.$m->id.'/state';
    $this->getJson($account)->assertOk()->assertJsonPath('data.memberships.0.can_pause',true)->assertJsonPath('data.memberships.0.can_cancel',false);
    $this->postJson($state,['action'=>'pause'])->assertOk();
    $this->postJson($state,['action'=>'resume'])->assertOk();
    $this->postJson($state,['action'=>'pause'])->assertOk();
    $this->travelTo(\Illuminate\Support\Carbon::parse('2027-03-14 23:59:59','America/New_York'));
    $this->actingAs($this->owner)->getJson('/api/admin/provider-members?status=paused')->assertOk()->assertJsonCount(1,'data.members');
    $this->travel(1)->seconds();
    $this->getJson('/api/admin/provider-members?status=expired')->assertOk()->assertJsonCount(1,'data.members');
    $this->getJson('/api/admin/provider-members?status=paused')->assertOk()->assertJsonCount(0,'data.members');
    $this->postJson('/api/admin/provider-members/'.$m->id.'/state',['status'=>'active','reason'=>'Resume'])->assertUnprocessable();
    $this->actingAs($this->buyer)->getJson($account)->assertOk()->assertJsonPath('data.memberships.0.status','expired')
        ->assertJsonPath('data.memberships.0.ends_on','2027-03-14')->assertJsonPath('data.memberships.0.can_repurchase',true);
    $this->postJson($state,['action'=>'resume'])->assertConflict();
})->with(['course','camp']);

it('uses the pass snapshot and keeps offline collections free in the staff register', function () {
    $this->program->update(['billing_interval'=>'session','listing_details'=>['type'=>'drop_in','session_count'=>1,'cancel_mode'=>'period_end',
        'promotion'=>'offer','offer_percent'=>25,'billing_mode'=>'manual']]);
    $this->actingAs($this->owner);
    $base='/api/admin/provider-members';
    $this->getJson($base)->assertOk()->assertJsonPath('data.programs.0.access_type','drop_in')->assertJsonPath('data.programs.0.price',75);
    $this->postJson($base,['name'=>'Walk-in','program_id'=>$this->program->id,'starts_on'=>now()->toDateString(),'agreed_fee'=>1,'currency'=>'USD','billing_interval'=>'weekly'])
        ->assertOk()->assertJsonPath('data.member.billing_interval','once')->assertJsonPath('data.member.access_terms.session_count',1);
    $m=ProviderMember::sole();
    expect($m->agreed_fee)->toEqual(75)->and($m->currency)->toBe('QAR')->and(BusinessWalletDebt::count())->toBe(0);
    $body=['request_id'=>(string)Str::uuid(),'amount'=>75,'method'=>'cash','paid_on'=>now()->toDateString()];
    foreach ([1,2] as $repeat) $this->postJson($base.'/'.$m->id.'/payments',$body)->assertOk();
    expect(ProviderMemberPayment::count())->toBe(1)->and(BusinessWalletDebt::count())->toBe(0);
    $this->postJson($base.'/'.$m->id.'/state',['status'=>'cancelled','reason'=>'Test'])->assertUnprocessable();
});

function membershipPackage($test, string $cancel = 'term_end'): void
{
    $test->program->update(['billing_interval'=>'monthly', 'monthly_price'=>100, 'listing_details'=>[
        'promotion'=>'package','package_months'=>3,'package_payments'=>'both','package_monthly_price'=>80,
        'package_upfront_price'=>210,'package_cancel'=>$cancel,
    ]]);
}

it('charges one upfront package payment, ends access after three months and prevents a second sale during its term', function (string $channel) {
    $this->travelTo(\Illuminate\Support\Carbon::parse('2027-01-31 12:00'));
    membershipPackage($this);
    $this->actingAs($this->buyer);
    $brand = $channel === 'provider_site' ? ['brand_owner'=>(string)$this->owner->id] : [];
    $quoteUrl = '/api/marketplace/programs/'.$this->program->uuid.'/billing-quote?';
    $monthly = $this->getJson($quoteUrl.http_build_query($brand+['payment_option'=>'monthly']))->assertOk()->json('data');
    $quote = $this->getJson($quoteUrl.http_build_query($brand+['payment_option'=>'upfront']))->assertOk()->json('data');
    expect($quote['amount_due_today'])->toEqual(210)->and($quote['package_total'])->toEqual(210)->and($quote['automatic'])->toBeFalse()
        ->and($monthly['package_total'])->toEqual(240)->and($quote['package_ends_on'])->toBe('2027-04-30');
    $body = ['request_id'=>(string)Str::uuid(),'terms_fingerprint'=>$quote['fingerprint'],'accepted_terms'=>true]+$brand;
    $this->postJson($this->publicPath,$body)->assertUnprocessable();
    $this->postJson($this->publicPath,$body+['payment_option'=>'monthly'])->assertConflict();
    membershipOpen($this);
    $this->postJson($this->publicPath,$body+['payment_option'=>'upfront'])->assertOk();
    $order=MembershipCollection::sole(); $session=membershipSession($order);
    $session['metadata']['terms_fingerprint']=$quote['fingerprint'];
    $this->gateway->shouldReceive('retrieve')->with($order->session_id)->andReturn($session);
    expect(app(MembershipCollections::class)->refresh($order))->toBe('paid');
    $member=ProviderMember::sole();
    expect($member->agreed_fee)->toEqual(210)->and($member->ends_on)->toBe('2027-04-29')->and($member->billing_interval)->toBe('once')
        ->and(ProviderMemberPayment::sole()->platform_fee_minor)->toEqual(2100)->and(BusinessWalletEntry::count())->toBe(3);
    $this->postJson($this->publicPath,array_merge($body,['request_id'=>(string)Str::uuid(),'payment_option'=>'upfront']))->assertConflict();
    $account='/api/marketplace/my-online-memberships';
    $this->getJson($account.'?'.http_build_query($brand))->assertOk()->assertJsonPath('data.memberships.0.package_ends_on','2027-04-30')
        ->assertJsonPath('data.memberships.0.can_cancel',false)->assertJsonPath('data.memberships.0.payment_action',null);
    $this->postJson($account.'/'.$member->id.'/state',['action'=>'cancel'])->assertUnprocessable();
    $this->travelTo(\Illuminate\Support\Carbon::parse('2027-04-30 12:00'));
    $this->getJson($account.'?'.http_build_query($brand))->assertOk()->assertJsonPath('data.memberships.0.status','expired');
    expect($member->charges()->count())->toBe(1);
})->with(['marketplace','provider_site']);

it('reconciles a first instalment paid before the purchase response and repeated paid webhooks exactly once', function () {
    $this->travelTo(\Illuminate\Support\Carbon::parse('2027-01-31 12:00','UTC'));
    membershipPackage($this,'term_end');
    $this->program->update(['billing_interval'=>'term','monthly_price'=>300,'listing_details'=>array_merge($this->program->listing_details, [
        'type'=>'course','access_window'=>'fixed','term_starts_on'=>'2027-02-10','term_ends_on'=>'2027-05-31','billing_mode'=>'manual',
    ])]);
    $this->actingAs($this->buyer);
    $quote=$this->getJson('/api/marketplace/programs/'.$this->program->uuid.'/billing-quote?payment_option=monthly')->assertOk()->json('data');
    $anchor=now('UTC');
    $sub=['id'=>'sub_paid_race','status'=>'active','customer'=>'cus_returning','start_date'=>$anchor->timestamp,'billing_cycle_anchor'=>$anchor->timestamp,
        'current_period_end'=>$anchor->copy()->addMonthNoOverflow()->timestamp,'cancel_at'=>$anchor->copy()->addMonthsNoOverflow(3)->timestamp,
        'latest_invoice'=>'in_paid_race','items'=>['data'=>[['price'=>['currency'=>'qar','unit_amount'=>8000]]]]];
    $invoice=['id'=>'in_paid_race','currency'=>'qar','subscription'=>$sub['id'],'status'=>'paid','amount_due'=>8000,'amount_paid'=>8000,
        'hosted_invoice_url'=>'https://invoice.stripe.com/i/paid-race',
        'lines'=>['data'=>[['type'=>'subscription','period'=>['start'=>$sub['start_date'],'end'=>$sub['current_period_end']]]]]];
    $event=fn (string $type,array $metadata)=>Event::constructFrom(['type'=>$type,'data'=>['object'=>[
        'object'=>'invoice','id'=>$invoice['id'],'subscription'=>$sub['id'],'subscription_details'=>['metadata'=>$metadata],
    ]]]);
    $this->gateway->shouldReceive('subscription')->with($sub['id'])->andReturnUsing(function () use (&$sub) { return $sub; });
    $this->gateway->shouldReceive('invoice')->with($invoice['id'])->andReturnUsing(function () use (&$invoice) { return $invoice; });
    $this->gateway->shouldReceive('fixedSubscription')->once()->andReturnUsing(function ($order) use (&$sub, &$invoice, $quote, $event) {
        $sub['metadata']=['source'=>'member_subscription','reference'=>$order->reference,'terms_fingerprint'=>$quote['fingerprint']];
        $invoice['payment_intent']=membershipSession($order)['payment_intent'];
        // The paid event reaches Bookboll before the create response with its older status.
        app(StripeService::class)->handleWebhookEvent($event('invoice.paid',$sub['metadata']));
        expect(Payment::count())->toBe(1);
        return array_replace($sub,['status'=>'incomplete']);
    });
    $this->postJson($this->publicPath,['request_id'=>(string)Str::uuid(),'accepted_terms'=>true,'terms_fingerprint'=>$quote['fingerprint'],'payment_option'=>'monthly'])
        ->assertOk()->assertJsonPath('data.url',$invoice['hosted_invoice_url']);
    foreach (['invoice.paid','invoice.payment_succeeded'] as $type) app(StripeService::class)->handleWebhookEvent($event($type,$sub['metadata']));
    $member=ProviderMember::sole();
    $payment=Payment::sole();
    $order=MembershipCollection::where('stripe_invoice_id',$invoice['id'])->sole();
    expect($order->payment_id)->toEqual($payment->id)->and($order->status)->toBe('paid')->and($member->charges()->count())->toBe(1)
        ->and(ProviderMemberPayment::sole()->platform_fee_minor)->toEqual(800)->and($payment->stripe_invoice_url)->toBe($invoice['hosted_invoice_url']);
    $entries=BusinessWalletEntry::orderBy('id')->get();
    expect($entries->pluck('payment_id')->unique()->values()->all())->toBe([$payment->id])
        ->and($entries->pluck('amount_minor','type')->all())->toBe(['online_payment'=>4200,'platform_fee'=>-420,'processing_fee'=>-213])
        ->and($entries)->toHaveCount(3)->and((int)$entries->sum('amount_minor'))->toBe(3567);
    $this->getJson('/api/marketplace/my-online-memberships')->assertOk()->assertJsonCount(1,'data.memberships')
        ->assertJsonPath('data.memberships.0.status','upcoming')->assertJsonPath('data.memberships.0.auto_status','active')
        ->assertJsonPath('data.memberships.0.starts_on','2027-02-10')->assertJsonPath('data.memberships.0.ends_on','2027-05-31')
        ->assertJsonPath('data.memberships.0.payment_action',null)->assertJsonPath('data.memberships.0.next_due_on','2027-02-28');
    $this->travelTo(\Illuminate\Support\Carbon::parse('2027-02-10 12:00','UTC'));
    $this->getJson('/api/marketplace/my-online-memberships')->assertOk()->assertJsonPath('data.memberships.0.status','active');
});

it('caps monthly packages at Stripe, pays successive instalments once, and honors the chosen cancellation boundary', function (string $cancel, bool $dated) {
    $this->travelTo(\Illuminate\Support\Carbon::parse('2027-01-31 12:00','UTC'));
    membershipPackage($this,$cancel);
    if ($dated) {
        $this->program->update(['billing_interval'=>'term','monthly_price'=>300,'listing_details'=>array_merge($this->program->listing_details, [
            'access_window'=>'fixed','type'=>'course','billing_mode'=>'manual','term_starts_on'=>'2027-02-10','term_ends_on'=>'2027-05-31',
        ])]);
    }
    $this->actingAs($this->buyer);
    $quote=$this->getJson('/api/marketplace/programs/'.$this->program->uuid.'/billing-quote?payment_option=monthly')->assertOk()->json('data');
    $start=now('UTC')->timestamp;
    $end=now('UTC')->addMonthsNoOverflow(3)->timestamp;
    $next=now('UTC')->addMonthNoOverflow()->timestamp;
    $sub=['id'=>'sub_pkg','status'=>'incomplete','start_date'=>$start,'billing_cycle_anchor'=>$start,'cancel_at'=>$end,
        'current_period_end'=>$next,'latest_invoice'=>'in_pkg_1','customer'=>'cus_pkg',
        'items'=>['data'=>[['price'=>['currency'=>'qar','unit_amount'=>8000]]]]];
    $invoice=['id'=>'in_pkg_1','status'=>'open','currency'=>'qar','subscription'=>'sub_pkg','amount_due'=>8000,'amount_paid'=>0,
        'hosted_invoice_url'=>'https://invoice.stripe.com/i/package','lines'=>['data'=>[['type'=>'subscription','period'=>['start'=>$start,'end'=>$next]]]]];
    $this->gateway->shouldReceive('fixedSubscription')->once()->andReturnUsing(function ($order) use(&$sub,$quote) {
        $sub['metadata']=['source'=>'member_subscription','reference'=>$order->reference,'terms_fingerprint'=>$quote['fingerprint']];
        return $sub;
    });
    $this->gateway->shouldReceive('invoice')->andReturnUsing(function () use (&$invoice) {return $invoice;});
    $this->gateway->shouldReceive('subscription')->andReturnUsing(function () use (&$sub) {return $sub;});
    $this->postJson($this->publicPath,['request_id'=>(string)Str::uuid(),'accepted_terms'=>true,'terms_fingerprint'=>$quote['fingerprint'],'payment_option'=>'monthly'])
        ->assertOk()->assertJsonPath('data.url','https://invoice.stripe.com/i/package');
    $member=ProviderMember::sole();
    $contract=MembershipCollection::whereNotNull('stripe_subscription_id')->sole();
    $account='/api/marketplace/my-online-memberships';
    $this->getJson($account)->assertOk()->assertJsonPath('data.memberships.0.payment_action.kind','resolve_invoice');
    expect(BusinessWalletEntry::count())->toBe(0);
    $register='/api/admin/provider-members';
    $this->actingAs($this->owner)->getJson($register.'?program_id='.$this->program->id)->assertOk()
        ->assertJsonPath('data.members.0.id',$member->id);
    $this->getJson($register.'/'.$member->id)->assertOk()->assertJsonPath('data.member.effective_status','paused')
        ->assertJsonPath('data.member.package_terms.payment_option','monthly')->assertJsonCount(0,'data.payments');
    $this->actingAs($this->buyer);
    $sub['status']='active';
    $invoice['status']='paid'; $invoice['amount_paid']=8000; $invoice['payment_intent']=membershipSession($contract)['payment_intent'];
    $this->travel(11)->seconds();
    // A read following the initial hosted invoice also reconciles when its webhook has been delayed.
    $this->getJson($account)->assertOk()->assertJsonPath('data.memberships.0.auto_status','active')
        ->assertJsonPath('data.memberships.0.can_cancel',$cancel==='period_end')->assertJsonPath('data.memberships.0.package_ends_on',$dated ? '2027-06-01' : '2027-04-30');
    expect(Payment::count())->toBe(1);
    $this->actingAs($this->owner)->getJson($register.'/'.$member->id)->assertOk()->assertJsonPath('data.member.effective_status',$dated ? 'upcoming' : 'active')
        ->assertJsonPath('data.member.charges.0.status','paid')->assertJsonPath('data.member.charges.0.online_link_open',false)
        ->assertJsonPath('data.payments.0.platform_fee',8);
    $this->actingAs($this->buyer);
    if ($cancel==='period_end') {
        $this->gateway->shouldReceive('cancelSubscription')->once()->with('sub_pkg',$next,false,'early-end-package:'.$contract->reference)->andReturnUsing(function () use(&$sub,$next){
            $sub['cancel_at']=$next; return $sub;
        });
    }
    $this->postJson($account.'/'.$member->id.'/state',['action'=>'cancel'])->assertOk();
    if ($cancel==='period_end') {
        $this->getJson($account)->assertOk()->assertJsonPath('data.memberships.0.cancel_scheduled_for','2027-02-28')->assertJsonPath('data.memberships.0.next_due_on',null);
        expect($member->fresh()->ends_on)->toBe('2027-02-27'); return;
    }
    for ($i=1;$i<3;$i++) {
        $from=\Carbon\CarbonImmutable::createFromTimestamp($start,'UTC')->addMonthsNoOverflow($i);
        $to=\Carbon\CarbonImmutable::createFromTimestamp($start,'UTC')->addMonthsNoOverflow($i+1);
        $sub['current_period_end']=$to->timestamp; $sub['latest_invoice']=$invoice['id']='in_pkg_'.($i+1);
        $invoice['lines']['data'][0]['period']=['start'=>$from->timestamp,'end'=>$to->timestamp];
        $invoice['payment_intent']['id']='pi_pkg_'.$i;
        $invoice['payment_intent']['latest_charge']['id']='ch_pkg_'.$i;
        $invoice['payment_intent']['latest_charge']['balance_transaction']['id']='txn_pkg_'.$i;
        app(\App\Services\AutomaticMembershipBilling::class)->invoice($invoice['id']);
        app(\App\Services\AutomaticMembershipBilling::class)->invoice($invoice['id']);
    }
    $this->getJson($account)->assertOk()->assertJsonPath('data.memberships.0.next_due_on',null);
    expect(Payment::count())->toBe(3)->and((int)ProviderMemberPayment::sum('platform_fee_minor'))->toBe(2400)
        ->and((int)BusinessWalletEntry::sum('amount_minor'))->toBe(10701)->and($member->charges()->count())->toBe(3);
    $this->travelTo(\Illuminate\Support\Carbon::createFromTimestamp($end)->addMinute());
    $sub['status']='canceled';$sub['ended_at']=$end;
    app(\App\Services\AutomaticMembershipBilling::class)->refreshPackage($contract);
    $this->getJson($account)->assertOk()->assertJsonPath('data.memberships.0.status',$dated ? 'active' : 'expired');
    if ($dated) {
        expect($member->fresh()->starts_on)->toBe('2027-02-10')->and($member->fresh()->ends_on)->toBe('2027-05-31');
        $this->getJson($account)->assertOk()->assertJsonPath('data.memberships.0.billing_complete',true)
            ->assertJsonPath('data.memberships.0.next_due_on',null)->assertJsonCount(3,'data.memberships.0.installment_dates');
        $this->travelTo(\Illuminate\Support\Carbon::parse('2027-06-01 12:00','UTC'));
        $this->getJson($account)->assertOk()->assertJsonPath('data.memberships.0.status','expired');
        expect(Payment::count())->toBe(3);
    }
})->with(['period_end','term_end'])->with([false,true]);

it('pauses dated term check-in after a declined second instalment and restores it once the hosted invoice is paid', function (string $channel) {
    $start = \Carbon\CarbonImmutable::parse('2027-01-03 12:00','UTC');
    $this->travelTo($start);
    membershipPackage($this);
    $this->program->update(['billing_interval'=>'term','listing_details'=>array_merge($this->program->listing_details, [
        'type'=>'camp','access_window'=>'fixed','term_starts_on'=>'2027-01-03','term_ends_on'=>'2027-04-15','billing_mode'=>'manual',
    ])]);
    $brand = $channel === 'provider_site' ? ['brand_owner'=>(string)$this->owner->id] : [];
    $this->actingAs($this->buyer);
    $consent = function (array $site) {
        $quote = $this->getJson('/api/marketplace/programs/'.$this->program->uuid.'/billing-quote?'.http_build_query($site+['payment_option'=>'monthly']))
            ->assertOk()->json('data');
        return $site+['request_id'=>(string)Str::uuid(),'payment_option'=>'monthly','terms_fingerprint'=>$quote['fingerprint'],'accepted_terms'=>true];
    };
    $sub = ['id'=>'sub_term_decline','status'=>'active','start_date'=>$start->timestamp,'billing_cycle_anchor'=>$start->timestamp,
        'customer'=>'cus_term','latest_invoice'=>'in_term_first','current_period_end'=>$start->addMonth()->timestamp,
        'cancel_at'=>$start->addMonths(3)->timestamp,'items'=>['data'=>[['price'=>['currency'=>'qar','unit_amount'=>8000]]]]];
    $invoices = [];
    $this->gateway->shouldReceive('fixedSubscription')->once()->andReturnUsing(function ($order) use (&$sub,&$invoices,$start) {
        $sub['metadata'] = ['source'=>'member_subscription','reference'=>$order->reference,'terms_fingerprint'=>$order->terms['sale_quote']['fingerprint']];
        foreach (['in_term_first','in_term_second'] as $i=>$id) {
            $pi = membershipSession($order)['payment_intent'];
            $pi['id'] .= $i; $pi['latest_charge']['id'] .= $i; $pi['latest_charge']['balance_transaction']['id'] .= $i;
            $pi['latest_charge']['created'] = $start->addMonths($i)->timestamp;
            $invoices[$id] = ['id'=>$id,'subscription'=>$sub['id'],'currency'=>'qar','amount_due'=>8000,'amount_paid'=>$i ? 0 : 8000,
                'status'=>$i ? 'open' : 'paid','payment_intent'=>$pi,'hosted_invoice_url'=>'https://invoice.stripe.com/i/'.$id,
                'lines'=>['data'=>[['type'=>'subscription','period'=>['start'=>$start->addMonths($i)->timestamp,'end'=>$start->addMonths($i+1)->timestamp]]]]];
        }
        return $sub;
    });
    $this->gateway->shouldReceive('subscription')->with($sub['id'])->andReturnUsing(function () use (&$sub) { return $sub; });
    $this->gateway->shouldReceive('invoice')->andReturnUsing(function ($id) use (&$invoices) { return $invoices[$id]; });
    $this->postJson($this->publicPath,$consent($brand))->assertOk();
    $member = ProviderMember::sole();
    $this->travelTo($start->addMonth()->addHour());
    $date = now('UTC')->toDateString();
    $sub['status']='past_due'; $sub['latest_invoice']='in_term_second'; $sub['current_period_end']=$start->addMonths(2)->timestamp;
    $event = fn ($type,$payload)=>Event::constructFrom(['type'=>$type,'data'=>['object'=>$payload]]);
    // The subscription status can arrive before the failed invoice with the customer recovery URL.
    app(StripeService::class)->handleWebhookEvent($event('customer.subscription.updated', $sub+['object'=>'subscription']));
    $account = '/api/marketplace/my-online-memberships?'.http_build_query($brand+['program'=>$this->program->uuid]);
    $this->getJson($account)->assertOk()->assertJsonCount(1,'data.memberships')->assertJsonPath('data.memberships.0.status','paused')
        ->assertJsonPath('data.memberships.0.auto_status','past_due')->assertJsonPath('data.memberships.0.payment_action.kind','resolve_invoice')
        ->assertJsonPath('data.memberships.0.payment_action.url',$invoices['in_term_second']['hosted_invoice_url'])
        ->assertJsonPath('data.memberships.0.payment_action.currency','QAR')->assertJsonPath('data.memberships.0.payment_action.amount',80);
    $opposite = $brand ? [] : ['brand_owner'=>(string)$this->owner->id];
    foreach ([$brand,$opposite] as $site) $this->postJson($this->publicPath,$consent($site))->assertConflict()->assertSee('already exists');
    expect(MembershipCollection::whereNull('contract_id')->count())->toBe(1)->and(ProviderMemberPayment::count())->toBe(1)
        ->and(BusinessWalletEntry::count())->toBe(3);

    $class=\App\Models\ProviderMemberClass::create(['program_id'=>$this->program->id,'name'=>'Wednesday camp','starts_on'=>$date,
        'starts_at'=>'10:00','ends_at'=>'11:00','weekdays'=>[now('UTC')->dayOfWeek],'active'=>true,'created_by'=>$this->owner->id]);
    $calendar = '/api/admin/membership-classes/'.$class->id.'/'.$date;
    $register = '/api/admin/provider-members/'.$member->id;
    $record = fn() => $this->postJson($register.'/attendance',['attended_on'=>$date,'session'=>'Afternoon camp','status'=>'present']);
    $checkIn = fn() => $this->postJson($calendar.'/attendance',['member_id'=>$member->id,'status'=>'present']);
    $this->actingAs($this->owner);
    $this->getJson($calendar)->assertOk()->assertJsonPath('data.members.0.status','paused')->assertJsonPath('data.members.0.balance',80);
    $record()->assertUnprocessable()->assertSee('My memberships');
    $checkIn()->assertUnprocessable()->assertSee('My memberships');
    expect($member->attendance()->count())->toBe(0);

    $invoices['in_term_second']['status']='paid'; $invoices['in_term_second']['amount_paid']=8000; $sub['status']='active';
    $this->travel(11)->seconds();
    $this->actingAs($this->buyer)->getJson($account)->assertOk()->assertJsonPath('data.memberships.0.status','active')
        ->assertJsonPath('data.memberships.0.payment_action',null)->assertJsonPath('data.memberships.0.next_due_on','2027-03-03');
    app(StripeService::class)->handleWebhookEvent($event('invoice.paid',['object'=>'invoice','id'=>'in_term_second','subscription'=>$sub['id']]));
    $this->actingAs($this->owner);
    $this->getJson($calendar)->assertOk()->assertJsonPath('data.members.0.status','active')->assertJsonPath('data.members.0.balance',0);
    $record()->assertOk(); $checkIn()->assertOk();
    expect($member->attendance()->count())->toBe(2)->and(ProviderMemberPayment::count())->toBe(2)->and(Payment::count())->toBe(2)
        ->and((int)ProviderMemberPayment::sum('platform_fee_minor'))->toBe(1600)->and(BusinessWalletEntry::count())->toBe(6)
        ->and((int)BusinessWalletEntry::sum('amount_minor'))->toBe(7134);
})->with(['marketplace','provider_site']);

it('recovers missed finite renewals after Stripe closes even if the invoice cursor has already passed them', function (string $closure) {
    $anchor = \Carbon\CarbonImmutable::parse('2027-01-03 12:00','UTC');
    $this->travelTo($anchor);
    membershipPackage($this);
    $this->program->update(['billing_interval'=>'term','listing_details'=>array_merge($this->program->listing_details, [
        'type'=>'course','access_window'=>'fixed','term_starts_on'=>'2027-01-03','term_ends_on'=>'2027-04-15','billing_mode'=>'manual',
    ])]);
    $this->actingAs($this->buyer);
    $quote = $this->getJson('/api/marketplace/programs/'.$this->program->uuid.'/billing-quote?payment_option=monthly')->assertOk()->json('data');
    $end = $anchor->addMonthsNoOverflow(3)->timestamp;
    $sub = ['id'=>'sub_missed','status'=>'active','customer'=>'cus_test','start_date'=>$anchor->timestamp,'billing_cycle_anchor'=>$anchor->timestamp,
        'current_period_end'=>$anchor->addMonthNoOverflow()->timestamp,'cancel_at'=>$end,'latest_invoice'=>'in_month_0',
        'items'=>['data'=>[['price'=>['currency'=>'qar','unit_amount'=>8000]]]]];
    $invoices = [];
    $this->gateway->shouldReceive('fixedSubscription')->once()->andReturnUsing(function ($order) use (&$sub,&$invoices,$anchor,$quote) {
        $sub['metadata'] = ['source'=>'member_subscription','reference'=>$order->reference,'terms_fingerprint'=>$quote['fingerprint']];
        for ($i=0;$i<3;$i++) {
            $id = 'in_month_'.$i;
            $pi = membershipSession($order)['payment_intent'];
            $pi['id'] .= $i;
            $pi['latest_charge']['id'] .= $i;
            $pi['latest_charge']['balance_transaction']['id'] .= $i;
            $pi['latest_charge']['created'] = $anchor->addMonthsNoOverflow($i)->timestamp;
            $invoices[$id] = ['id'=>$id,'status'=>'paid','amount_due'=>8000,'amount_paid'=>8000,'currency'=>'qar',
                'subscription'=>$sub['id'],'hosted_invoice_url'=>'https://invoice.stripe.com/i/'.$id,'payment_intent'=>$pi,
                'lines'=>['data'=>[['type'=>'subscription','period'=>['start'=>$anchor->addMonthsNoOverflow($i)->timestamp,'end'=>$anchor->addMonthsNoOverflow($i+1)->timestamp]]]]];
        }
        return $sub;
    });
    $this->gateway->shouldReceive('subscription')->with($sub['id'])->andReturnUsing(function () use (&$sub) { return $sub; });
    $this->gateway->shouldReceive('invoice')->andReturnUsing(function ($id) use (&$invoices) { return $invoices[$id]; });
    $this->postJson($this->publicPath,['request_id'=>(string)Str::uuid(),'accepted_terms'=>true,'terms_fingerprint'=>$quote['fingerprint'],'payment_option'=>'monthly'])->assertOk();
    expect(Payment::count())->toBe(1);
    $contract = MembershipCollection::whereNotNull('stripe_subscription_id')->sole();
    $this->travelTo($anchor->addMonthsNoOverflow(3)->addMinute());
    $sub['status'] = 'canceled';
    $sub['ended_at'] = $sub['current_period_end'] = $end;
    $sub['latest_invoice'] = 'in_month_2';
    $state = $contract->billing_state;
    $state['last_scan'] = now()->subMinutes(5)->timestamp;
    $state['next_sync'] = $closure === 'missed event' ? now()->timestamp : now()->addHours(6)->timestamp;
    $contract->update(['billing_state'=>$state]);

    if ($closure === 'missed event') {
        $this->gateway->shouldReceive('recentInvoiceIds')->once()->with($sub['id'],$state['last_scan']-86400)->andReturn([]);
        $this->artisan('memberships:sync-payments')->assertSuccessful();
    } else {
        app(StripeService::class)->handleWebhookEvent(Event::constructFrom(['type'=>'customer.subscription.deleted','data'=>['object'=>[
            'id'=>$sub['id'],'object'=>'subscription','metadata'=>$sub['metadata'],
        ]]]));
        if ($closure === 'previously retired') {
            MembershipCollection::whereKey($contract->id)->update(['billing_state->next_sync'=>null]);
        }
    }
    if ($closure !== 'previously retired') expect($contract->fresh()->billing_state['next_sync'])->toEqual(now()->timestamp);

    // Stripe first lists only two instalments. Keep retrying a completed three-payment term.
    $this->gateway->shouldReceive('recentInvoiceIds')->twice()->with($sub['id'],0)
        ->andReturn(['in_month_1','in_month_0'],['in_month_2','in_month_1','in_month_0']);
    $this->artisan('memberships:sync-payments')->assertSuccessful();
    expect(Payment::count())->toBe(2)->and($contract->fresh()->billing_state['next_sync'])->toEqual(now()->addHours(6)->timestamp);
    $this->travel(6)->hours();
    $this->artisan('memberships:sync-payments')->assertSuccessful();
    $this->artisan('memberships:sync-payments')->assertSuccessful();
    $state = $contract->fresh()->billing_state;
    expect($state['next_sync'])->toBeNull()->and($state['terminal_invoices_checked_at'])->toEqual(now()->timestamp)
        ->and($state['billing_complete'])->toBeTrue()->and(ProviderMember::sole()->ends_on)->toBe('2027-04-15')
        ->and(ProviderMemberPayment::count())->toBe(3)->and(Payment::count())->toBe(3)->and(BusinessWalletEntry::count())->toBe(9)
        ->and((int)BusinessWalletEntry::sum('amount_minor'))->toBe(10701);
})->with(['subscription event','missed event','previously retired']);

it('keeps staff-created monthly package dues within the agreed term', function () {
    $this->travelTo(\Illuminate\Support\Carbon::parse('2027-01-31 12:00'));
    membershipPackage($this);
    $this->actingAs($this->owner);
    $body=['program_id'=>$this->program->id,'name'=>'Staff enrolment','starts_on'=>'2027-01-31','agreed_fee'=>1,'currency'=>'USD','billing_interval'=>'once'];
    $this->postJson('/api/admin/provider-members',$body)->assertUnprocessable();
    $this->postJson('/api/admin/provider-members',$body+['payment_option'=>'monthly'])->assertOk();
    $m=ProviderMember::sole();
    expect($m->agreed_fee)->toEqual(80)->and($m->ends_on)->toBe('2027-04-29')->and($m->currency)->toBe('QAR');
    $this->postJson('/api/admin/provider-members/'.$m->id.'/payments',['charge_id'=>$m->charges()->sole()->id,'request_id'=>(string)Str::uuid(),
        'amount'=>80,'paid_on'=>'2027-01-31','method'=>'cash'])->assertOk();
    expect(BusinessWalletDebt::count())->toBe(0);
    $this->travelTo(\Illuminate\Support\Carbon::parse('2027-05-10 12:00'));
    $m=app(ProviderMemberLedger::class)->sync($m);
    expect($m->charges()->count())->toBe(3)->and($m->effectiveStatus())->toBe('expired');
});

it('rejects hidden listings, unrelated storefronts and another provider’s member', function () {
    $member = membershipMember($this);
    $this->program->update(['show_on_marketplace' => false]);
    $body = ['request_id' => (string) Str::uuid()];
    $this->actingAs($this->buyer)->postJson($this->publicPath, $body)->assertNotFound();
    $this->postJson($this->publicPath, $body + ['brand_owner' => '0000000'])->assertNotFound();
    $other = User::factory()->create(['status' => 'active']);
    $other->assignRole('provider_admin');
    Business::create(['name'=>'Separate business', 'username'=>'separate-member-test', 'owner_id'=>$other->id, 'status'=>'active']);
    $this->actingAs($other)->postJson('/api/admin/provider-members/'.$member->id.'/online-link', ['charge_id' => $member->charges()->sole()->id])->assertNotFound();
    expect(MembershipCollection::count())->toBe(0);
});

it('keeps a membership share under process until its Stripe transaction has a successful bank payout', function () {
    config(['preview.workspace'=>false]);
    membershipOpen($this);
    $this->actingAs($this->buyer)->postJson($this->publicPath, ['request_id'=>(string) Str::uuid()])->assertOk();
    $order=MembershipCollection::sole();
    $session=membershipSession($order);
    $session['payment_intent']['latest_charge']['balance_transaction'] += ['status'=>'available','available_on'=>now()->subDay()->timestamp];
    $this->gateway->shouldReceive('retrieve')->andReturn($session);
    app(MembershipCollections::class)->refresh($order);
    $wallet=\App\Models\BusinessWallet::sole();
    $ledger=app(\App\Services\BusinessWalletLedger::class);
    expect($ledger->balances($wallet)['under_process_minor'])->toBe(3567)
        ->and($ledger->balances($wallet)['month_end_minor'])->toBe(0);
    walletStripePayoutEvidence($wallet);
    expect($ledger->balances($wallet)['month_end_minor'])->toBe(3567);
});

it('charges the dashboard collection rate only on the amount actually paid and posts it once', function (int $amount) {
    $member=membershipMember($this);$member->update(['access_payment_pending'=>true]);
    $charge=$member->charges()->sole();
    $path='/api/admin/provider-members/'.$member->id;
    membershipOpen($this);
    $this->actingAs($this->owner)->postJson($path.'/online-link',['charge_id'=>$charge->id,'amount'=>$amount,'expected_fee_rate'=>5])
        ->assertOk()->assertJsonPath('data.fee_rate',5)->assertJsonPath('data.amount',$amount);
    $order=MembershipCollection::sole();
    expect($order->amount_minor)->toBe($amount*100)->and(ProviderMemberPayment::count())->toBe(0)->and(BusinessWalletEntry::count())->toBe(0);
    expect($member->fresh()->effectiveStatus())->toBe('awaiting_payment');
    $this->program->forceFill(['membership_collection_commission_rate'=>22])->save();
    $pi=membershipSession($order)['payment_intent'];
    $pi['latest_charge']['balance_transaction']=['id'=>'txn_partial','currency'=>'qar','amount'=>$amount*100,'fee'=>130,'net'=>$amount*100-130];
    app(MembershipCollections::class)->settle($order,$pi);
    app(MembershipCollections::class)->settle($order,$pi);
    $p=Payment::sole();
    expect(ProviderMemberPayment::sole()->platform_fee_minor)->toBe($amount*5)
        ->and($p->financial_context['collection_fee'])->toBeTrue()
        ->and($p->financial_context['fee_minor'])->toBe($amount*5)
        ->and((int)BusinessWalletEntry::sum('amount_minor'))->toBe($amount*95-130)
        ->and(app(ProviderMemberLedger::class)->summary($member)['balance'])->toBe((float)(100-$amount))
        ->and($member->fresh()->effectiveStatus())->toBe($amount===100?'active':'awaiting_payment');
})->with([25,40,100]);

it('keeps a partial first payment pending until the remaining amount is recorded offline', function () {
    $member=membershipMember($this);$member->update(['access_payment_pending'=>true]);$charge=$member->charges()->sole();
    $this->actingAs($this->owner);
    $path='/api/admin/provider-members/'.$member->id;
    $body=['charge_id'=>$charge->id,'amount'=>40,'method'=>'cheque','paid_on'=>now()->toDateString(),'request_id'=>(string)Str::uuid()];
    $this->postJson($path.'/payments',$body)->assertOk();
    $this->getJson($path)->assertOk()->assertJsonPath('data.member.effective_status','awaiting_payment');
    $this->postJson($path.'/attendance',['attended_on'=>now()->toDateString(),'session'=>'Drop-in visit','status'=>'present'])->assertUnprocessable();
    $this->postJson($path.'/payments',array_replace($body,['request_id'=>(string)Str::uuid(),'amount'=>60]))->assertOk();
    $this->getJson($path)->assertOk()->assertJsonPath('data.member.effective_status','active')->assertJsonPath('data.member.balance',0);
    expect(MembershipCollection::count())->toBe(0)->and(Payment::count())->toBe(0);
});

it('rejects invalid partial amounts and changed fees without creating a payable link', function () {
    $member=membershipMember($this);$path='/api/admin/provider-members/'.$member->id.'/online-link';$charge=$member->charges()->sole();
    $this->actingAs($this->owner);
    foreach([0,-1,101,0.001] as $amount) $this->postJson($path,['charge_id'=>$charge->id,'amount'=>$amount])->assertUnprocessable();
    $this->postJson($path,['charge_id'=>$charge->id,'amount'=>40,'expected_fee_rate'=>10])->assertConflict();
    expect(MembershipCollection::count())->toBe(0);
});

it('refreshes a completed online payment before a stale collection screen can offer collection', function () {
    $member=membershipMember($this);$path='/api/admin/provider-members/'.$member->id;$charge=$member->charges()->sole();
    membershipOpen($this);
    $this->actingAs($this->owner)->postJson($path.'/online-link',['charge_id'=>$charge->id,'amount'=>100])->assertOk();
    $order=MembershipCollection::sole();$this->gateway->shouldReceive('retrieve')->andReturn(membershipSession($order));
    $this->getJson($path.'?refresh_payments=1')->assertOk()->assertJsonPath('data.member.balance',0)->assertJsonPath('data.member.charges.0.online_link_open',false);
    $this->postJson($path.'/online-link',['charge_id'=>$charge->id,'amount'=>100])->assertConflict();
    expect(MembershipCollection::count())->toBe(1)->and(ProviderMemberPayment::count())->toBe(1);
});

it('keeps an owned membership collection split in Bookboll without crediting an external provider', function () {
    $this->program->forceFill(['operator_type'=>'bookboll','operating_business_id'=>null])->save();
    $member=membershipMember($this);$charge=$member->charges()->sole();
    $order=\Illuminate\Support\Facades\DB::transaction(fn()=>app(MembershipCollections::class)->periodOrder($member,$charge->id,$this->owner->id,'dashboard',null,40));
    app(MembershipCollections::class)->settle($order,membershipSession($order)['payment_intent']);
    $p=Payment::sole();
    expect($order->business_id)->toBeNull()->and($p->financial_context['fee_minor'])->toBe(200)
        ->and((int)$p->ownedAllocations()->where('bucket','platform')->sole()->amount_minor)->toBe(200)
        ->and((int)$p->ownedAllocations()->where('bucket','venue')->sole()->amount_minor)->toBe(3800)
        ->and(BusinessWalletEntry::count())->toBe(0);
});

it('uses separate membership collection overrides without changing website rates', function () {
    $policy=\App\Support\CommissionPolicy::class;
    expect($policy::membershipRate($this->program,'collection')['rate'])->toBe(5.0);
    $this->business->forceFill(['membership_collection_commission_rate'=>6])->save();
    expect($policy::membershipRate($this->program->fresh(),'collection'))->toBe(['rate'=>6.0,'source'=>'business']);
    $this->program->venue->forceFill(['membership_collection_commission_rate'=>7])->save();
    expect($policy::membershipRate($this->program->fresh(),'collection'))->toBe(['rate'=>7.0,'source'=>'venue']);
    $this->program->forceFill(['membership_collection_commission_rate'=>0])->save();
    expect($policy::membershipRate($this->program->fresh(),'collection'))->toBe(['rate'=>0.0,'source'=>'listing'])
        ->and($policy::membershipRate($this->program->fresh(),'provider_site')['rate'])->toBe(10.0);
});

it('batch two allocates combined partial collections once and reconciles refunds across every receipt', function () {
    $m=membershipMember($this);$ledger=app(ProviderMemberLedger::class);
    $m=$ledger->advance($m,2,$m->next_due_on);
    $charges=$m->charges()->orderBy('id')->get();
    $items=$charges->map(fn($c)=>['charge_id'=>$c->id,'amount'=>33.33])->all();
    $service=app(MembershipCollections::class);
    $ref=(string)Str::uuid();
    $order=$service->combinedOrder($m,$items,$this->owner->id,$ref,5,30);
    expect($order->amount_minor)->toBe(9999)->and($order->expires_at->timestamp)->toBe(now()->addMinutes(30)->timestamp);
    expect($ledger->summary($m)['charges']->where('online_link_open',true)->count())->toBe(3);
    expect($service->combinedOrder($m,$items,$this->owner->id,$ref,5,30)->id)->toBe($order->id);
    $pi=membershipSession($order)['payment_intent'];
    $pi['latest_charge']['balance_transaction']=['id'=>'txn_combined','currency'=>'qar','amount'=>9999,'fee'=>130,'net'=>9869];
    $service->settle($order,$pi);$service->settle($order,$pi);
    expect(Payment::count())->toBe(1)->and(ProviderMemberPayment::count())->toBe(3)
        ->and((int)ProviderMemberPayment::sum('platform_fee_minor'))->toBe(500)
        ->and((int)BusinessWalletEntry::sum('amount_minor'))->toBe(9369)
        ->and($ledger->summary($m)['balance'])->toBe(200.01);
    expect(\App\Support\StoredPaymentAllocationCheck::inspect())->toBe(['checked_receipts'=>1,'invalid_receipts'=>0]);
    $last = ProviderMemberPayment::orderByDesc('id')->first();
    $last->increment('platform_fee_minor');
    expect(\App\Support\StoredPaymentAllocationCheck::inspect()['invalid_receipts'])->toBe(1);
    $last->decrement('platform_fee_minor');
    $receipts=app(\App\Services\TransactionRecords::class)->receipts($this->owner,$m);
    expect($receipts->pluck('payment_id')->unique()->all())->toBe([Payment::sole()->id]);
    $payment=Payment::sole();$payment->forceFill(['processor_adjustment'=>['loss_minor'=>1000]])->saveQuietly();
    app(\App\Services\MembershipReceiptReconciliation::class)->sync($payment->fresh());
    expect((float)ProviderMemberPayment::sum('reversed_amount'))->toBe(10.0);
    $payment->forceFill(['status'=>'refunded'])->saveQuietly();
    app(\App\Services\MembershipReceiptReconciliation::class)->sync($payment->fresh());
    expect((float)ProviderMemberPayment::sum('reversed_amount'))->toBe(99.99)->and($ledger->summary($m)['balance'])->toBe(300.0);
});

it('batch two protects every selected period from duplicate links and offline collection', function () {
    $m=membershipMember($this);$m=app(ProviderMemberLedger::class)->advance($m,1,$m->next_due_on);
    $charges=$m->charges()->get();$items=$charges->map(fn($c)=>['charge_id'=>$c->id,'amount'=>40])->all();
    $order=app(MembershipCollections::class)->combinedOrder($m,$items,$this->owner->id,(string)Str::uuid(),5,0);
    $this->actingAs($this->owner);
    $second=$charges->last();
    $this->postJson('/api/admin/provider-members/'.$m->id.'/payments',['request_id'=>(string)Str::uuid(),'charge_id'=>$second->id,'amount'=>10,'method'=>'cash','paid_on'=>now()->toDateString()])->assertConflict();
    $this->postJson('/api/admin/provider-members/'.$m->id.'/combined-link',['request_id'=>(string)Str::uuid(),'items'=>[$items[1]],'expected_fee_rate'=>5,'timeout_minutes'=>0])->assertConflict();
    expect(MembershipCollection::count())->toBe(1)->and(ProviderMemberPayment::count())->toBe(0);
});

it('batch two preserves month-end anchors promotional cycles and fixed end dates when preparing advances', function () {
    $this->travelTo(\Illuminate\Support\Carbon::parse('2027-01-31 12:00'));
    $m=membershipMember($this);$m->update(['agreed_fee'=>50,'ends_on'=>'2027-03-30','offline_listing_terms'=>['offer_cycles'=>1,'regular_amount'=>100]]);
    $this->actingAs($this->owner);$path='/api/admin/provider-members/'.$m->id.'/advance-periods';
    $this->postJson($path,['periods'=>1,'expected_next_due_on'=>'2027-02-28'])->assertOk();
    expect($m->fresh()->next_due_on)->toBe('2027-03-31')->and((float)$m->charges()->latest('id')->first()->amount)->toBe(100.0);
    $this->postJson($path,['periods'=>1,'expected_next_due_on'=>'2027-02-28'])->assertConflict();
    $this->postJson($path,['periods'=>1,'expected_next_due_on'=>'2027-03-31'])->assertUnprocessable();
    $this->travelTo(\Illuminate\Support\Carbon::parse('2027-03-15'));
    app(ProviderMemberLedger::class)->sync($m);
    expect($m->charges()->count())->toBe(2)->and(ProviderMemberPayment::count())->toBe(0);
});

it('batch two closes timed links while retaining existing and awaiting-payment membership access', function (bool $pending) {
    $m=membershipMember($this);$m->update(['access_payment_pending'=>$pending]);
    $order=app(MembershipCollections::class)->combinedOrder($m,[['charge_id'=>$m->charges()->sole()->id,'amount'=>100]],$this->owner->id,(string)Str::uuid(),5,10);
    $order->update(['session_id'=>'cs_deadline','url'=>'https://checkout.stripe.com/deadline']);
    $open=membershipSession($order,true,false);$expired=$open;$expired['status']='expired';
    $this->gateway->shouldReceive('retrieve')->with('cs_deadline')->once()->andReturn($open);
    $this->gateway->shouldReceive('expire')->with('cs_deadline')->once();
    $this->gateway->shouldReceive('retrieve')->with('cs_deadline')->once()->andReturn($expired);
    $this->travel(11)->minutes();$this->artisan('memberships:expire-payment-links')->assertSuccessful();
    expect($order->fresh()->status)->toBe('expired')->and($m->fresh()->effectiveStatus())->toBe($pending?'awaiting_payment':'active')
        ->and(app(ProviderMemberLedger::class)->summary($m)['charges']->first()['online_link_open'])->toBeFalse();
})->with([true,false]);

it('batch two honours payment evidence that wins the timeout race', function (bool $processing) {
    $m=membershipMember($this);
    $order=app(MembershipCollections::class)->combinedOrder($m,[['charge_id'=>$m->charges()->sole()->id,'amount'=>100]],$this->owner->id,(string)Str::uuid(),5,10);
    $order->update(['session_id'=>'cs_race']);$session=membershipSession($order);
    if($processing){$session['payment_status']='unpaid';$session['payment_intent']['status']='processing';}
    $this->gateway->shouldReceive('retrieve')->andReturn($session);
    $this->gateway->shouldNotReceive('expire');
    $this->travel(11)->minutes();app(MembershipCollections::class)->expireDue($order);
    expect($order->fresh()->status)->toBe($processing?'open':'paid')->and($m->fresh()->status)->toBe('active');
    expect(ProviderMemberPayment::count())->toBe($processing?0:1);
})->with([false,true]);

it('batch two renews a never-timeout link only after the old Stripe session is definitively expired', function () {
    $m=membershipMember($this);$service=app(MembershipCollections::class);
    $order=$service->combinedOrder($m,[['charge_id'=>$m->charges()->sole()->id,'amount'=>100]],$this->owner->id,(string)Str::uuid(),5,0);
    $order->update(['session_id'=>'cs_old','url'=>'https://checkout.stripe.com/old']);
    $expired=membershipSession($order,true,false);$expired['status']='expired';
    $this->gateway->shouldReceive('retrieve')->with('cs_old')->andReturn($expired);
    $this->gateway->shouldReceive('create')->once()->withArgs(fn($o)=>$o->terms['checkout_attempt']===1)->andReturn(['id'=>'cs_new','url'=>'https://checkout.stripe.com/new']);
    $this->travel(2)->days();
    expect($service->link($order))->toBe('https://checkout.stripe.com/new')->and($order->fresh()->status)->toBe('open')
        ->and($order->fresh()->session_id)->toBe('cs_new')->and(MembershipCollection::count())->toBe(1)->and(ProviderMemberPayment::count())->toBe(0);
});

it('batch two serves a shared checkout and closes it from any included period', function () {
    $m=membershipMember($this);$m=app(ProviderMemberLedger::class)->advance($m,1,$m->next_due_on);
    $items=$m->charges()->get()->map(fn($c)=>['charge_id'=>$c->id,'amount'=>40])->all();
    membershipOpen($this);$this->actingAs($this->owner);
    $path='/api/admin/provider-members/'.$m->id;
    $response=$this->postJson($path.'/combined-link',['request_id'=>(string)Str::uuid(),'items'=>$items,'expected_fee_rate'=>5,'timeout_minutes'=>60]);
    $response->assertOk()->assertJsonPath('data.amount',80)->assertJsonPath('data.period_count',2)->assertJsonPath('data.fee_rate',5);
    $order=MembershipCollection::sole();expect($response->json('data.url'))->toEndWith('/api/membership-pay/'.$order->reference);
    $open=membershipSession($order,true,false);$expired=$open;$expired['status']='expired';
    $this->get('/api/membership-pay/'.$order->reference)->assertRedirect(\App\Support\StorefrontUrl::path('/pay-membership').'#reference='.$order->reference);
    $this->gateway->shouldReceive('retrieve')->once()->andReturn($open);
    $this->gateway->shouldReceive('expire')->once();
    $this->gateway->shouldReceive('retrieve')->once()->andReturn($expired);
    $this->postJson($path.'/close-link',['charge_id'=>$items[1]['charge_id']])->assertOk();
    expect($order->fresh()->status)->toBe('expired')->and(app(ProviderMemberLedger::class)->summary($m)['charges']->where('online_link_open',true)->count())->toBe(0);
});

it('batch two validates combined amounts period ownership duplicates and timeout choices', function () {
    $m=membershipMember($this);$other=membershipMember($this);$this->actingAs($this->owner);
    $path='/api/admin/provider-members/'.$m->id.'/combined-link';
    $body=['request_id'=>(string)Str::uuid(),'items'=>[['charge_id'=>$m->charges()->sole()->id,'amount'=>40]],'expected_fee_rate'=>5,'timeout_minutes'=>0];
    $this->postJson($path,array_replace($body,['items'=>[['charge_id'=>$other->charges()->sole()->id,'amount'=>40]]]))->assertNotFound();
    $this->postJson($path,array_replace($body,['items'=>[$body['items'][0],$body['items'][0]]]))->assertUnprocessable();
    $this->postJson($path,array_replace($body,['items'=>[['charge_id'=>$body['items'][0]['charge_id'],'amount'=>101]]]))->assertUnprocessable();
    $this->postJson($path,array_replace($body,['timeout_minutes'=>5]))->assertUnprocessable();
    expect(MembershipCollection::count())->toBe(0);
});

it('creates one pending first period for a future dashboard enrolment and blocks attendance', function () {
    $quote=\App\Support\StaffMembershipTerms::quote($this->program, null);
    $start=now()->addMonth()->toDateString();
    $body=['program_id'=>$this->program->id,'name'=>'New pending member','starts_on'=>$start,'terms_source'=>'listing',
        'terms_fingerprint'=>$quote['fingerprint'],'enrolment_reference'=>(string)Str::uuid(),'access_policy'=>'after_payment'];
    $this->actingAs($this->owner)->postJson('/api/admin/provider-members',$body)->assertOk()
        ->assertJsonPath('data.member.effective_status','awaiting_payment')->assertJsonCount(1,'data.member.charges');
    $member=ProviderMember::sole();
    $this->postJson('/api/admin/provider-members',$body)->assertOk();
    expect(ProviderMember::count())->toBe(1);
    $this->travel(95)->days();
    app(ProviderMemberLedger::class)->sync($member);
    expect($member->charges()->count())->toBe(1);
    $this->getJson('/api/admin/provider-members?status=awaiting_payment')->assertOk()->assertJsonPath('data.total',1);
    $this->getJson('/api/admin/provider-members?status=active')->assertOk()->assertJsonPath('data.total',0);
});
