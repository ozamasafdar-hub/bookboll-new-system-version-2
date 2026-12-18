<?php

use App\Models\{Business, BusinessWalletEntry, ClassProgram, CustomerBookingCredit as Credit, CustomerBookingCreditUse as CreditUse, MembershipCollection, Payment, ProviderMemberPayment, User, Venue};
use App\Services\{BookbollTreasury, CustomerBookingCredit, CustomerCreditQuote, MembershipCollections, MembershipCreditPayments};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Notification};
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function(){
    Notification::fake();
    config(['preview.enabled'=>false,'business_wallet.enabled'=>true,'business_wallet.settlement_currency'=>true]);
    $this->buyer=User::factory()->create();
    $this->owner=User::factory()->create();
    $this->business=Business::create(['owner_id'=>$this->owner->id,'name'=>'Credit club','username'=>'credit-'.Str::random(8),'status'=>'active']);
    $venue=Venue::create(['business_id'=>$this->business->id,'owner_user_id'=>$this->owner->id,'name'=>'Credit venue','status'=>'active']);
    $this->program=ClassProgram::create(['name'=>'Credit membership','venue_id'=>$venue->id,'owner_user_id'=>(string)$this->owner->id,
        'mapped_owner_user_id'=>$this->owner->id,'status'=>'active','currency'=>'AUD','monthly_price'=>100,'billing_interval'=>'once']);
    $this->source=Payment::withoutEvents(fn()=>Payment::forceCreate(['user_id'=>$this->buyer->id,'payment_id'=>'SOURCE','source_type'=>'event_join',
        'method'=>'online','type'=>'full','status'=>'paid','amount'=>100,'currency'=>'AUD','paid_at'=>now(),'charge_id'=>'ch_shared',
        'financial_context'=>['operator'=>'event_host','host_credit_minor'=>10000,'net_fee_minor'=>0],
        'processing_cost'=>['status'=>'confirmed','payer'=>'bookboll','settlement_currency'=>'AUD','settlement_payment_minor'=>10000,
            'settlement_bookboll_fee_minor'=>0,'settlement_fee_minor'=>0,'balance_transaction_id'=>'txn_shared']]));
    $account=app(BookbollTreasury::class)->account('recorded');
    DB::table('stripe_wallet_payouts')->insert(['payout_id'=>'po_shared','currency'=>'AUD','status'=>'paid','automatic'=>true,
        'reconciliation_status'=>'completed','payout_created_at'=>now()->subDay(),'arrival_at'=>now(),'paid_at'=>now(),'checked_at'=>now(),'transactions_synced_at'=>now()]);
    DB::table('stripe_wallet_payout_items')->insert(['payout_id'=>'po_shared','charge_id'=>'ch_shared','balance_transaction_id'=>'txn_shared','currency'=>'AUD']);
    DB::table('bookboll_wise_deposits')->insert(['account_id'=>$account->id,'wise_reference'=>'wise_shared','stripe_payout'=>'po_shared',
        'wise_balance'=>'test','received_minor'=>10000,'company_minor'=>0,'received_at'=>now()]);
    $this->credit=Credit::create(['user_id'=>$this->buyer->id,'payment_id'=>$this->source->id,'game_id'=>999999,'request_id'=>999999,
        'currency'=>'AUD','amount_minor'=>10000,'native_currency'=>'AUD','native_amount_minor'=>10000,'available_at'=>now()->subHour()]);
});

function sharedMembershipOrder($t,bool $dashboard=false): MembershipCollection {
    return MembershipCollection::create(['reference'=>(string)Str::uuid(),'program_id'=>$t->program->id,'customer_id'=>$t->buyer->id,
        'business_id'=>$t->business->id,'channel'=>$dashboard?'dashboard':'marketplace','title'=>'Credit membership','currency'=>'AUD',
        'amount_minor'=>10000,'interval'=>'once','status'=>'open','terms'=>['platform_fee'=>['rate'=>$dashboard?5:10,'source'=>'default'],'collection_fee'=>$dashboard]]);
}

