<?php

use App\Models\{Booking, Business, BusinessWallet, Listing, Payment, PaymentRefund, User, Venue};
use App\Services\{BusinessWalletLedger, StripeProcessingFees, StripeWalletAvailability, StripeWalletGateway};
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['business_wallet.enabled'=>true, 'business_wallet.settlement_currency'=>true,
        'preview.enabled'=>false, 'preview.workspace'=>false, 'business_wallet.stripe_payout_timezone'=>'UTC']);
    Role::findOrCreate('provider_admin','web');
    $this->owner=User::factory()->create(['status'=>'active']); $this->owner->assignRole('provider_admin');
    $this->business=Business::create(['name'=>'Stripe wallet QA','username'=>'stripe-wallet-'.uniqid(),'owner_id'=>$this->owner->id,'status'=>'active']);
    $this->venue=Venue::forceCreate(['name'=>'Wallet QA venue','status'=>'active','business_id'=>$this->business->id,
        'owner_user_id'=>$this->owner->id,'operator_type'=>'provider','currency_override'=>'QAR','timezone_override'=>'Asia/Qatar']);
    $this->listing=Listing::create(['name'=>'Wallet QA listing','venue_id'=>$this->venue->id,'status'=>'active','base_price'=>100,'capacity'=>10,'slot_duration'=>60,'payment_options'=>[]]);
    $this->gateway=Mockery::mock(StripeWalletGateway::class);
    app()->instance(StripeWalletGateway::class,$this->gateway);
    $this->availability=app(StripeWalletAvailability::class);
    $this->ledger=app(BusinessWalletLedger::class);
    $this->travelTo(CarbonImmutable::parse('2026-12-01 09:00:00','UTC'));
});
function swReceipt($t, string $status='pending', string $available='2026-12-02 00:00:00'): array
{
    $b=Booking::create(['user_id'=>$t->owner->id,'venue_id'=>$t->venue->id,'listing_id'=>$t->listing->id,'date'=>'2026-12-10',
        'start_time'=>'17:00','end_time'=>'18:00','subtotal'=>100,'total_price'=>100,'currency'=>'QAR','status'=>'pending',
        'origin'=>'bookboll_web','commission_channel'=>'marketplace','commission_effective_pct'=>10,'commission_fee_minor'=>1000,
        'commission_currency'=>'QAR','payment_method'=>'online_payment']);
    $p=Payment::create(['booking_id'=>$b->id,'user_id'=>$b->user_id,'amount'=>100,'currency'=>'QAR','type'=>'full','method'=>'online',
        'status'=>'paid','paid_at'=>now(),'date'=>now(),'charge_id'=>'ch_wallet_'.$b->id,'payment_id'=>'QA-'.$b->id]);
    $charge=['id'=>$p->charge_id,'currency'=>'qar','amount'=>10000,'paid'=>true,'captured'=>true,'livemode'=>false,
        'balance_transaction'=>['id'=>'txn_wallet_'.$p->id,'source'=>$p->charge_id,'status'=>$status,
            'available_on'=>strtotime($available.' UTC'),'currency'=>'aud','amount'=>4125,'fee'=>257,'net'=>3868,
            'exchange_rate'=>0.4125,'fee_details'=>[]]];
    app(StripeProcessingFees::class)->record($charge);
    return [$b,$p,$charge,BusinessWallet::firstOrFail()];
}
function swPayout(array $charge, string $status='paid', string $id='po_wallet_test'): array
{
    return ['id'=>$id,'automatic'=>true,'type'=>'bank_account','currency'=>'aud','status'=>$status,
        'reconciliation_status'=>'completed','created'=>strtotime('2026-12-02 03:00:00 UTC'),
        'arrival_date'=>strtotime('2026-12-04 00:00:00 UTC'),'livemode'=>false,'amount'=>999999999];
}
function swRecordPayout($t,array $charge,string $status='paid',string $id='po_wallet_test'): array
{
    $payout=swPayout($charge,$status,$id);
    $t->gateway->shouldReceive('transactions')->with($id)->andReturn([$charge['balance_transaction']]);
    $t->availability->recordPayout($payout);
    return $payout;
}

it('never clears a pending receipt merely because Wednesday or fourteen days passed',function () {
    [,,$charge,$w]=swReceipt($this);
    $this->travelTo(CarbonImmutable::parse('2027-01-01 12:00:00','UTC'));
    $balances=$this->ledger->balances($w);
    expect($balances['balance_minor'])->toBe(3455)->and($balances['under_process_minor'])->toBe(3455)
        ->and($balances['month_end_minor'])->toBe(0)->and($balances['available_minor'])->toBe(0);
    $w->update(['bank_details'=>['country'=>'AU','account'=>'123456','holder'=>'QA'],'auto_payout'=>true]);
    expect($this->ledger->requestMonthEnd($w))->toBeNull();
});

