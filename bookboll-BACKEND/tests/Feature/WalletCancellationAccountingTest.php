<?php

use App\Models\{Booking,Business,BusinessWallet,BusinessWalletDebt,ClassProgram,Listing,MembershipCollection,Payment,ProviderMember,User,Venue};
use App\Services\{BookbollEarnings,BookbollTreasury,BusinessWalletLedger,MembershipCollections,PaymentRefundService,ProviderMemberLedger,SettlementWalletLedger,StripeProcessingFees,StripeRefundGateway,StripeService,WiseDepositReconciliation};
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Http,DB};
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);
beforeEach(function () {
    config(['business_wallet.enabled'=>true,'business_wallet.settlement_currency'=>true,'business_wallet.processing_fees'=>true,
        'preview.enabled'=>false,'preview.workspace'=>false]);
    Http::preventStrayRequests();
    foreach (['super_admin','provider_admin'] as $role) Role::findOrCreate($role,'web');
    $this->owner=User::factory()->create(['status'=>'active']); $this->owner->assignRole('provider_admin');
    $this->admin=User::factory()->create(['status'=>'active']); $this->admin->assignRole('super_admin');
    $this->business=Business::create(['name'=>'Audit business','username'=>'audit-'.uniqid(),'owner_id'=>$this->owner->id,'status'=>'active']);
    $this->venue=Venue::forceCreate(['name'=>'Audit venue','business_id'=>$this->business->id,'owner_user_id'=>$this->owner->id,
        'operator_type'=>'provider','status'=>'active','currency_override'=>'QAR','timezone_override'=>'Asia/Qatar']);
    $this->listing=Listing::create(['name'=>'Audit listing','venue_id'=>$this->venue->id,'status'=>'active','base_price'=>100,
        'capacity'=>10,'slot_duration'=>60,'payment_options'=>[]]);
    $this->ledger=app(BusinessWalletLedger::class);
    $this->travelTo(CarbonImmutable::parse('2026-12-05 10:00:00','UTC'));
});
function auditBooking($t, string $currency='QAR'): Booking {
    return Booking::create(['user_id'=>$t->owner->id,'venue_id'=>$t->venue->id,'listing_id'=>$t->listing->id,'date'=>'2026-12-20',
        'start_time'=>'17:00','end_time'=>'18:00','subtotal'=>100,'total_price'=>100,'currency'=>$currency,'status'=>'pending',
        'origin'=>'bookboll_web','commission_channel'=>'marketplace','commission_effective_pct'=>10,'commission_fee_minor'=>1000,
        'commission_currency'=>$currency,'payment_method'=>'online_payment']);
}
function auditReceipt($t, string $currency='QAR'): array {
    $b=auditBooking($t,$currency);
    $p=Payment::create(['booking_id'=>$b->id,'user_id'=>$b->user_id,'amount'=>100,'currency'=>$currency,'type'=>'full','method'=>'online',
        'status'=>'paid','paid_at'=>now(),'date'=>now(),'charge_id'=>'ch_audit'.$b->id,'payment_id'=>'AUDIT-'.$b->id]);
    $gross=$currency==='AUD'?10000:4200; $fee=$currency==='AUD'?300:213;
    $charge=['id'=>$p->charge_id,'currency'=>strtolower($currency),'amount'=>10000,'amount_captured'=>10000,'created'=>now()->timestamp,
        'paid'=>true,'captured'=>true,'amount_refunded'=>0,'refunds'=>['data'=>[]],'balance_transaction'=>[
        'id'=>'txn_audit'.$p->id,'source'=>$p->charge_id,'currency'=>'aud','amount'=>$gross,'fee'=>$fee,'net'=>$gross-$fee,
        'status'=>'available','available_on'=>now()->timestamp,'exchange_rate'=>$currency==='AUD'?null:0.42,'fee_details'=>[]]];
    app(StripeProcessingFees::class)->record($charge);
    return [$p,$charge,BusinessWallet::sole()];
}
function auditMember($t, bool $disputed = false): array {
    $program=ClassProgram::create(['name'=>'Audit class','venue_id'=>$t->venue->id,'owner_user_id'=>(string)$t->owner->id,
        'mapped_owner_user_id'=>$t->owner->id,'status'=>'active','currency'=>'QAR','monthly_price'=>100,'billing_interval'=>'monthly']);
    $member=ProviderMember::create(['program_id'=>$program->id,'name'=>'Audit member','currency'=>'QAR','starts_on'=>now()->toDateString(),
        'agreed_fee'=>100,'billing_interval'=>'monthly','status'=>'active','created_by'=>$t->owner->id]);
    $member=app(ProviderMemberLedger::class)->sync($member);
    $order=MembershipCollection::create(['reference'=>(string)Str::uuid(),'program_id'=>$program->id,'business_id'=>$t->business->id,
        'customer_id'=>$t->owner->id,'actor_id'=>$t->owner->id,'member_id'=>$member->id,'charge_id'=>$member->charges()->firstOrFail()->id,
        'channel'=>'marketplace','title'=>'Audit membership','interval'=>'monthly','currency'=>'QAR','amount_minor'=>10000,'status'=>'open']);
    $charge=['id'=>'ch_auditmember','currency'=>'qar','amount'=>10000,'amount_captured'=>10000,'created'=>now()->timestamp,
        'paid'=>true,'captured'=>true,'disputed'=>false,'amount_refunded'=>0,'refunds'=>['data'=>[]],'balance_transaction'=>[
        'id'=>'txn_auditmember','source'=>'ch_auditmember','currency'=>'aud','amount'=>4200,'fee'=>213,'net'=>3987,
        'status'=>'available','available_on'=>now()->timestamp,'exchange_rate'=>0.42]];
    if ($disputed) $charge['disputed'] = true;
    app(MembershipCollections::class)->settle($order,['id'=>'pi_auditmember','status'=>'succeeded','latest_charge'=>$charge]);
    return [Payment::findOrFail($order->fresh()->payment_id),$charge,BusinessWallet::sole()];
}