it('settles full and split membership credit without inventing a gateway charge and charges collection fees only on cash',function(int $creditMinor,bool $dashboard){
    $this->credit->update(['amount_minor'=>$creditMinor,'native_amount_minor'=>$creditMinor]);
    $order=sharedMembershipOrder($this,$dashboard);
    $quote=app(CustomerCreditQuote::class)->create($this->buyer,'AUD',10000);
    app(MembershipCreditPayments::class)->reserve($order,$this->buyer,$quote['id']);
    app(MembershipCreditPayments::class)->reserve($order,$this->buyer,$quote['id']);
    $cash=10000-$creditMinor;
    $pi=$cash?['id'=>'pi_shared','status'=>'succeeded','latest_charge'=>['id'=>'ch_member','paid'=>true,'captured'=>true,
        'amount_captured'=>$cash,'currency'=>'aud','created'=>now()->timestamp,
        'balance_transaction'=>['id'=>'txn_member','amount'=>$cash,'fee'=>100,'net'=>$cash-100,'currency'=>'aud']]]:null;
    $service=app(MembershipCollections::class);
    expect($service->settle($order,$pi))->toBe('paid');
    expect($service->settle($order->fresh(),$pi))->toBe('paid');
    expect((int)round(ProviderMemberPayment::sum('amount')*100))->toBe(10000)
        ->and(ProviderMemberPayment::where('method','account_credit')->count())->toBe(1)
        ->and(CreditUse::where('state','spent')->count())->toBe(1)
        ->and(CreditUse::first()->booking_id)->toBeNull();
    $tender=Payment::findOrFail($order->terms['credit']['payment_id']);
    expect(\App\Support\StoredPaymentAllocationCheck::inspect()['invalid_receipts'])->toBe(0);
    $creditReceipt = ProviderMemberPayment::where('method','account_credit')->sole();
    $creditReceipt->increment('amount', 0.01);
    expect(\App\Support\StoredPaymentAllocationCheck::inspect()['invalid_receipts'])->toBe(1);
    $creditReceipt->decrement('amount', 0.01);
    expect($tender->charge_id)->toBeNull()->and($tender->processing_cost)->toBeNull();
    \Spatie\Permission\Models\Role::findOrCreate('super_admin','web');
    $actor=User::factory()->create(['status'=>'active']);$actor->assignRole('super_admin');
    $receipt=ProviderMemberPayment::where('method','account_credit')->sole();
    $this->actingAs($actor)->withHeader('from','admin-web');
    $this->getJson('/api/admin/payments/member-receipts/'.$receipt->id.'/review')
        ->assertOk()->assertJsonPath('data.state','resolved')->assertJsonPath('data.reference',$tender->payment_id);
    $report='/api/admin/payments/dashboard?report_version=2&group_by=stripe&presentation=receipts';
    $this->getJson($report.'&search=MR-'.str_pad($receipt->id,6,'0',STR_PAD_LEFT))
        ->assertOk()->assertJsonPath('data.payments.total',1)->assertJsonPath('data.summary.0.collected_sales',$creditMinor/100)
        ->assertJsonPath('data.review_count',0)->assertJsonPath('data.payments.data.0.membership_receipts','MR-'.str_pad($receipt->id,6,'0',STR_PAD_LEFT));
    $this->getJson($report)->assertOk()->assertJsonPath('data.summary.0.membership_sales',100);
    expect((int)ProviderMemberPayment::sum('platform_fee_minor'))->toBe($dashboard?(int)round($cash*.05):1000);
    $entry=BusinessWalletEntry::where('metadata->credit_payment_id',$tender->id)->sole();
    expect($entry->available_at->diffInDays(now(),true))->toBeGreaterThan(6);
    DB::transaction(fn()=>app(CustomerBookingCredit::class)->returnPayments([$tender->id]));
    DB::transaction(fn()=>app(CustomerBookingCredit::class)->returnPayments([$tender->id]));
    expect(CreditUse::first()->state)->toBe('returned')
        ->and(app(CustomerBookingCredit::class)->statement($this->buyer)['balances'][0]['available_minor'])->toBe($creditMinor);
})->with([4000,10000])->with([false,true]);