it('requires actual automatic payout membership even when Stripe funds are available',function () {
    [,$p,$charge,$w]=swReceipt($this,'available');
    $this->travelTo(CarbonImmutable::parse('2026-12-05 12:00:00','UTC'));
    $manual=swPayout($charge); $manual['automatic']=false;
    $this->availability->recordPayout($manual);
    expect($this->ledger->balances($w)['available_minor'])->toBe(0)
        ->and($this->availability->paymentStates([$p->id])[$p->id]['status'])->toBe('Awaiting Wednesday payout')
        ->and(DB::table('stripe_wallet_payouts')->count())->toBe(0);
});

it('credits only Bookboll-calculated provider share after a matched successful payout, idempotently',function () {
    [,$p,$charge,$w]=swReceipt($this,'available');
    $this->travelTo(CarbonImmutable::parse('2026-12-05 12:00:00','UTC'));
    $before=$w->entries()->get()->toArray();
    $payout=swRecordPayout($this,$charge);
    $this->availability->recordPayout($payout);
    $balances=$this->ledger->balances($w);
    expect($balances['available_minor'])->toBe(3455)->and($balances['month_end_minor'])->toBe(3455)
        ->and($balances['under_process_minor'])->toBe(0)->and($w->entries()->get()->toArray())->toBe($before);
    $this->actingAs($this->owner)->getJson('/api/admin/business-wallets/'.$w->id.'/entries?statement=1')
        ->assertOk()->assertJsonPath('data.entries.data.0.statement_status','Cleared for payout')
        ->assertJsonPath('data.entries.data.0.amount_minor',3455);
});

it('keeps in-transit funds under process until Stripe reports success',function () {
    [,$p,$charge,$w]=swReceipt($this,'available');
    $this->travelTo(CarbonImmutable::parse('2026-12-02 12:00:00','UTC'));
    $po=swRecordPayout($this,$charge,'in_transit');
    expect($this->ledger->balances($w)['month_end_minor'])->toBe(0)
        ->and($this->ledger->balances($w)['stripe_transfer_minor'])->toBe(3455);
    $this->travelTo(CarbonImmutable::parse('2026-12-04 12:00:00','UTC'));
    $po['status']='paid';$this->availability->recordPayout($po);
    expect($this->ledger->balances($w)['month_end_minor'])->toBe(3455)
        ->and($this->ledger->balances($w,CarbonImmutable::parse('2026-12-03 23:59:59','UTC'))['available_minor'])->toBe(0);
});

it('removes a failed payout from eligibility and accepts its later replacement once',function () {
    [,$p,$charge,$w]=swReceipt($this,'available');
    $this->travelTo(CarbonImmutable::parse('2026-12-05 12:00:00','UTC'));
    $po=swRecordPayout($this,$charge);
    $po['status']='failed';$this->availability->recordPayout($po);
    expect($this->ledger->balances($w)['month_end_minor'])->toBe(0)
        ->and($this->availability->paymentStates([$p->id])[$p->id]['status'])->toBe('Transfer delayed');
    swRecordPayout($this,$charge,'paid','po_replacement');
    expect($this->ledger->balances($w)['month_end_minor'])->toBe(3455);
});

it('does not release a different balance transaction or a different currency',function () {
    [,$p,$charge,$w]=swReceipt($this,'available');
    $this->travelTo(CarbonImmutable::parse('2026-12-05 12:00:00','UTC'));
    $other=$charge;$other['balance_transaction']['id']='txn_unrelated';
    swRecordPayout($this,$other);
    expect($this->ledger->balances($w)['available_minor'])->toBe(0);
    $bad=swPayout($charge,'paid','po_bad_currency');
    $this->gateway->shouldReceive('transactions')->with('po_bad_currency')->andReturn([array_replace($charge['balance_transaction'],['currency'=>'usd'])]);
    expect(fn ()=>$this->availability->recordPayout($bad))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
    expect($this->ledger->balances($w)['available_minor'])->toBe(0);
});

it('keeps all funds blocked when transaction pagination fails partway through',function () {
    [,$p,$charge,$w]=swReceipt($this,'available');
    $this->travelTo(CarbonImmutable::parse('2026-12-05 12:00:00','UTC'));
    $this->gateway->shouldReceive('transactions')->andReturnUsing(function () use ($charge) {
        yield $charge['balance_transaction']; throw new RuntimeException('Page two unavailable');
    });
    expect(fn ()=>$this->availability->recordPayout(swPayout($charge)))->toThrow(RuntimeException::class);
    expect(DB::table('stripe_wallet_payout_items')->count())->toBe(0)
        ->and($this->ledger->balances($w)['available_minor'])->toBe(0);
});