it('reserves membership funds as soon as an admin refund is submitted',function (string $status) {
    [$payment,$charge,$wallet]=auditMember($this);
    walletStripePayoutEvidence($wallet);
    expect($this->ledger->balances($wallet)['available_minor'])->toBe(3567);
    $gateway=Mockery::mock(StripeRefundGateway::class);
    $gateway->shouldReceive('charge')->andReturn($charge);
    $gateway->shouldReceive('create')->once()->andReturn(['id'=>'re_audit','charge'=>$payment->charge_id,'amount'=>10000,
        'currency'=>'qar','status'=>$status]);
    app()->instance(StripeRefundGateway::class,$gateway);
    $service=app(PaymentRefundService::class);
    $preview=$service->preview($this->admin,$payment->id);
    $result=$service->refund($this->admin,$payment->id,$preview['fingerprint'],'requested_by_customer','provider');
    expect($result['status'])->toBe($status);
    expect($this->ledger->balances($wallet)['available_minor'])->toBe(-213);
})->with(['pending','succeeded']);

it('holds membership funds on a Stripe chargeback',function () {
    [$payment,$charge,$wallet]=auditMember($this);
    walletStripePayoutEvidence($wallet);
    $gateway=Mockery::mock(StripeRefundGateway::class);
    $gateway->shouldReceive('charge')->andReturn($charge);
    $gateway->shouldReceive('dispute')->andReturn(['id'=>'dp_audit','amount'=>10000,'currency'=>'qar','status'=>'needs_response']);
    app()->instance(StripeRefundGateway::class,$gateway);
    app(StripeService::class)->handleWebhookEvent(\Stripe\Event::constructFrom(['id'=>'evt_audit','type'=>'charge.dispute.created',
        'data'=>['object'=>['id'=>'dp_audit','charge'=>$payment->charge_id,'amount'=>10000,'currency'=>'qar','status'=>'needs_response']]]));
    expect($this->ledger->balances($wallet)['available_minor'])->toBe(-213);
});

it('deducts a known same-currency system fee without requiring another sale',function () {
    [$payment,$charge,$wallet]=auditReceipt($this,'AUD');
    walletStripePayoutEvidence($wallet);
    $this->travel(1)->hours();
    $booking=auditBooking($this,'AUD');
    $booking->forceFill(['financial_context'=>array_merge($booking->financial_context,['offline_fee_assessed'=>true,
        'offline_fee_minor'=>400,'offline_fee_rate'=>4])])->saveQuietly();
    $this->ledger->offline($booking);
    $wallet->update(['auto_payout'=>true,'bank_details'=>['holder'=>'Audit','country'=>'AU','account'=>'12345678']]);
    $this->travelTo(CarbonImmutable::parse('2027-01-01 12:00:00','UTC'));
    expect([$this->ledger->balances($wallet)['available_minor'],$this->ledger->pendingProcessingCosts($wallet),
        $this->ledger->requestMonthEnd($wallet)?->amount_minor])->toBe([8300,0,8300]);
});