it('shares reservations across modules and releases an abandoned payment exactly once',function(){
    $first=sharedMembershipOrder($this);
    $quote=app(CustomerCreditQuote::class)->create($this->buyer,'AUD',10000);
    $stale=app(CustomerCreditQuote::class)->create($this->buyer,'AUD',10000);
    app(MembershipCreditPayments::class)->reserve($first,$this->buyer,$quote['id']);
    $event=Payment::create(['payment_id'=>'EVENT-TEST','source_type'=>'event_join','user_id'=>$this->buyer->id,'method'=>'online','status'=>'pending',
        'type'=>'full','amount'=>100,'currency'=>'AUD','financial_context'=>['operator'=>'event_host','hosted_game_id'=>1,'total_minor'=>10000,'net_fee_minor'=>1000]]);
    expect(fn()=>app(CustomerBookingCredit::class)->reserveSale($this->buyer,$event,$stale['id']))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
    expect(CreditUse::count())->toBe(1)->and($event->fresh()->amount)->toBe('100.00');
    $report=app(\App\Services\CustomerCreditPoolReport::class);
    $held=$report->show(['movement'=>'reserved'],$this->owner);
    expect($held['pool']['reserved_minor'])->toBe(10000)->and($held['activity_difference_minor'])->toBe(0)
        ->and($held['entries']->items()[0]['amount_minor'])->toBe(0);
    app(MembershipCreditPayments::class)->release($first);
    app(MembershipCreditPayments::class)->release($first);
    $released=$report->show(['movement'=>'released'],$this->owner);
    expect($released['pool']['reserved_minor'])->toBe(0)->and($released['entries']->total())->toBe(1)
        ->and($released['activity_minor'])->toBe(10000)->and($released['difference_minor'])->toBe(0);
    expect(app(CustomerBookingCredit::class)->statement($this->buyer)['balances'][0]['available_minor'])->toBe(10000);
});

it('records a zero-card first subscription invoice only after card verification',function(){
    $this->program->update(['billing_interval'=>'monthly','listing_details'=>['billing_mode'=>'automatic']]);
    $quote=\App\Support\MembershipBillingQuote::for($this->program,null,false);
    $contract=sharedMembershipOrder($this);
    $contract->update(['interval'=>'monthly','session_id'=>null,'terms'=>array_merge($contract->terms,['sale_quote'=>$quote,'stripe_terms_version'=>1])]);
    $credit=app(CustomerCreditQuote::class)->create($this->buyer,'AUD',10000);
    app(MembershipCreditPayments::class)->reserve($contract,$this->buyer,$credit['id']);
    $contract->update(['session_id'=>'cs_credit']);
    $sub=['id'=>'sub_credit','customer'=>'cus_credit','status'=>'active','start_date'=>now()->timestamp,'current_period_end'=>now()->addMonth()->timestamp,
        'latest_invoice'=>'in_credit','cancel_at'=>null,'metadata'=>['source'=>'member_subscription','reference'=>$contract->reference,'terms_fingerprint'=>$quote['fingerprint']],
        'items'=>['data'=>[['price'=>['currency'=>'aud','unit_amount'=>10000]]]]];
    $session=['id'=>'cs_credit','status'=>'open','mode'=>'subscription','subscription'=>'sub_credit','metadata'=>$sub['metadata']];
    $invoice=['id'=>'in_credit','subscription'=>'sub_credit','currency'=>'aud','status'=>'paid','amount_due'=>0,'amount_paid'=>0,
        'billing_reason'=>'subscription_create','lines'=>['data'=>[['type'=>'subscription','period'=>['start'=>now()->timestamp,'end'=>now()->addMonth()->timestamp]]]]];
    $gateway=Mockery::mock(\App\Services\MembershipCheckoutGateway::class);
    $gateway->shouldReceive('subscription')->andReturnUsing(fn()=>$sub);
    $gateway->shouldReceive('retrieve')->andReturnUsing(function()use(&$session){return $session;});
    $gateway->shouldReceive('invoice')->andReturn($invoice);
    app()->instance(\App\Services\MembershipCheckoutGateway::class,$gateway);
    $billing=app(\App\Services\AutomaticMembershipBilling::class);
    $billing->invoice('in_credit');
    expect(ProviderMemberPayment::count())->toBe(0)->and(CreditUse::first()->state)->toBe('reserved');
    $session['status']='complete';
    expect($billing->checkout($contract->fresh(),$session))->toBe('paid');
    expect($billing->invoice('in_credit'))->toBe('paid');
    expect(ProviderMemberPayment::sole()->method)->toBe('account_credit')
        ->and((float)ProviderMemberPayment::sole()->amount)->toBe(100.0)
        ->and(CreditUse::first()->state)->toBe('spent')
        ->and(Payment::where('source_type','membership')->whereNotNull('charge_id')->count())->toBe(0);
    $tender=Payment::findOrFail($contract->fresh()->terms['credit']['payment_id']);
    $service=app(MembershipCreditPayments::class);
    $preview=$service->refundPreview($tender,false);
    $service->refund($tender,$this->owner,$preview['fingerprint'],'customer_requested',false);
    expect((float)ProviderMemberPayment::sole()->reversed_amount)->toBe(100.0);
});