it('forecasts only own net shares expected by the next Wednesday',function () {
    [,,,$w]=swReceipt($this,'pending','2026-12-02 00:00:00');
    swReceipt($this,'pending','2026-12-03 00:00:00');
    $balance=$this->ledger->balances($w);
    expect($balance['under_process_minor'])->toBe(6910)->and($balance['next_wednesday'])->toBe('2026-12-02')
        ->and($balance['next_wednesday_minor'])->toBe(3455)->and($balance['month_end_minor'])->toBe(0);
});

it('uses the next Wednesday across year boundaries without moving money on that date',function () {
    [,,,$w]=swReceipt($this,'pending','2027-01-02 00:00:00');
    $this->travelTo(CarbonImmutable::parse('2026-12-31 23:59:59','UTC'));
    expect($this->ledger->balances($w)['next_wednesday'])->toBe('2027-01-06')
        ->and($this->ledger->balances($w)['month_end_minor'])->toBe(0);
});

it('preserves refunds and non-returned processing fees without releasing refunded gross',function () {
    [$b,$p,$charge,$w]=swReceipt($this);
    $r=PaymentRefund::create(['source_payment_id'=>$p->id,'requested_by'=>$b->user_id,'charge_id'=>$p->charge_id,
        'idempotency_key'=>uniqid(),'amount_minor'=>10000,'currency'=>'QAR','status'=>'succeeded','requested_for'=>'bookboll',
        'reason'=>'requested_by_customer','payment_ids'=>[$p->id],'before'=>[],'policy_version'=>2]);
    $p->forceFill(['payment_refund_id'=>$r->id])->saveQuietly();
    $this->ledger->refund($r,'succeeded');
    $balance=$this->ledger->balances($w);
    expect($balance['balance_minor'])->toBe(-257)->and($balance['available_minor'])->toBe(-257)
        ->and($balance['under_process_minor'])->toBe(0)->and($balance['next_wednesday_minor'])->toBe(0);
});

it('does not backdate late successful transfers into an earlier monthly request',function () {
    [,$p,$charge,$w]=swReceipt($this,'available');
    $this->travelTo(CarbonImmutable::parse('2026-12-30 12:00:00','UTC'));
    $po=swRecordPayout($this,$charge,'in_transit');
    $w->update(['bank_details'=>['country'=>'AU','account'=>'123456','holder'=>'QA'],'auto_payout'=>true]);
    $this->travelTo(CarbonImmutable::parse('2027-01-02 12:00:00','UTC'));
    $po['status']='paid';$this->availability->recordPayout($po);
    expect($this->ledger->balances($w)['available_minor'])->toBe(3455)->and($this->ledger->requestMonthEnd($w))->toBeNull();
    $this->travelTo(CarbonImmutable::parse('2027-02-01 12:00:00','UTC'));
    $request=$this->ledger->requestMonthEnd($w);
    expect($request->amount_minor)->toBe(3455)->and($request->cycle)->toBe('2027-01')
        ->and($this->ledger->requestMonthEnd($w))->toBeNull();
});

it('uses current Stripe state instead of stale webhook status',function () {
    [,$p,$charge,$w]=swReceipt($this,'available');
    $this->travelTo(CarbonImmutable::parse('2026-12-05 12:00:00','UTC'));
    swRecordPayout($this,$charge);
    $this->gateway->shouldReceive('payout')->with('po_wallet_test')->andReturn(swPayout($charge,'failed'));
    $event=\Stripe\Event::constructFrom(['type'=>'payout.paid','data'=>['object'=>swPayout($charge)]]);
    app(\App\Services\StripeService::class)->handleWebhookEvent($event);
    expect($this->ledger->balances($w)['available_minor'])->toBe(0);
});

it('ignores connected-account payout events',function () {
    [,,$charge,$w]=swReceipt($this,'available');
    $event=\Stripe\Event::constructFrom(['account'=>'acct_some_provider','type'=>'payout.paid','data'=>['object'=>swPayout($charge)]]);
    app(\App\Services\StripeService::class)->handleWebhookEvent($event);
    expect(DB::table('stripe_wallet_payouts')->count())->toBe(0);
});