it('includes collected system fees in the company share of reconciled cash',function () {
    $booking=auditBooking($this);
    $booking->forceFill(['financial_context'=>array_merge($booking->financial_context,['offline_fee_assessed'=>true,
        'offline_fee_minor'=>400,'offline_fee_rate'=>4])])->saveQuietly();
    $this->ledger->offline($booking);
    $this->travel(1)->hours();
    [$payment,$charge,$wallet]=auditReceipt($this);
    expect(BusinessWalletDebt::sole()->wallet_entry_id)->not->toBeNull();
    expect((int)$wallet->entries()->where('type','offline_fee')->sum('amount_minor'))->toBe(-168);
    $statement=['query'=>['currency'=>'AUD','accountId'=>42],'transactions'=>[['referenceNumber'=>'AUDIT-DEPOSIT','type'=>'CREDIT',
        'amount'=>['value'=>39.87,'currency'=>'AUD'],'date'=>now()->toIso8601String(),'details'=>['paymentReference'=>'Stripe po_audit']]]];
    $payout=['id'=>'po_audit','automatic'=>true,'status'=>'paid','reconciliation_status'=>'completed','amount'=>3987,'currency'=>'aud'];
    $item=$charge['balance_transaction']+['type'=>'charge'];
    $company=app(WiseDepositReconciliation::class)->reconcile($statement,'42','AUDIT-DEPOSIT',$payout,[$item]);
    // 420c original commission plus 168c deducted from the provider's allocation.
    expect($company)->toBe(588);
});

it('booking refunds preserve costs and restore failed refunds before and after clearing',function (bool $cleared,string $status) {
    [$payment,$charge,$wallet]=auditReceipt($this);
    if ($cleared) walletStripePayoutEvidence($wallet);
    $r=\App\Models\PaymentRefund::create(['source_payment_id'=>$payment->id,'requested_by'=>$this->admin->id,'charge_id'=>$payment->charge_id,
        'idempotency_key'=>(string)Str::uuid(),'amount_minor'=>10000,'currency'=>'QAR','status'=>'pending','requested_for'=>'provider',
        'reason'=>'requested_by_customer','payment_ids'=>[$payment->id],'before'=>[],'policy_version'=>2]);
    $payment->forceFill(['payment_refund_id'=>$r->id])->saveQuietly();
    $this->ledger->refund($r,'pending');
    $r->update(['status'=>$status]);
    $this->ledger->refund($r,$status);
    $n=$wallet->entries()->count();
    $this->ledger->refund($r,$status);
    $b=$this->ledger->balances($wallet);
    expect($wallet->entries()->count())->toBe($n);
    if ($status==='failed') expect([$b['balance_minor'],$b['available_minor'],$b['under_process_minor']])->toBe([3567,$cleared?3567:0,$cleared?0:3567]);
    else expect([$b['balance_minor'],$b['available_minor'],$b['under_process_minor']])->toBe([-213,-213,0]);
})->with([false,true])->with(['pending','succeeded','failed']);

it('cancelling a staff booking retains its original system fee exactly once',function () {
    $booking=auditBooking($this);
    $booking->forceFill(['financial_context'=>array_merge($booking->financial_context,['offline_fee_assessed'=>true,
        'offline_fee_minor'=>400,'offline_fee_rate'=>4])])->saveQuietly();
    $this->ledger->offline($booking);
    $this->travel(1)->hours();
    [$payment,$charge,$wallet]=auditReceipt($this);
    $booking->update(['status'=>'cancelled','total_price'=>20]);
    $this->ledger->offline($booking->fresh());
    $this->ledger->offline($booking->fresh());
    expect(BusinessWalletDebt::count())->toBe(1);
    expect($wallet->entries()->where('type','offline_fee')->count())->toBe(1)
        ->and((int)$wallet->entries()->where('type','offline_fee')->sum('amount_minor'))->toBe(-168);
});