it('reserves credit on a renewal draft only with consent and applies it once',function(){
    $contract=sharedMembershipOrder($this);
    $contract->update(['terms'=>array_merge($contract->terms,['use_credit_for_renewals'=>false])]);
    $order=sharedMembershipOrder($this);
    $order->update(['stripe_invoice_id'=>'in_renew','contract_id'=>$contract->id]);
    $invoice=['id'=>'in_renew','status'=>'draft','customer'=>'cus_credit','billing_reason'=>'subscription_cycle'];
    $service=app(MembershipCreditPayments::class);
    $service->applyToRenewal($contract,$order,$invoice);
    expect(CreditUse::count())->toBe(0);
    $contract->update(['terms'=>array_merge($contract->terms,['use_credit_for_renewals'=>true])]);
    $gateway=Mockery::mock(\App\Services\MembershipCheckoutGateway::class);
    $gateway->shouldReceive('applyInvoiceCredit')->once()->with($invoice,Mockery::on(fn($o)=>MembershipCreditPayments::amount($o)===10000));
    app()->instance(\App\Services\MembershipCheckoutGateway::class,$gateway);
    $service->applyToRenewal($contract,$order,$invoice);
    $service->applyToRenewal($contract,$order->fresh(),$invoice);
    expect(CreditUse::count())->toBe(1)->and(CreditUse::first()->state)->toBe('reserved');
    $service->release($order);
    expect(CreditUse::first()->state)->toBe('returned');
});

it('preserves the source of credit-only event payments under the cancellation policy',function(string $scenario){
    $game=\App\Models\HostedGame::create(['host_customer_id'=>$this->owner->uuid,'host_name'=>$this->owner->name,'title'=>'Credit event',
        'game_date'=>now()->addWeek()->toDateString(),'start_time'=>'18:00:00','end_time'=>'19:00:00','max_players'=>4,'price_per_person'=>100,
        'currency'=>'AUD','payment_model_version'=>2,'payment_mode'=>'full_online','published_at'=>now(),
        'payment_policy'=>\App\Support\EventPaymentPolicy::quote('full_online',100,'AUD')]);
    $quote=app(CustomerCreditQuote::class)->create($this->buyer,'AUD',10000);
    $service=app(\App\Services\EventJoinPaymentService::class);
    $response=$service->join($this->buyer,$game,['non_refundable_accepted'=>true,'credit_quote_id'=>$quote['id']]);
    $request=$game->joinRequests()->sole();
    expect($request->status)->toBe('accepted')->and($request->payment_status)->toBe('paid')
        ->and($request->payment->method)->toBe('account_credit')->and($request->payment->charge_id)->toBeNull();
    $hostCredit=Credit::where('user_id',$this->owner->id)->sole();
    $report=app(\App\Services\CustomerCreditPoolReport::class);
    $pool=$report->show(['movement'=>'host'],$this->owner);
    expect($pool['pool']['protected_minor'])->toBe(9000)->and($pool['activity_difference_minor'])->toBe(0)
        ->and($pool['difference_minor'])->toBe(0)->and($pool['entries']->total())->toBeGreaterThan(0);
    expect($hostCredit->native_amount_minor)->toBe(9000)->and($hostCredit->amount_minor)->toBe(9000)
        ->and(app(CustomerBookingCredit::class)->statement($this->owner)['balances'][0]['pending_minor'])->toBe(9000);
    expect(fn()=>$service->cancelRequest($this->owner,$request))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class, 'Contact this player');
    expect($request->fresh()->status)->toBe('accepted')->and($hostCredit->fresh()->revoked_at)->toBeNull();
    $returned=$scenario!=='late';
    if ($scenario==='whole event') {
        $game->update(['status'=>'cancelled']);
        $service->cancelEvent($game);
        $service->cancelEvent($game);
    } else {
        if (!$returned) $this->travelTo($service->creditDeadline($game)->addSecond());
        $service->cancelRequest($this->buyer,$request);
        $service->cancelRequest($this->buyer,$request->fresh());
        $this->travelBack();
    }
    expect(Credit::where('user_id',$this->buyer->id)->sole()->id)->toBe($this->credit->id);
    $after=$report->show([], $this->owner);
    expect($after['activity_difference_minor'])->toBe(0)->and($after['difference_minor'])->toBe(0)
        ->and($after['activity_minor'])->toBe($returned?10000:0);
    expect($hostCredit->fresh()->revoked_at)->not->toBeNull()
        ->and(CreditUse::first()->state)->toBe($returned?'returned':'spent')
        ->and(app(CustomerBookingCredit::class)->statement($this->buyer)['balances'][0]['available_minor'])->toBe($returned?10000:0);
    $account=app(BookbollTreasury::class)->account('recorded');
    expect((int)$account->entries()->whereIn('type',['event_credit_income','event_credit_return','event_credit_forfeited'])->sum('amount_minor'))->toBe($returned?0:10000);
})->with(['early','late','whole event']);

