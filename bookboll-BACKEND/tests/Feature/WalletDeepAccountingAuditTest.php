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
function deepBooking($t, string $currency='QAR'): Booking {
    return Booking::create(['user_id'=>$t->owner->id,'venue_id'=>$t->venue->id,'listing_id'=>$t->listing->id,'date'=>'2026-12-20',
        'start_time'=>'17:00','end_time'=>'18:00','subtotal'=>100,'total_price'=>100,'currency'=>$currency,'status'=>'pending',
        'origin'=>'bookboll_web','commission_channel'=>'marketplace','commission_effective_pct'=>10,'commission_fee_minor'=>1000,
        'commission_currency'=>$currency,'payment_method'=>'online_payment']);
}
function deepReceipt($t, string $currency='QAR', string $paymentType='full'): array {
    $b=deepBooking($t,$currency);
    $p=Payment::create(['booking_id'=>$b->id,'user_id'=>$b->user_id,'amount'=>100,'currency'=>$currency,'type'=>$paymentType,'method'=>'online',
        'status'=>'paid','paid_at'=>now(),'date'=>now(),'charge_id'=>'ch_audit'.$b->id,'payment_id'=>'AUDIT-'.$b->id]);
    $gross=$currency==='AUD'?10000:4200; $fee=$currency==='AUD'?300:213;
    $charge=['id'=>$p->charge_id,'currency'=>strtolower($currency),'amount'=>10000,'amount_captured'=>10000,'created'=>now()->timestamp,
        'paid'=>true,'captured'=>true,'amount_refunded'=>0,'refunds'=>['data'=>[]],'balance_transaction'=>[
        'id'=>'txn_audit'.$p->id,'source'=>$p->charge_id,'currency'=>'aud','amount'=>$gross,'fee'=>$fee,'net'=>$gross-$fee,
        'status'=>'available','available_on'=>now()->timestamp,'exchange_rate'=>$currency==='AUD'?null:0.42,'fee_details'=>[]]];
    app(StripeProcessingFees::class)->record($charge);
    return [$p,$charge,BusinessWallet::sole()];
}
function deepMember($t, bool $disputed = false): array {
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

it('AUDIT full membership credit refund removes received money once without refunding Stripe',function () {
    [$payment,$charge,$wallet]=deepMember($this);
    $gateway=Mockery::mock(StripeRefundGateway::class);
    $gateway->shouldReceive('charge')->andReturn($charge);
    $gateway->shouldNotReceive('create');
    app()->instance(StripeRefundGateway::class,$gateway);
    $service=app(PaymentRefundService::class);
    $preview=$service->preview($this->admin,$payment->id);
    $service->refund($this->admin,$payment->id,$preview['fingerprint'],'requested_by_customer','provider');
    $entryCount=$wallet->entries()->count();
    $service->refund($this->admin,$payment->id,$preview['fingerprint'],'requested_by_customer','provider');
    $member=ProviderMember::sole();
    $summary=app(ProviderMemberLedger::class)->summary($member);
    fwrite(STDERR,json_encode(['audit'=>'member-refund','payment_status'=>$payment->fresh()->status,
        'wallet_minor'=>$this->ledger->balances($wallet)['balance_minor'],'member_status'=>$member->status,
        'received'=>$summary['received'],'balance'=>$summary['balance']]).PHP_EOL);
    $credit=\App\Models\CustomerBookingCredit::where('payment_id',$payment->id)->sole();
    $refund=\App\Models\PaymentRefund::where('source_payment_id',$payment->id)->sole();
    expect($summary['received'])->toBe(0.0)->and($summary['balance'])->toBe(100.0)
        ->and($payment->fresh()->status)->toBe('refunded')
        ->and($refund->delivery_method)->toBe('bookboll_credit')->and($refund->status)->toBe('succeeded')
        ->and($refund->stripe_refund_id)->toBeNull()
        ->and($credit->native_currency)->toBe('QAR')->and($credit->native_amount_minor)->toBe(10000)
        ->and($credit->currency)->toBe('AUD')->and($credit->amount_minor)->toBe(4200)
        ->and($this->ledger->balances($wallet)['balance_minor'])->toBe(-633)
        ->and($wallet->entries()->count())->toBe($entryCount);
});

it('AUDIT a fully itemized mixed Stripe payout reconciles its cash and charges including its own withdrawal',function () {
    [$prior,$priorCharge,$priorWallet]=deepReceipt($this);
    $priorCharge['amount_refunded']=2500;
    $priorCharge['refunds']['data']=[['id'=>'re_otherreceipt','charge'=>$prior->charge_id,'amount'=>2500,
        'currency'=>'qar','status'=>'succeeded','balance_transaction'=>'txn_refund']];
    app(\App\Services\BusinessWalletProcessor::class)->reconcile($priorCharge);
    [$payment,$charge,$wallet]=deepReceipt($this);
    $statement=['query'=>['currency'=>'AUD','accountId'=>42],'transactions'=>[['referenceNumber'=>'DEEP-DEPOSIT','type'=>'CREDIT',
        'amount'=>['value'=>29.37,'currency'=>'AUD'],'date'=>now()->toIso8601String(),'details'=>['paymentReference'=>'Stripe po_deep']]]];
    $payout=['id'=>'po_deep','automatic'=>true,'status'=>'paid','reconciliation_status'=>'completed','amount'=>2937,'currency'=>'aud','balance_transaction'=>'txn_payout'];
    $item=$charge['balance_transaction']+['type'=>'charge'];
    $adjustment=['id'=>'txn_refund','type'=>'refund','source'=>'re_otherreceipt','currency'=>'aud','amount'=>-1050,'fee'=>0,'net'=>-1050];
    $withdrawal=['id'=>'txn_payout','type'=>'payout','source'=>'po_deep','currency'=>'aud','amount'=>-2937,'fee'=>0,'net'=>-2937];
    app(WiseDepositReconciliation::class)->reconcile($statement,'42','DEEP-DEPOSIT',$payout,[$withdrawal,$item,$adjustment]);
    expect(DB::table('bookboll_wise_deposits')->count())->toBe(1);
    app(WiseDepositReconciliation::class)->reconcile($statement,'42','DEEP-DEPOSIT',$payout,[$withdrawal,$item,$adjustment]);
    expect(DB::table('bookboll_wise_deposits')->count())->toBe(1)
        ->and(DB::table('stripe_wallet_payout_items')->where('balance_transaction_id','txn_payout')->exists())->toBeFalse();
});

it('AUDIT external refund of a Bookboll venue removes spendable treasury money',function () {
    $this->venue->forceFill(['operator_type'=>'bookboll','business_id'=>null,'owner_user_id'=>null])->save();
    $b=deepBooking($this,'AUD');
    $p=Payment::create(['booking_id'=>$b->id,'user_id'=>$b->user_id,'amount'=>100,'currency'=>'AUD','type'=>'full','method'=>'online',
        'status'=>'paid','paid_at'=>now(),'date'=>now(),'charge_id'=>'ch_owned','payment_id'=>'DEEP-OWNED']);
    $charge=['id'=>'ch_owned','currency'=>'aud','amount'=>10000,'amount_captured'=>10000,'created'=>now()->timestamp,
        'paid'=>true,'captured'=>true,'amount_refunded'=>0,'refunds'=>['data'=>[]],'balance_transaction'=>[
        'id'=>'txn_owned','source'=>'ch_owned','currency'=>'aud','amount'=>10000,'fee'=>300,'net'=>9700,'type'=>'charge',
        'status'=>'available','available_on'=>now()->timestamp,'exchange_rate'=>null]];
    app(StripeProcessingFees::class)->record($charge);
    $statement=['query'=>['currency'=>'AUD','accountId'=>42],'transactions'=>[['referenceNumber'=>'DEEP-OWNED','type'=>'CREDIT',
        'amount'=>['value'=>97,'currency'=>'AUD'],'date'=>now()->toIso8601String(),'details'=>['paymentReference'=>'Stripe po_owned']]]];
    $payout=['id'=>'po_owned','automatic'=>true,'status'=>'paid','reconciliation_status'=>'completed','amount'=>9700,'currency'=>'aud'];
    app(WiseDepositReconciliation::class)->reconcile($statement,'42','DEEP-OWNED',$payout,[$charge['balance_transaction']]);
    $charge['amount_refunded']=10000;
    $charge['refunds']['data']=[['id'=>'re_owned','amount'=>10000,'currency'=>'aud','status'=>'succeeded','charge'=>'ch_owned']];
    app(\App\Services\BusinessWalletProcessor::class)->reconcile($charge);
    app(StripeProcessingFees::class)->record($charge);
    $row=app(BookbollEarnings::class)->row($p->fresh());
    $balances=app(WiseDepositReconciliation::class)->balances(app(BookbollTreasury::class)->account('recorded'));
    fwrite(STDERR,json_encode(['audit'=>'bookboll-external-refund','stripe_refund_minor'=>10000,
        'earnings'=>$row['amount_minor'],'status'=>$p->fresh()->status,'balances'=>$balances]).PHP_EOL);
    expect($balances['available_minor'])->toBe(0);
});

it('AUDIT refund polling repairs a missed booking refund webhook',function () {
    [$p,$charge,$wallet]=deepReceipt($this,'AUD');
    walletStripePayoutEvidence($wallet);
    $charge['amount_refunded']=10000;
    $charge['refunds']['data']=[['id'=>'re_missed','amount'=>10000,'currency'=>'aud','status'=>'succeeded','charge'=>$p->charge_id]];
    $gateway=Mockery::mock(\App\Services\StripeWalletGateway::class);
    $gateway->shouldReceive('charge')->once()->andReturn($charge);
    app()->instance(\App\Services\StripeWalletGateway::class,$gateway);
    app(\App\Services\StripeWalletAvailability::class)->syncCharge($p->charge_id);
    fwrite(STDERR,json_encode(['audit'=>'missed-booking-refund','stripe_refund_minor'=>10000,
        'wallet'=>$this->ledger->balances($wallet),'adjustment'=>$p->fresh()->processor_adjustment]).PHP_EOL);
    expect($this->ledger->balances($wallet)['available_minor'])->toBe(-300);
});

it('AUDIT own-spot event fees participate in actual Stripe cost and company cash accounting',function () {
    $p=Payment::create(['user_id'=>$this->owner->id,'source_type'=>'hosted_game','type'=>'commission','method'=>'online','amount'=>10,'currency'=>'AUD',
        'recipient'=>'@bookboll','status'=>'paid','paid_at'=>now(),'date'=>now(),'charge_id'=>'ch_ownevent','payment_id'=>'game-fee-deep',
        'financial_context'=>['event_fee_rate'=>10,'channel'=>'marketplace']]);
    $charge=['id'=>'ch_ownevent','currency'=>'aud','amount'=>1000,'amount_captured'=>1000,'created'=>now()->timestamp,
        'paid'=>true,'captured'=>true,'amount_refunded'=>0,'refunds'=>['data'=>[]],'balance_transaction'=>[
        'id'=>'txn_ownevent','source'=>'ch_ownevent','currency'=>'aud','amount'=>1000,'fee'=>59,'net'=>941,'type'=>'charge',
        'status'=>'available','available_on'=>now()->timestamp,'exchange_rate'=>null]];
    app(StripeProcessingFees::class)->record($charge);
    fwrite(STDERR,json_encode(['audit'=>'own-event-fee','cost'=>$p->fresh()->processing_cost,
        'earnings_included'=>app(BookbollEarnings::class)->query()->whereKey($p->id)->exists()]).PHP_EOL);
    expect($p->fresh()->processing_cost['settlement_fee_minor'] ?? null)->toBe(59);
});

it('AUDIT refund FX differences are represented in the total ownership ledger',function () {
    [$p,$charge,$wallet]=deepMember($this);
    $charge['amount_refunded']=10000;
    $charge['refunds']['data']=[['id'=>'re_fx','amount'=>10000,'currency'=>'qar','status'=>'succeeded','charge'=>$p->charge_id,
        'balance_transaction'=>['id'=>'txn_refundfx','type'=>'refund','source'=>'re_fx','currency'=>'aud','amount'=>-4500,'fee'=>0,'net'=>-4500,'exchange_rate'=>0.45]]];
    app(\App\Services\BusinessWalletProcessor::class)->reconcile($charge);
    $provider=$this->ledger->balances($wallet)['balance_minor'];
    $company=app(BookbollEarnings::class)->row($p->fresh())['amount_minor'];
    $processorNet=3987-4500;
    fwrite(STDERR,json_encode(['audit'=>'refund-fx','provider_minor'=>$provider,'bookboll_minor'=>$company,
        'actual_stripe_net_minor'=>$processorNet,'unallocated_difference_minor'=>$provider+$company-$processorNet]).PHP_EOL);
    expect($provider+$company)->toBe($processorNet);
});

it('AUDIT collected system fees cannot remain spendable after their only funding receipt is refunded',function () {
    [$p,$charge,$wallet]=deepReceipt($this,'AUD');
    walletStripePayoutEvidence($wallet);
    $b=deepBooking($this,'AUD');
    $b->forceFill(['financial_context'=>array_merge($b->financial_context,['offline_fee_assessed'=>true,
        'offline_fee_minor'=>200,'offline_fee_rate'=>2])])->saveQuietly();
    $this->ledger->offline($b);
    $statement=['query'=>['currency'=>'AUD','accountId'=>42],'transactions'=>[['referenceNumber'=>'DEEP-FEE','type'=>'CREDIT',
        'amount'=>['value'=>97,'currency'=>'AUD'],'date'=>now()->toIso8601String(),'details'=>['paymentReference'=>'Stripe po_feerefund']]]];
    $payout=['id'=>'po_feerefund','automatic'=>true,'status'=>'paid','reconciliation_status'=>'completed','amount'=>9700,'currency'=>'aud'];
    app(WiseDepositReconciliation::class)->reconcile($statement,'42','DEEP-FEE',$payout,[$charge['balance_transaction']+['type'=>'charge']]);
    $charge['amount_refunded']=10000;
    $charge['refunds']['data']=[['id'=>'re_funding','amount'=>10000,'currency'=>'aud','status'=>'succeeded','charge'=>$p->charge_id]];
    app(\App\Services\BusinessWalletProcessor::class)->reconcile($charge);
    app(\App\Services\SystemFeeCollections::class)->collect($this->business->id);
    $balances=app(WiseDepositReconciliation::class)->balances(app(BookbollTreasury::class)->account('recorded'));
    fwrite(STDERR,json_encode(['audit'=>'system-fee-funding-refunded','wallet'=>$this->ledger->balances($wallet),
        'company'=>$balances,'actual_pool_net_minor'=>-300]).PHP_EOL);
    expect($balances['available_minor'])->toBe(0);
});

it('AUDIT full booking credit refund updates paid status once without refunding Stripe',function () {
    [$p,$charge,$wallet]=deepReceipt($this,'AUD');
    $p->booking->update(['status'=>'confirmed','payment_status'=>'fully_paid']);
    $gateway=Mockery::mock(StripeRefundGateway::class);
    $gateway->shouldReceive('charge')->andReturn($charge);
    $gateway->shouldNotReceive('create');
    app()->instance(StripeRefundGateway::class,$gateway);
    $service=app(PaymentRefundService::class);
    $preview=$service->preview($this->admin,$p->id);
    $service->refund($this->admin,$p->id,$preview['fingerprint'],'requested_by_customer','provider');
    $entryCount=$wallet->entries()->count();
    $service->refund($this->admin,$p->id,$preview['fingerprint'],'requested_by_customer','provider');
    fwrite(STDERR,json_encode(['audit'=>'booking-paid-status','receipt'=>$p->fresh()->status,
        'booking_payment_status'=>$p->booking->fresh()->payment_status,'booking_status'=>$p->booking->fresh()->status]).PHP_EOL);
    $credit=\App\Models\CustomerBookingCredit::where('payment_id',$p->id)->sole();
    $refund=\App\Models\PaymentRefund::where('source_payment_id',$p->id)->sole();
    expect($p->booking->fresh()->payment_status)->toBe('pending')
        ->and($p->booking->fresh()->status)->toBe('confirmed')
        ->and($p->fresh()->status)->toBe('refunded')
        ->and($refund->delivery_method)->toBe('bookboll_credit')->and($refund->status)->toBe('succeeded')
        ->and($refund->stripe_refund_id)->toBeNull()
        ->and($credit->native_currency)->toBe('AUD')->and($credit->native_amount_minor)->toBe(10000)
        ->and($credit->amount_minor)->toBe(10000)
        ->and($this->ledger->balances($wallet)['balance_minor'])->toBe(-1300)
        ->and($wallet->entries()->count())->toBe($entryCount);
});

it('keeps FX losses idempotent and distinguishes partial refunds from principal and dispute costs',function () {
    [$p,$charge,$wallet]=deepMember($this);
    $charge['amount_refunded']=2500;
    $charge['refunds']['data']=[['id'=>'re_partialfx','charge'=>$p->charge_id,'amount'=>2500,'currency'=>'qar','status'=>'succeeded',
        'balance_transaction'=>['id'=>'txn_partialfx','source'=>'re_partialfx','amount'=>-1125,'fee'=>0,'net'=>-1125,'currency'=>'aud']]];
    $processor=app(\App\Services\BusinessWalletProcessor::class);
    $processor->reconcile($charge);$count=$wallet->entries()->count();
    $processor->reconcile($charge);
    expect($wallet->entries()->count())->toBe($count)
        ->and($this->ledger->balances($wallet)['balance_minor']+app(BookbollEarnings::class)->row($p->fresh())['amount_minor'])->toBe(3987-1125)
        ->and(app(ProviderMemberLedger::class)->summary(ProviderMember::sole())['received'])->toBe(75.0)
        ->and(ProviderMember::sole()->effectiveStatus())->toBe('paused');
});

it('restores membership access after a won dispute without cancelling other billing periods',function () {
    [$p,$charge,$wallet]=deepMember($this);
    $du=['id'=>'du_access','charge'=>$p->charge_id,'currency'=>'qar','amount'=>10000,'status'=>'under_review','balance_transactions'=>[]];
    app(\App\Services\BusinessWalletProcessor::class)->reconcile($charge,$du);
    expect(ProviderMember::sole()->effectiveStatus())->toBe('paused')
        ->and(app(ProviderMemberLedger::class)->summary(ProviderMember::sole())['received'])->toBe(0.0);
    $du['status']='won';
    app(\App\Services\BusinessWalletProcessor::class)->reconcile($charge,$du);
    expect(ProviderMember::sole()->effectiveStatus())->toBe('active')
        ->and(app(ProviderMemberLedger::class)->summary(ProviderMember::sole())['received'])->toBe(100.0);
});

it('keeps actual dispute fees separate from FX loss and returned principal',function () {
    [$p,$charge,$wallet]=deepMember($this);
    $du=['id'=>'du_fx','charge'=>$p->charge_id,'currency'=>'qar','amount'=>10000,'status'=>'under_review','balance_transactions'=>[
        ['id'=>'txn_dufx','source'=>'du_fx','amount'=>-4500,'fee'=>2500,'net'=>-7000,'currency'=>'aud']]];
    $processor=app(\App\Services\BusinessWalletProcessor::class);
    $processor->reconcile($charge,$du);
    expect($this->ledger->balances($wallet)['balance_minor'])->toBe(-3013);
    $du['status']='won';
    $du['balance_transactions'][]=['id'=>'txn_dufxreturn','source'=>'du_fx','amount'=>4400,'fee'=>0,'net'=>4400,'currency'=>'aud'];
    $processor->reconcile($charge,$du);
    $count=$wallet->entries()->count();$processor->reconcile($charge,$du);
    expect($this->ledger->balances($wallet)['balance_minor']+app(BookbollEarnings::class)->row($p->fresh())['amount_minor'])->toBe(3987-7000+4400)
        ->and($wallet->entries()->count())->toBe($count);
});

it('routes owned venue refund FX and all receipt income only to Bookboll',function () {
    $this->venue->forceFill(['operator_type'=>'bookboll','business_id'=>null,'owner_user_id'=>null])->save();
    $b=deepBooking($this);
    $p=Payment::create(['booking_id'=>$b->id,'user_id'=>$b->user_id,'amount'=>100,'currency'=>'QAR','type'=>'full',
        'method'=>'online','status'=>'paid','paid_at'=>now(),'date'=>now(),'charge_id'=>'ch_ownedfx','payment_id'=>'AUDIT-OWNED-FX']);
    $charge=['id'=>$p->charge_id,'currency'=>'qar','amount'=>10000,'amount_captured'=>10000,'created'=>now()->timestamp,
        'paid'=>true,'captured'=>true,'amount_refunded'=>0,'refunds'=>['data'=>[]],'balance_transaction'=>[
        'id'=>'txn_ownedfx','source'=>$p->charge_id,'currency'=>'aud','amount'=>4200,'fee'=>213,'net'=>3987,
        'status'=>'available','available_on'=>now()->timestamp,'exchange_rate'=>0.42]];
    app(StripeProcessingFees::class)->record($charge);
    expect(app(BookbollEarnings::class)->row($p->fresh())['amount_minor'])->toBe(3987)->and(BusinessWallet::count())->toBe(0);
    $charge['amount_refunded']=10000;$charge['refunds']['data']=[['id'=>'re_ownedfx','amount'=>10000,'currency'=>'qar','status'=>'succeeded',
        'charge'=>$p->charge_id,'balance_transaction'=>['id'=>'txn_ownedfxrefund','source'=>'re_ownedfx','amount'=>-4500,'fee'=>0,'net'=>-4500,'currency'=>'aud']]];
    app(\App\Services\BusinessWalletProcessor::class)->reconcile($charge);
    expect(app(BookbollEarnings::class)->row($p->fresh())['amount_minor'])->toBe(-513)
        ->and(BusinessWallet::count())->toBe(0)
        ->and(app(BookbollTreasury::class)->account('recorded')->entries()->where('type','stripe_fx_adjustment')->sum('amount_minor'))->toBe('-300');
});

it('does not revive a cancelled booking or mark refunded money paid',function () {
    [$p,$charge,$wallet]=deepReceipt($this,'AUD');
    $p->booking->forceFill(['status'=>'cancelled','payment_status'=>'fully_paid','full_payment_received'=>true])->saveQuietly();
    $charge['amount_refunded']=10000;
    $charge['refunds']['data']=[['id'=>'re_cancelled','amount'=>10000,'currency'=>'aud','status'=>'succeeded','charge'=>$p->charge_id]];
    app(\App\Services\BusinessWalletProcessor::class)->reconcile($charge);
    expect($p->booking->fresh()->status)->toBe('cancelled')
        ->and($p->booking->fresh()->payment_status)->toBe('cancelled')
        ->and((bool)$p->booking->fresh()->full_payment_received)->toBeFalse();
});

it('does not clear a previous booking dispute when a refund-only response omits it',function () {
    [$p,$charge,$wallet]=deepReceipt($this,'AUD');
    $processor=app(\App\Services\BusinessWalletProcessor::class);
    $processor->reconcile($charge,['id'=>'du_keep','charge'=>$p->charge_id,'currency'=>'aud','amount'=>10000,'status'=>'under_review']);
    $before=$this->ledger->balances($wallet)['balance_minor'];
    $processor->reconcile($charge);
    expect($this->ledger->balances($wallet)['balance_minor'])->toBe($before)->and($p->fresh()->processor_adjustment['loss_minor'])->toBe(10000);
});

it('conserves rounding across many small partial refunds instead of rounding every reversal in isolation',function () {
    [$p,$charge,$wallet]=deepMember($this);
    for($i=1;$i<=4;$i++) {
        $charge['amount_refunded']=$i;
        $charge['refunds']['data'][]=['id'=>'re_cent'.$i,'charge'=>$p->charge_id,'amount'=>1,'currency'=>'qar','status'=>'succeeded',
            'balance_transaction'=>['id'=>'txn_cent'.$i,'source'=>'re_cent'.$i,'amount'=>-1,'fee'=>0,'net'=>-1,'currency'=>'aud']];
        app(\App\Services\BusinessWalletProcessor::class)->reconcile($charge);
        expect($this->ledger->balances($wallet)['balance_minor']+app(BookbollEarnings::class)->row($p->fresh())['amount_minor'])->toBe(3987-$i);
    }
});

it('shows the same historical cancellation fee in payment details without attaching clearing warnings to local deductions',function () {
    [$p,$charge,$wallet]=deepReceipt($this,'AUD');
    $fee=$this->ledger->entry($wallet,'historical-retained:'.$p->id,'retained_fee',-400,now(),[
        'payment_id'=>$p->id,'booking_id'=>$p->booking_id,'stripe_settlement_required'=>false,'description'=>'Historical cancellation fee']);
    $feePayment=Payment::withoutEvents(fn()=>Payment::create(['payment_id'=>'WALLET-'.$fee->id,'user_id'=>$this->owner->id,
        'source_type'=>'wallet_fee','type'=>'retained_refund_fee','method'=>'wallet','status'=>'paid','amount'=>4,'currency'=>'AUD',
        'recipient'=>'@bookboll','date'=>now(),'financial_context'=>array_merge($p->financial_context,[
            'wallet_charge'=>true,'wallet_entry_id'=>$fee->id,'wallet_booking_id'=>$p->booking_id])]));
    $fee->update(['metadata'=>array_merge($fee->metadata??[],['charge_record_id'=>$feePayment->id])]);
    $feeDetails=app(\App\Services\PaymentDetailService::class)->details($this->admin,$feePayment->id);
    expect($feeDetails['wallet_adjustments'][0]['amount'])->toBe(4.0);
    $details=app(\App\Services\PaymentDetailService::class)->details($this->admin,$p->id);
    expect($details['wallet_adjustments'][0]['amount'])->toBe(4.0)
        ->and($details['wallet_adjustments'][0]['currency'])->toBe('AUD');
    $summary=[];
    $page=app(\App\Services\BusinessWalletStatement::class)->paginate($wallet,[],$wallet->entries(),$summary);
    $local=collect($page->items())->firstWhere('kind','cancellation_fee');
    expect($local->stripe_availability)->toBeNull()->and($local->statement_status)->toBe('Completed');
    $this->ledger->entry($wallet,$fee->event_key.':release','refund_failed',400,now(),[
        'payment_id'=>$p->id,'booking_id'=>$p->booking_id,'stripe_settlement_required'=>false]);
    $details=app(\App\Services\PaymentDetailService::class)->details($this->admin,$p->id);
    expect($details['wallet_adjustments'][0]['amount'])->toBe(0.0)->and($details['wallet_adjustments'][0]['status'])->toBe('Reversed');
});

it('conserves small booking refunds across the provider and company allocations',function () {
    [$p,$charge,$wallet]=deepReceipt($this);
    for($i=1;$i<=4;$i++) {
        $charge['amount_refunded']=$i;
        $charge['refunds']['data'][]=['id'=>'re_bookingcent'.$i,'charge'=>$p->charge_id,'amount'=>1,'currency'=>'qar','status'=>'succeeded',
            'balance_transaction'=>['id'=>'txn_bookingcent'.$i,'source'=>'re_bookingcent'.$i,'amount'=>-1,'fee'=>0,'net'=>-1,'currency'=>'aud']];
        app(\App\Services\BusinessWalletProcessor::class)->reconcile($charge);
        expect($this->ledger->balances($wallet)['balance_minor']+app(BookbollEarnings::class)->row($p->fresh())['amount_minor'])->toBe(3987-$i);
    }
});

it('records FX costs in legacy wallet currency using the original confirmed settlement ratio',function () {
    config(['business_wallet.settlement_currency'=>false]);
    [$p,$charge,$wallet]=deepReceipt($this);
    expect($wallet->currency)->toBe('QAR');
    $charge['amount_refunded']=10000;
    $charge['refunds']['data']=[['id'=>'re_legacyfx','charge'=>$p->charge_id,'amount'=>10000,'currency'=>'qar','status'=>'succeeded',
        'balance_transaction'=>['id'=>'txn_legacyfx','source'=>'re_legacyfx','amount'=>-4500,'fee'=>0,'net'=>-4500,'currency'=>'aud']]];
    $processor=app(\App\Services\BusinessWalletProcessor::class);
    $processor->reconcile($charge);$processor->reconcile($charge);
    $fx=$wallet->entries()->where('type','stripe_fx_adjustment')->sole();
    expect((int)$fx->amount_minor)->toBe(-714)->and($fx->metadata['settlement_fx_minor'])->toBe(-300)
        ->and($fx->metadata['settlement_currency'])->toBe('AUD');
});

it('repairs recorded member reversals and cancelled booking flags without a processor request',function () {
    [$p,$charge,$wallet]=deepReceipt($this,'AUD');
    $p->forceFill(['status'=>'refunded'])->saveQuietly();
    $p->booking->forceFill(['status'=>'cancelled','payment_status'=>'fully_paid','full_payment_received'=>true])->saveQuietly();
    [$mp]=deepMember($this);
    $mp->forceFill(['status'=>'refunded'])->saveQuietly();
    $this->artisan('payments:reconcile-refund-projections --apply')->assertSuccessful();
    expect($p->booking->fresh()->payment_status)->toBe('cancelled')
        ->and((bool)$p->booking->fresh()->full_payment_received)->toBeFalse()
        ->and(app(ProviderMemberLedger::class)->summary(ProviderMember::sole())['received'])->toBe(0.0);
});

it('keeps owned membership refunds classified as Bookboll income and reversal without a provider split',function () {
    $rows=\App\Support\PaymentReportRules::rows([['id'=>999,'source_type'=>'membership','type'=>'full','method'=>'online','status'=>'paid',
        'amount'=>100,'currency'=>'QAR','recipient'=>'@bookboll',
        'financial_context'=>['operator'=>'bookboll','wallet_version'=>2,'channel'=>'marketplace'],
        'processor_adjustment'=>['loss_minor'=>10000,'state'=>'refunded']]]);
    expect(collect($rows)->pluck('category')->unique()->all())->toBe(['owned_online'])
        ->and(collect($rows)->where('status','paid')->sum('amount'))->toBe(0.0)
        ->and(collect($rows)->where('status','refunded')->sum('amount'))->toBe(100.0);
});

it('preserves saved internal owned-venue reporting proportions after a partial processor reversal',function () {
    [$p]=deepReceipt($this,'AUD');
    $data=$p->toArray();
    $data['financial_context']['operator']='bookboll';
    $data['owned_allocations']=[
        ['bucket'=>'platform','amount_minor'=>1000,'currency'=>'AUD','fee_rate'=>10,'basis'=>'booking_quote'],
        ['bucket'=>'venue','amount_minor'=>9000,'currency'=>'AUD','fee_rate'=>10,'basis'=>'booking_quote']];
    $data['processor_adjustment']=['loss_minor'=>2500,'state'=>'refunded'];
    $rows=collect(\App\Support\PaymentReportRules::rows([$data]));
    expect($rows->where('category','unclassified'))->toHaveCount(0)
        ->and($rows->where('status','paid')->sum('amount'))->toBe(75.0)
        ->and($rows->where('status','refunded')->sum('amount'))->toBe(25.0)
        ->and($rows->pluck('source_payment_id')->unique()->values()->all())->toBe([(string)$p->id]);
});