it('reconciles membership refund states before and after clearing without duplicate deductions',function (bool $cleared,string $status) {
    [$p,$charge,$wallet]=auditMember($this);
    if ($cleared) walletStripePayoutEvidence($wallet);
    $r=\App\Models\PaymentRefund::create(['source_payment_id'=>$p->id,'requested_by'=>$this->admin->id,'charge_id'=>$p->charge_id,
        'idempotency_key'=>(string)Str::uuid(),'amount_minor'=>10000,'currency'=>'QAR','status'=>'pending','requested_for'=>'provider',
        'reason'=>'requested_by_customer','payment_ids'=>[$p->id],'before'=>[],'policy_version'=>2]);
    $p->forceFill(['payment_refund_id'=>$r->id])->saveQuietly();
    $this->ledger->refund($r,'pending');
    expect($this->ledger->balances($wallet)['available_minor'])->toBe(-213);
    $r->update(['status'=>$status]);$this->ledger->refund($r,$status);
    $n=$wallet->entries()->count();$this->ledger->refund($r,$status);
    expect($wallet->entries()->count())->toBe($n);
    $b=$this->ledger->balances($wallet);
    expect([$b['balance_minor'],$b['available_minor'],$b['under_process_minor']])->toBe(
        in_array($status,['failed','canceled']) ? [3567,$cleared?3567:0,$cleared?0:3567] : [-213,-213,0]);
})->with([false,true])->with(['pending','unknown','succeeded','failed','canceled']);

it('holds membership funds before sending Stripe a refund and keeps unknown outcomes reserved', function () {
    [$p,$charge,$wallet]=auditMember($this);walletStripePayoutEvidence($wallet);
    $gateway=Mockery::mock(StripeRefundGateway::class);
    $gateway->shouldReceive('charge')->andReturn($charge);
    $gateway->shouldReceive('create')->once()->andReturnUsing(function () use ($wallet) {
        expect($this->ledger->balances($wallet)['available_minor'])->toBe(-213);
        throw new RuntimeException('Simulated Stripe timeout');
    });
    app()->instance(StripeRefundGateway::class,$gateway);
    $service=app(PaymentRefundService::class);$preview=$service->preview($this->admin,$p->id);
    $result=$service->refund($this->admin,$p->id,$preview['fingerprint'],'requested_by_customer','provider');
    expect($result['status'])->toBe('unknown');
    expect($this->ledger->balances($wallet)['available_minor'])->toBe(-213);
});

it('restores a won membership dispute and keeps a lost dispute deducted',function (bool $cleared,string $status) {
    [$p,$charge,$wallet]=auditMember($this);if ($cleared) walletStripePayoutEvidence($wallet);
    $processor=app(\App\Services\BusinessWalletProcessor::class);
    $dispute=['id'=>'dp_membership','amount'=>2500,'currency'=>'qar','charge'=>$p->charge_id,'status'=>'needs_response'];
    $processor->reconcile($charge,$dispute);
    expect($this->ledger->balances($wallet)['balance_minor'])->toBe(2622);
    $dispute['status']=$status;$processor->reconcile($charge,$dispute);
    $n=$wallet->entries()->count();$processor->reconcile($charge,$dispute);
    expect($wallet->entries()->count())->toBe($n);
    $b=$this->ledger->balances($wallet);
    expect([$b['balance_minor'],$b['available_minor'],$b['under_process_minor']])->toBe(
        $status==='won'?[3567,$cleared?3567:0,$cleared?0:3567]:[2622,$cleared?2622:-213,$cleared?0:2835]);
    if ($status==='won') expect(app(BookbollEarnings::class)->row($p->fresh())['amount_minor'])->toBe(420);
})->with([false,true])->with(['won','lost']);

it('keeps an external pending membership refund held and restores it on failure',function () {
    [$p,$charge,$wallet]=auditMember($this);walletStripePayoutEvidence($wallet);
    $processor=app(\App\Services\BusinessWalletProcessor::class);
    $charge['refunds']['data']=[['id'=>'re_external','status'=>'pending','amount'=>2500]];
    $processor->reconcile($charge);
    expect($this->ledger->balances($wallet)['available_minor'])->toBe(2622);
    $charge['refunds']['data'][0]['status']='failed';$processor->reconcile($charge);
    expect($this->ledger->balances($wallet)['available_minor'])->toBe(3567);
});