it('backfills existing held credits and reversals without changing financial entries', function () {
    [, $p, , $w]=swReceipt($this);
    $at=now()->addDays(14);
    $w->entries()->update(['available_at'=>$at,'stripe_settlement_required'=>false]);
    $credit=$w->entries()->where('type','online_payment')->firstOrFail();
    $original=[
        'wallet_id'=>$w->id,'payment_id'=>$p->id,'available_at'=>$at,'created_at'=>now(),'updated_at'=>now(),
        'description'=>'Migration QA','stripe_settlement_required'=>false,
    ];
    DB::table('business_wallet_entries')->insert([
        $original+['event_key'=>'settlement-refund:1:'.$p->id.':gross:1','type'=>'refund','amount_minor'=>-4125],
        array_replace($original,['event_key'=>'settlement-cost:'.$p->id.':immediate:1','type'=>'processing_fee','amount_minor'=>-257]),
        $original+['event_key'=>'refund:1:'.$p->id.':retained:release','type'=>'refund_failed','amount_minor'=>413],
        $original+['event_key'=>'payout:qa','type'=>'payout','amount_minor'=>-100],
    ]);
    $fields=['id','event_key','type','amount_minor','available_at','created_at','updated_at'];
    $before=DB::table('business_wallet_entries')->orderBy('id')->get($fields)->toJson();
    $migration=require database_path('migrations/2026_12_05_150000_add_stripe_wallet_availability.php');
    $migration->backfill();$migration->backfill();
    expect(DB::table('business_wallet_entries')->orderBy('id')->get($fields)->toJson())->toBe($before)
        ->and((bool)$credit->fresh()->stripe_settlement_required)->toBeTrue()
        ->and((bool)$w->entries()->where('type','refund')->value('stripe_settlement_required'))->toBeTrue()
        ->and((bool)$w->entries()->where('event_key','settlement-cost:'.$p->id.':immediate:1')->value('stripe_settlement_required'))->toBeFalse()
        ->and((bool)$w->entries()->where('type','refund_failed')->value('stripe_settlement_required'))->toBeFalse()
        ->and((bool)$w->entries()->where('type','payout')->value('stripe_settlement_required'))->toBeFalse();
});

it('keeps last verified status on API failure and excludes unknown dates from Wednesday forecasts',function () {
    [, $p, $charge, $w]=swReceipt($this);
    // Use a real-shaped id for the gateway retry path.
    $p->forceFill(['charge_id'=>'ch_QAAvailabilityRetry123'])->saveQuietly();
    DB::table('stripe_wallet_charges')->where('charge_id',$charge['id'])->update(['charge_id'=>$p->charge_id]);
    $this->gateway->shouldReceive('charge')->with($p->charge_id)->andThrow(new RuntimeException('Temporary outage'));
    expect(fn ()=>$this->availability->syncCharge($p->charge_id))->toThrow(RuntimeException::class);
    $balance=$this->ledger->balances($w);
    expect($balance['month_end_minor'])->toBe(0)->and($balance['availability_unconfirmed_minor'])->toBe(3455)
        ->and($balance['next_wednesday_minor'])->toBe(0);
    $state=$this->availability->paymentStates([$p->id])[$p->id];
    expect($state['balance_status'])->toBe('pending')->and($state['sync_delayed'])->toBeTrue();
});

it('polls current payout state instead of replaying a stale list snapshot',function () {
    [, $p, $charge, $w]=swReceipt($this,'available');
    DB::table('stripe_wallet_charges')->where('charge_id',$p->charge_id)->delete();
    $p->forceFill(['charge_id'=>'ch_QAWorker123'])->saveQuietly();
    $charge['id']=$p->charge_id;$charge['balance_transaction']['source']=$p->charge_id;
    $this->travelTo(CarbonImmutable::parse('2026-12-05 12:00:00','UTC'));
    $listed=swPayout($charge,'paid');
    $this->gateway->shouldReceive('charge')->once()->with($p->charge_id)->andReturn($charge);
    $this->gateway->shouldReceive('payouts')->twice()->andReturn([$listed]);
    $this->gateway->shouldReceive('payout')->with($listed['id'])->twice()->andReturn(swPayout($charge,'failed'),$listed);
    $this->gateway->shouldReceive('transactions')->once()->with($listed['id'])->andReturn([$charge['balance_transaction']]);
    expect($this->availability->reconcile())->toBe(['charges'=>1,'payouts'=>1,'errors'=>0])
        ->and($this->ledger->balances($w)['month_end_minor'])->toBe(0);
    expect($this->availability->reconcile())->toBe(['charges'=>0,'payouts'=>1,'errors'=>0])
        ->and($this->ledger->balances($w)['month_end_minor'])->toBe(3455);
});