it('settles only the card remainder of a split event payment or releases credit on expiry',function(bool $paid){
    $this->credit->update(['amount_minor'=>4000,'native_amount_minor'=>4000]);
    $game=\App\Models\HostedGame::create(['host_customer_id'=>$this->owner->uuid,'host_name'=>$this->owner->name,'title'=>'Split credit event',
        'game_date'=>now()->addWeek()->toDateString(),'start_time'=>'18:00:00','end_time'=>'19:00:00','max_players'=>4,'price_per_person'=>100,
        'currency'=>'AUD','payment_model_version'=>2,'payment_mode'=>'full_online','published_at'=>now(),
        'payment_policy'=>\App\Support\EventPaymentPolicy::quote('full_online',100,'AUD')]);
    $service=new class extends \App\Services\EventJoinPaymentService {
        public $session;
        protected function startCheckout(User $user,\App\Models\HostedGame $game,\App\Models\GameJoinRequest $request,Payment $payment): \Stripe\Checkout\Session {
            $amount=\App\Support\Money::toMinor($payment->amount,$payment->currency);
            $this->session=\Stripe\Checkout\Session::constructFrom(['id'=>'cs_split','url'=>'https://checkout.stripe.com/split',
                'payment_status'=>'paid','amount_total'=>$amount,'currency'=>'aud','metadata'=>['source'=>'event_join','hosted_game_uuid'=>$game->uuid,
                    'event_join_request_id'=>(string)$request->id,'event_payment_id'=>(string)$payment->id,'user_id'=>(string)$user->id]]);
            \App\Models\StripeSession::create(['session_id'=>'cs_split','source'=>'event_join','processed'=>false,'booking_ids'=>[],
                'settlement'=>['source'=>'event_join','payment_id'=>$payment->id,'event_join_request_id'=>$request->id,'amount_minor'=>$amount,'currency'=>'AUD']]);
            return $this->session;
        }
    };
    $quote=app(CustomerCreditQuote::class)->create($this->buyer,'AUD',10000);
    $service->join($this->buyer,$game,['non_refundable_accepted'=>true,'credit_quote_id'=>$quote['id']]);
    expect($service->session->amount_total)->toBe(6000)->and(CreditUse::sole()->state)->toBe('reserved');
    if($paid){
        $service->settleCheckout($service->session,'ch_split','pi_split');
        $service->settleCheckout($service->session,'ch_split','pi_split');
        expect($game->joinRequests()->sole()->payment_status)->toBe('paid')
            ->and(CreditUse::sole()->state)->toBe('spent')
            ->and((int)Credit::where('user_id',$this->owner->id)->sum('native_amount_minor'))->toBe(9000)
            ->and(Credit::where('user_id',$this->owner->id)->count())->toBe(2);
    } else {
        $service->expireCheckout('cs_split');$service->expireCheckout('cs_split');
        expect(CreditUse::sole()->state)->toBe('returned')
            ->and(app(CustomerBookingCredit::class)->statement($this->buyer)['balances'][0]['available_minor'])->toBe(4000);
    }
})->with([false,true]);