it('does not double count a membership refund when settlement refresh follows the webhook', function () {
    [$p,$charge,$wallet]=auditMember($this);walletStripePayoutEvidence($wallet);
    $r=\App\Models\PaymentRefund::create(['source_payment_id'=>$p->id,'requested_by'=>$this->admin->id,'charge_id'=>$p->charge_id,
        'idempotency_key'=>(string)Str::uuid(),'amount_minor'=>10000,'currency'=>'QAR','status'=>'succeeded','stripe_refund_id'=>'re_member',
        'requested_for'=>'provider','reason'=>'requested_by_customer','payment_ids'=>[$p->id],'before'=>[],'policy_version'=>2]);
    $p->forceFill(['payment_refund_id'=>$r->id])->saveQuietly();$this->ledger->refund($r,'succeeded');
    $charge['amount_refunded']=10000;$charge['refunds']['data']=[['id'=>'re_member','status'=>'succeeded','amount'=>10000]];
    $n=$wallet->entries()->count();
    app(MembershipCollections::class)->settle(MembershipCollection::sole(),['id'=>'pi_auditmember','status'=>'succeeded','latest_charge'=>$charge]);
    app(\App\Services\BusinessWalletProcessor::class)->reconcile($charge);
    expect($wallet->entries()->count())->toBe($n);
    expect($this->ledger->balances($wallet)['available_minor'])->toBe(-213);
    expect($p->fresh()->status)->toBe('refunded');
});

it('records the provider debt when a membership is refunded after its earnings were paid out',function () {
    [$p,$charge,$wallet]=auditMember($this);walletStripePayoutEvidence($wallet);
    $this->ledger->entry($wallet,'test-paid','payout',-3567,now());
    $charge['amount_refunded']=10000;
    app(\App\Services\BusinessWalletProcessor::class)->reconcile($charge);
    expect($this->ledger->balances($wallet)['available_minor'])->toBe(-3780);
});

function auditFee($t, int $minor=400, string $currency='AUD'): BusinessWalletDebt {
    $b=auditBooking($t,$currency);
    $b->forceFill(['financial_context'=>array_merge($b->financial_context,['offline_fee_assessed'=>true,
        'offline_fee_minor'=>$minor,'offline_fee_rate'=>4])])->saveQuietly();
    $t->ledger->offline($b);
    return BusinessWalletDebt::where('booking_id',$b->id)->firstOrFail();
}
function auditBankEvidence(Payment $p,array $charge): array {
    $po='po_audit'.$p->id;$ref='AUDIT-BANK-'.$p->id;$minor=$charge['balance_transaction']['net'];
    return [['query'=>['currency'=>'AUD','accountId'=>42],'transactions'=>[['referenceNumber'=>$ref,'type'=>'CREDIT',
        'amount'=>['value'=>$minor/100,'currency'=>'AUD'],'date'=>now()->toIso8601String(),'details'=>['paymentReference'=>'Stripe '.$po]]]],
        '42',$ref,['id'=>$po,'automatic'=>true,'status'=>'paid','reconciliation_status'=>'completed','amount'=>$minor,'currency'=>'aud'],
        [$charge['balance_transaction']+['type'=>'charge']]];
}
it('collects a later same-currency fee from proven bank cash once and conserves the pooled amount',function () {
    [$p,$charge,$wallet]=auditReceipt($this,'AUD');walletStripePayoutEvidence($wallet);
    $bank=app(WiseDepositReconciliation::class);$args=auditBankEvidence($p,$charge);
    expect($bank->reconcile(...$args))->toBe(1000);
    $debt=auditFee($this);
    expect($this->ledger->balances($wallet)['available_minor'])->toBe(8300);
    $collector=app(\App\Services\SystemFeeCollections::class);
    $collector->collect($this->business->id);
    expect($debt->fresh()->conversion['collected_minor'])->toBe(400);
    expect($collector->collect($this->business->id))->toBe(0);
    expect($bank->reconcile(...$args))->toBe(1400);
    $account=app(BookbollTreasury::class)->account('recorded');
    expect($bank->balances($account)['available_minor'])->toBe(1400);
    expect((int)$wallet->entries()->sum('amount_minor')+$bank->balances($account)['cash_minor'])->toBe(9700);
    expect(Payment::find($debt->charge_record_id)->status)->toBe('paid');
});
it('never turns uncollected fees or funds reserved for payout into company cash',function () {
    [$p,$charge,$wallet]=auditReceipt($this,'AUD');walletStripePayoutEvidence($wallet);
    app(WiseDepositReconciliation::class)->reconcile(...auditBankEvidence($p,$charge));
    $payout=$wallet->payouts()->create(['cycle'=>'2026-11','amount_minor'=>8700,'bank_snapshot'=>[]]);
    $debt=auditFee($this);$collector=app(\App\Services\SystemFeeCollections::class);
    expect($collector->collect($this->business->id))->toBe(0);
    expect(Payment::find($debt->charge_record_id)->status)->toBe('unpaid');
    $payout->update(['status'=>'cancelled']);
    $collector->collect($this->business->id);
    expect($debt->fresh()->conversion['collected_minor'])->toBe(400);
});
it('collects only the funded part of a fee and collects the rest from a later deposit',function () {
    [$p,$charge,$wallet]=auditReceipt($this,'AUD');walletStripePayoutEvidence($wallet);
    app(WiseDepositReconciliation::class)->reconcile(...auditBankEvidence($p,$charge));
    $debt=auditFee($this,10000);$collector=app(\App\Services\SystemFeeCollections::class);
    $collector->collect($this->business->id);
    expect($debt->fresh()->conversion['collected_minor'])->toBe(8700);
    expect(Payment::find($debt->charge_record_id)->status)->toBe('unpaid');
    expect($collector->collect($this->business->id))->toBe(0);
    [$p2,$charge2]=auditReceipt($this,'AUD');walletStripePayoutEvidence($wallet);
    app(WiseDepositReconciliation::class)->reconcile(...auditBankEvidence($p2,$charge2));
    expect($debt->fresh()->conversion['collected_minor'])->toBe(10000);
    expect(Payment::find($debt->charge_record_id)->status)->toBe('paid');
    $account=app(BookbollTreasury::class)->account('recorded');
    expect(app(WiseDepositReconciliation::class)->balances($account)['cash_minor'])->toBe(12000);
    expect($this->ledger->balances($wallet)['available_minor'])->toBe(7400);
});
it('reverses both sides of a collected membership system fee when its cash receipt is voided',function () {
    [$p,$charge,$wallet]=auditMember($this);walletStripePayoutEvidence($wallet);
    app(WiseDepositReconciliation::class)->reconcile(...auditBankEvidence($p,$charge));
    $member=ProviderMember::sole();
    $receipt=$member->payments()->create(['request_id'=>(string)Str::uuid(),'charge_id'=>$member->charges()->first()->id,
        'amount'=>100,'method'=>'cash','paid_on'=>now()->toDateString(),'recorded_by'=>$this->owner->id]);
    $fees=app(\App\Services\MembershipOfflineFees::class);$fees->record($member,$receipt);
    $collector=app(\App\Services\SystemFeeCollections::class);
    $collector->collect($this->business->id);
    expect(BusinessWalletDebt::sole()->conversion['collected_minor'])->toBe(168);
    $fees->void($member,$receipt);
    $collector->collect($this->business->id);
    expect(BusinessWalletDebt::sole()->conversion['collected_minor'])->toBe(0);
    $fees->void($member,$receipt);
    expect($collector->collect($this->business->id))->toBe(0);
    expect($this->ledger->balances($wallet)['available_minor'])->toBe(3567);
    $account=app(BookbollTreasury::class)->account('recorded');
    expect(app(WiseDepositReconciliation::class)->balances($account)['cash_minor'])->toBe(420);
});
it('does not credit assessed fees without a reconciled Wise deposit',function () {
    [$p,$charge,$wallet]=auditReceipt($this,'AUD');walletStripePayoutEvidence($wallet);
    $debt=auditFee($this);
    $account=app(BookbollTreasury::class)->account('recorded');
    expect(app(\App\Services\SystemFeeCollections::class)->collect($this->business->id))->toBe(0);
    expect($account->cashEntries()->count())->toBe(0);
    expect($debt->fresh()->conversion['rate_source'])->toBe('same_currency');
});
it('fixes a foreign-currency system fee to the existing verified Stripe rate without waiting for another sale',function () {
    [$p,$charge,$wallet]=auditReceipt($this);walletStripePayoutEvidence($wallet);
    $this->travel(1)->hours();$debt=auditFee($this,400,'QAR');
    expect($debt->conversion['exchange_rate'])->toBe(0.42);
    expect($debt->conversion['rate_source'])->toBe('latest_confirmed_stripe_rate');
    expect($this->ledger->balances($wallet)['available_minor'])->toBe(3399);
    $charge['balance_transaction']['exchange_rate']=0.6;
    app(StripeProcessingFees::class)->record($charge);
    expect($debt->fresh()->conversion['amount_minor'])->toBe(168);
});
it('discovers missed membership refunds and disputes through the Stripe status poll',function () {
    [$p,$charge,$wallet]=auditMember($this);walletStripePayoutEvidence($wallet);
    $gateway=Mockery::mock(\App\Services\StripeWalletGateway::class);
    $charge['amount_refunded']=2500;$charge['disputed']=true;
    $gateway->shouldReceive('charge')->with($p->charge_id)->andReturn($charge);
    $gateway->shouldReceive('dispute')->with($p->charge_id,null)->andReturn(['id'=>'dp_poll','charge'=>$p->charge_id,'currency'=>'qar','amount'=>2500,'status'=>'needs_response']);
    app()->instance(\App\Services\StripeWalletGateway::class,$gateway);
    app(\App\Services\StripeWalletAvailability::class)->syncCharge($p->charge_id);
    expect($this->ledger->balances($wallet)['available_minor'])->toBe(1677);
    expect($p->fresh()->processor_adjustment['dispute_id'])->toBe('dp_poll');
});