it('keeps a verified card required when Stripe collects no money for the first membership period',function(){
    config(['preview.workspace'=>false,'services.stripe.secret'=>'sk_test_fixture']);
    $this->program->update(['billing_interval'=>'monthly','listing_details'=>['billing_mode'=>'automatic']]);
    $quote=\App\Support\MembershipBillingQuote::for($this->program,null,false);
    $order=sharedMembershipOrder($this);
    $order->update(['interval'=>'monthly','terms'=>array_merge($order->terms,['sale_quote'=>$quote])]);
    $credit=app(CustomerCreditQuote::class)->create($this->buyer,'AUD',10000);
    app(MembershipCreditPayments::class)->reserve($order,$this->buyer,$credit['id']);
    $old=\Stripe\ApiRequestor::httpClient();
    $transport=Mockery::mock(\Stripe\HttpClient\ClientInterface::class);
    $transport->shouldReceive('request')->twice()->andReturnUsing(function($method,$url,$headers,$params){
        if(str_ends_with($url,'/v1/coupons')) {
            expect($params['amount_off'])->toBe(10000)->and($params['duration'])->toBe('once');
            return [json_encode(['object'=>'coupon','id'=>'coupon_credit']),200,[]];
        }
        expect($url)->toEndWith('/v1/checkout/sessions')->and($params['mode'])->toBe('subscription')
            ->and($params['payment_method_collection'])->toBe('always')->and($params['payment_method_types'])->toBe(['card'])
            ->and($params['line_items'][0]['price_data']['unit_amount'])->toBe(10000)
            ->and($params['discounts'][0]['coupon'])->toBe('coupon_credit');
        return [json_encode(['object'=>'checkout.session','id'=>'cs_zero','url'=>'https://checkout.stripe.com/zero']),200,[]];
    });
    \Stripe\ApiRequestor::setHttpClient($transport);
    try { expect((new \App\Services\MembershipCheckoutGateway)->create($order)['id'])->toBe('cs_zero'); }
    finally { \Stripe\ApiRequestor::setHttpClient($old); }
});

it('lets the matching customer pay combined staff membership periods with credit after closing the old card checkout',function(){
    $member=\App\Models\ProviderMember::create(['program_id'=>$this->program->id,'name'=>$this->buyer->name,'email'=>$this->buyer->email,
        'created_by'=>$this->owner->id,'starts_on'=>today(),'agreed_fee'=>50,'currency'=>'AUD','billing_interval'=>'monthly','status'=>'active']);
    $allocations=[];
    foreach([0,1] as $month){
        $start=today()->startOfMonth()->addMonths($month);
        $charge=$member->charges()->create(['period_start'=>$start->toDateString(),'period_end'=>$start->copy()->endOfMonth()->toDateString(),
            'due_on'=>$start->toDateString(),'amount'=>50,'currency'=>'AUD']);
        $allocations[]=['charge_id'=>$charge->id,'amount_minor'=>5000,'period_start'=>$charge->period_start,'period_end'=>$charge->period_end];
    }
    $order=sharedMembershipOrder($this,true);
    $order->update(['customer_id'=>null,'member_id'=>$member->id,'charge_id'=>$allocations[0]['charge_id'],'session_id'=>'cs_old',
        'actor_id'=>$this->owner->id,'terms'=>array_merge($order->terms,['allocations'=>$allocations,'period_ids'=>array_column($allocations,'charge_id')])]);
    $open=['id'=>'cs_old','status'=>'open','payment_status'=>'unpaid','metadata'=>['reference'=>$order->reference,'source'=>'member_dues']];
    $expired=array_merge($open,['status'=>'expired']);
    $gateway=Mockery::mock(\App\Services\MembershipCheckoutGateway::class);
    $gateway->shouldReceive('retrieve')->times(3)->andReturn($open,$open,$expired);
    $gateway->shouldReceive('expire')->once()->with('cs_old');
    app()->instance(\App\Services\MembershipCheckoutGateway::class,$gateway);
    $quote=app(CustomerCreditQuote::class)->create($this->buyer,'AUD',10000);
    $this->actingAs($this->buyer)->postJson('/api/membership-payment/'.$order->reference.'/checkout',['credit_quote_id'=>$quote['id']])
        ->assertOk()->assertJsonPath('data.status','paid');
    expect($order->fresh()->customer_id)->toBe($this->buyer->id)
        ->and(ProviderMemberPayment::count())->toBe(2)->and((float)ProviderMemberPayment::sum('amount'))->toBe(100.0)
        ->and((int)ProviderMemberPayment::sum('platform_fee_minor'))->toBe(0);
    $this->postJson('/api/membership-payment/'.$order->reference.'/checkout',['credit_quote_id'=>$quote['id']])->assertStatus(409);
    expect(ProviderMemberPayment::count())->toBe(2);
    // Stripe delivers expiry asynchronously, after the replacement credit has settled.
    app(\App\Services\StripeService::class)->handleWebhookEvent(\Stripe\Event::constructFrom([
        'id'=>'evt_retired','type'=>'checkout.session.expired','data'=>['object'=>array_merge($expired,['url'=>null])],
    ]));
    expect($order->fresh()->status)->toBe('paid')->and($order->fresh()->session_id)->toBeNull()
        ->and(CreditUse::where('state','spent')->count())->toBe(1);
});