it('runs the deployed preview check with rollback-only fixtures and refuses other environments',function () {
    $this->artisan('preview:verify-wallet-accounting')->assertFailed();
    DB::connection()->getPdo();
    $database=config('database.connections.mysql.database');
    $before=[Business::count(),Payment::count(),BusinessWalletDebt::count(),DB::transactionLevel()];
    config(['preview.enabled'=>true,'preview.workspace'=>true,'preview.stripe_sandbox'=>true,
        'app.url'=>'https://bookboll-admin-preview.up.railway.app','services.stripe.secret'=>'sk_test_fixture','services.stripe.key'=>'pk_test_fixture',
        'database.connections.mysql.database'=>'bookboll_preview']);
    DB::connection()->setDatabaseName('bookboll_preview');
    $this->mock(\App\Support\PaymentReleaseGate::class)->shouldReceive('assertReady')->with('refunds')->andReturnNull();
    try { $exit=\Illuminate\Support\Facades\Artisan::call('preview:verify-wallet-accounting'); $this->assertSame(0, $exit, \Illuminate\Support\Facades\Artisan::output()); }
    finally { config(['database.connections.mysql.database'=>$database]); DB::connection()->setDatabaseName($database); }
    expect([Business::count(),Payment::count(),BusinessWalletDebt::count(),DB::transactionLevel()])->toBe($before);
});

it('converts fee currencies with different minor-unit scales correctly', function ($currency,$major,$rate,$feeMinor,$expected) {
    BusinessWallet::create(['business_id'=>$this->business->id,'currency'=>'AUD']);
    Payment::forceCreate(['user_id'=>$this->owner->id,'amount'=>$major,'currency'=>$currency,'type'=>'full','method'=>'online',
        'status'=>'paid','paid_at'=>now(),'date'=>now(),'charge_id'=>'ch_scale','payment_id'=>'SCALE',
        'financial_context'=>['business_id'=>$this->business->id,'wallet_version'=>2],
        'processing_cost'=>['status'=>'confirmed','exchange_rate'=>$rate,'balance_transaction_id'=>'txn_scale','settlement_currency'=>'AUD',
            'charge_amount_minor'=>\App\Support\Money::toMinor($major,$currency),'settlement_amount_minor'=>10000]]);
    $debt=auditFee($this,$feeMinor,$currency);
    expect($debt->conversion['amount_minor'])->toBe($expected);
})->with([['JPY',10000,1.0,400,400],['BHD',100,0.1,4000,400]]);

it('reserves a dispute that exists before the first membership receipt is created', function () {
    $gateway=Mockery::mock(\App\Services\StripeWalletGateway::class);
    $gateway->shouldReceive('dispute')->once()->andReturnUsing(fn ($id) => [
        'id'=>'dp_before_receipt','charge'=>$id,'currency'=>'qar','amount'=>10000,'status'=>'needs_response']);
    app()->instance(\App\Services\StripeWalletGateway::class,$gateway);
    [$p,$charge,$wallet]=auditMember($this,true);
    expect($p->fresh()->processor_adjustment['loss_minor'])->toBe(10000);
    expect((int)$wallet->entries()->sum('amount_minor'))->toBe(-213);
    walletStripePayoutEvidence($wallet);
    expect($this->ledger->balances($wallet)['available_minor'])->toBe(-213);
});