it('ignores expired session evidence fetched before a card to credit switch',function(){
    $order=sharedMembershipOrder($this,true);
    $order->update(['session_id'=>'cs_old']);
    $gateway=Mockery::mock(\App\Services\MembershipCheckoutGateway::class);
    $gateway->shouldReceive('retrieve')->once()->andReturnUsing(function()use($order){
        MembershipCollection::whereKey($order->id)->update(['session_id'=>null]);
        return ['id'=>'cs_old','status'=>'expired','payment_status'=>'unpaid','metadata'=>['source'=>'member_dues','reference'=>$order->reference]];
    });
    app()->instance(\App\Services\MembershipCheckoutGateway::class,$gateway);
    $service=app(MembershipCollections::class);
    expect($service->refresh($order))->toBe('open')->and($order->fresh()->session_id)->toBeNull();
});

it('holds renewal credit while an invoice remains payable and releases it only on void or consumes it on payment',function(bool $paid){
    $this->program->update(['billing_interval'=>'monthly','listing_details'=>['billing_mode'=>'automatic']]);
    $quote=\App\Support\MembershipBillingQuote::for($this->program,null,false);
    $contract=sharedMembershipOrder($this);
    $contract->update(['interval'=>'monthly','stripe_subscription_id'=>'sub_renew','terms'=>array_merge($contract->terms,['sale_quote'=>$quote,'use_credit_for_renewals'=>true])]);
    $sub=['id'=>'sub_renew','customer'=>'cus_renew','status'=>'active','default_payment_method'=>'pm_saved','start_date'=>now()->timestamp,
        'current_period_end'=>now()->addMonth()->timestamp,'latest_invoice'=>'in_renew','cancel_at'=>null,
        'metadata'=>['source'=>'member_subscription','reference'=>$contract->reference,'terms_fingerprint'=>$quote['fingerprint']],
        'items'=>['data'=>[['price'=>['currency'=>'aud','unit_amount'=>10000]]]]];
    $invoice=['id'=>'in_renew','subscription'=>'sub_renew','customer'=>'cus_renew','currency'=>'aud','status'=>'draft','amount_due'=>10000,'amount_paid'=>0,
        'billing_reason'=>'subscription_cycle','lines'=>['data'=>[['type'=>'subscription','period'=>['start'=>now()->timestamp,'end'=>now()->addMonth()->timestamp]]]]];
    $gateway=Mockery::mock(\App\Services\MembershipCheckoutGateway::class);
    $gateway->shouldReceive('subscription')->andReturn($sub);
    $gateway->shouldReceive('invoice')->andReturnUsing(function()use(&$invoice){return $invoice;});
    $gateway->shouldReceive('applyInvoiceCredit')->once()->andReturnUsing(function()use(&$invoice){$invoice['amount_due']=0;});
    app()->instance(\App\Services\MembershipCheckoutGateway::class,$gateway);
    $billing=app(\App\Services\AutomaticMembershipBilling::class);
    expect($billing->invoice('in_renew'))->toBe('draft');
    expect(CreditUse::sole()->state)->toBe('reserved');
    $invoice['status']='open';
    $billing->invoice('in_renew');
    expect(CreditUse::sole()->state)->toBe('reserved');
    if(!$paid){
        $invoice['status']='uncollectible';$billing->invoice('in_renew');
        expect(CreditUse::sole()->state)->toBe('reserved');
    }
    $invoice['status']=$paid?'paid':'void';
    $billing->invoice('in_renew');$billing->invoice('in_renew');
    expect(CreditUse::sole()->state)->toBe($paid?'spent':'returned')
        ->and(ProviderMemberPayment::count())->toBe($paid?1:0)
        ->and(app(CustomerBookingCredit::class)->statement($this->buyer)['balances'][0]['available_minor'])->toBe($paid?0:10000);
})->with([false,true]);
