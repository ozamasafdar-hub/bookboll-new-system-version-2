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
function auditReceipt($t, string $currency='QAR', string $paymentType='full'): array {
    $b=auditBooking($t,$currency);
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

it('debits a provider once when membership credit is issued and reserves that credit on bank refund',function (string $status) {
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
    // The provider keeps neither the gross receipt nor a refund of its commission.
    // AUD 35.67 cleared less AUD 42.00 leaves the 4.20 commission and 2.13 processing cost owed.
    expect($result['status'])->toBe('succeeded')->and($result['delivery_method'])->toBe('bookboll_credit')
        ->and($this->ledger->balances($wallet)['available_minor'])->toBe(-633);
    $credit=\App\Models\CustomerBookingCredit::where('payment_id',$payment->id)->sole();
    expect($credit->native_amount_minor)->toBe(10000)->and($credit->amount_minor)->toBe(4200);
    $bank=app(\App\Services\CustomerCreditBankRefunds::class)->issue($this->admin,$credit->id,10000,(string)Str::uuid(),'Membership refund');
    expect($bank->status)->toBe($status)->and($bank->backing_minor)->toBe(4200)
        ->and(\App\Services\CustomerCreditBankRefunds::reserved($credit,true))->toBe(10000)
        ->and($this->ledger->balances($wallet)['available_minor'])->toBe(-633);
})->with(['pending','succeeded']);

it('reconciles a membership card return once when the processor total arrives before the final refund status', function () {
    [$payment,$charge,$wallet]=auditMember($this);
    walletStripePayoutEvidence($wallet);
    $gateway=Mockery::mock(StripeRefundGateway::class);
    $gateway->shouldReceive('charge')->andReturnUsing(function () use (&$charge) { return $charge; });
    $return=['id'=>'re_wallet','charge'=>$payment->charge_id,'amount'=>7000,'currency'=>'qar','status'=>'pending'];
    $gateway->shouldReceive('create')->once()->andReturn($return);
    app()->instance(StripeRefundGateway::class,$gateway);
    $service=app(PaymentRefundService::class);
    $preview=$service->preview($this->admin,$payment->id);
    $service->refund($this->admin,$payment->id,$preview['fingerprint'],'requested_by_customer','provider');
    $credit=\App\Models\CustomerBookingCredit::where('payment_id',$payment->id)->sole();
    $bank=app(\App\Services\CustomerCreditBankRefunds::class);
    $request=$bank->issue($this->admin,$credit->id,7000,(string)Str::uuid(),'Partial membership return');
    $statement=fn()=>app(\App\Services\CustomerBookingCredit::class)->statement($this->owner)['balances'][0];
    $pending=app(\App\Services\CustomerBookingCredit::class)->statement($this->owner);
    expect($pending['balances'][0])->toMatchArray(['currency'=>'QAR','available_minor'=>3000,'refund_pending_minor'=>7000])
        ->and($pending['backing']['refund_pending_minor'])->toBe(2940)
        ->and($pending['entries'][0]['bank_refunds'][0])->not->toHaveKeys(['processor','charge_id','reason']);
    $charge['amount_refunded']=7000;
    $charge['refunds']['data']=[$return];
    $ledger=app(\App\Services\MembershipWalletLedger::class);
    $ledger->reconcile($payment,$charge);
    expect($statement()['available_minor'])->toBe(3000)->and($payment->fresh()->processor_adjustment)->toBeNull();

    $abbreviated=$charge;
    unset($abbreviated['refunds']);
    expect(fn()=>$ledger->reconcile($payment,$abbreviated))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
    expect($statement()['available_minor'])->toBe(3000);

    // A charge.refunded webhook also refreshes the membership via Checkout.
    // Its abbreviated snapshot must not undo the verified card allocation.
    $order=MembershipCollection::where('payment_id',$payment->id)->sole();
    $intent=['id'=>'pi_auditmember','status'=>'succeeded','latest_charge'=>$abbreviated];
    $before=$wallet->entries()->count();
    foreach ([1,2] as $attempt) {
        expect(app(MembershipCollections::class)->settle($order->fresh(),$intent))->toBe('paid');
    }
    expect($statement()['available_minor'])->toBe(3000)
        ->and($statement()['refund_pending_minor'])->toBe(7000)
        ->and($wallet->entries()->count())->toBe($before);

    // A separate external refund still removes backing, including during recovery.
    $charge['refunds']['data'][]=['id'=>'re_external','charge'=>$payment->charge_id,'currency'=>'qar','amount'=>1000,'status'=>'succeeded'];
    $charge['amount_refunded']=1000;
    $ledger->reconcile($payment,$charge);
    expect($statement()['available_minor'])->toBe(2000);
    $charge['amount_refunded']=8000;
    $charge['refunds']['data'][0]['status']='succeeded';
    $payment->forceFill(['processor_adjustment'=>['loss_minor'=>8000,'external_refunded_minor'=>8000]])->saveQuietly();
    $bank->refresh($this->admin,$request->id);
    $bank->refresh($this->admin,$request->id);
    expect($payment->fresh()->processor_adjustment['loss_minor'])->toBe(1000)
        ->and($statement()['available_minor'])->toBe(2000)
        ->and($statement()['refund_pending_minor'])->toBe(0)->and($statement()['debt_minor'])->toBe(0)
        ->and($this->ledger->balances($wallet)['available_minor'])->toBe(-633);
});

it('reverses the same sale once and posts the fee choice to the correct wallets', function ($source, $payer) {
    [$payment,$charge,$wallet]=$source==='membership'?auditMember($this):auditReceipt($this);
    walletStripePayoutEvidence($wallet);
    $gateway=Mockery::mock(StripeRefundGateway::class);
    $gateway->shouldReceive('charge')->andReturn($charge);
    $gateway->shouldNotReceive('create');
    app()->instance(StripeRefundGateway::class,$gateway);
    $service=app(PaymentRefundService::class);
    $before=(int)$wallet->entries()->sum('amount_minor');
    $preview=$service->preview($this->admin,$payment->id);
    $expected=$payer==='provider'?4200:3567;
    expect($preview['fee_options'][$payer]['provider_debit_minor'])->toBe($expected);
    foreach ([1,2] as $attempt) {
        $service->refund($this->admin,$payment->id,$preview['fingerprint'],'requested_by_customer',
            $payer==='bookboll'?'provider':'bookboll','bookboll_credit',true,null,[],$payer);
        expect((int)$wallet->entries()->sum('amount_minor'))->toBe($before-$expected)
            ->and(app(\App\Services\BookbollWallet::class)->receipt($payment->fresh())['amount_minor'])->toBe($payer==='provider'?420:-213)
            ->and(\App\Models\CustomerBookingCredit::where('payment_id',$payment->id)->sole()->native_amount_minor)->toBe(10000);
    }
})->with([['booking','provider'],['membership','provider'],['booking','bookboll'],['membership','bookboll']]);

it('recovers a post-payout provider refund once even if an admin returns the credit to the card',function(string $source,bool $returnToCard) {
    [$payment,$charge,$wallet]=$source==='membership'?auditMember($this):auditReceipt($this);
    walletStripePayoutEvidence($wallet);
    $account=app(BookbollTreasury::class)->account('recorded');
    $this->ledger->entry($wallet,'qa-refund-already-paid','payout',-3567,now(),['stripe_settlement_required'=>false]);
    expect($this->ledger->balances($wallet)['available_minor'])->toBe(0);
    $gateway=Mockery::mock(StripeRefundGateway::class);
    $gateway->shouldReceive('charge')->andReturn($charge);
    if ($returnToCard) {
        $gateway->shouldReceive('create')->once()->andReturn(['id'=>'re_debt','charge'=>$payment->charge_id,
            'amount'=>10000,'currency'=>'qar','status'=>'succeeded']);
    } else {
        $gateway->shouldNotReceive('create');
    }
    app()->instance(StripeRefundGateway::class,$gateway);
    $service=app(PaymentRefundService::class);
    $preview=$service->preview($this->admin,$payment->id);
    if ($returnToCard) {
        try {
            $service->refund($this->owner,$payment->id,$preview['fingerprint'],'requested_by_customer','provider','online',true);
            $this->fail('Provider submitted a direct bank refund.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            expect($e->getStatusCode())->toBe(403);
        }
        expect($payment->fresh()->status)->toBe('paid')->and($payment->fresh()->payment_refund_id)->toBeNull()
            ->and($this->ledger->balances($wallet)['owed_minor'])->toBe(0)
            ->and(\App\Models\CustomerBookingCredit::where('payment_id',$payment->id)->exists())->toBeFalse();
    }
    $result=$service->refund($this->admin,$payment->id,$preview['fingerprint'],'requested_by_customer','provider','bookboll_credit',true,null,[],'provider');
    expect($result['status'])->toBe('succeeded')
        ->and($this->ledger->balances($wallet)['available_minor'])->toBe(-4200)
        ->and($this->ledger->balances($wallet)['owed_minor'])->toBe(4200);
    $count=$wallet->entries()->count();
    $service->refund($this->admin,$payment->id,$preview['fingerprint'],'requested_by_customer','provider','bookboll_credit',true,null,[],'provider');
    expect($wallet->entries()->count())->toBe($count);
    expect(app(\App\Services\CustomerBookingCredit::class)->statement($this->owner)['balances'][0]['available_minor'])->toBe(10000);
    if ($returnToCard) {
        $credit=\App\Models\CustomerBookingCredit::where('payment_id',$payment->id)->sole();
        $bank=app(\App\Services\CustomerCreditBankRefunds::class)->issue($this->admin,$credit->id,10000,(string)Str::uuid(),'Return unused credit');
        expect($bank->status)->toBe('succeeded')->and($wallet->entries()->count())->toBe($count)
            ->and($this->ledger->balances($wallet)['owed_minor'])->toBe(4200);
    }
    $wallet->update(['auto_payout'=>true,'bank_details'=>['country'=>'AU','account'=>'12345678']]);
    $clock=CarbonImmutable::parse('2027-01-01 08:00:00','UTC');
    expect($this->ledger->requestMonthEnd($wallet,$clock))->toBeNull();
    [$next]=auditReceipt($this,'AUD');
    // A new payment must clear before it can cover the debt or fund a payout.
    expect($this->ledger->balances($wallet)['available_minor'])->toBe(-4200);
    walletStripePayoutEvidence($wallet);
    expect($this->ledger->balances($wallet)['available_minor'])->toBe(4500)
        ->and($this->ledger->balances($wallet)['owed_minor'])->toBe(0);
    $collector=app(\App\Services\SystemFeeCollections::class);
    expect($collector->collect($this->business->id))->toBe(4200);
    expect($collector->collect($this->business->id))->toBe(0);
    expect((int)$account->entries()->where('type','system_fee_collection')->sum('amount_minor'))->toBe(4200);
    expect($this->ledger->requestMonthEnd($wallet,$clock)->amount_minor)->toBe(4500)
        ->and($this->ledger->balances($wallet)['available_minor'])->toBe(0);
})->with([['booking',true],['membership',true],['booking',false],['membership',false]]);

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

it('reserves the membership credit before sending Stripe a refund and keeps unknown outcomes reserved', function () {
    [$p,$charge,$wallet]=auditMember($this);walletStripePayoutEvidence($wallet);
    $gateway=Mockery::mock(StripeRefundGateway::class);
    $gateway->shouldReceive('charge')->andReturn($charge);
    $during=null;
    $gateway->shouldReceive('create')->once()->andReturnUsing(function () use ($wallet,&$during) {
        $during=[$this->ledger->balances($wallet)['available_minor'],\App\Models\CustomerCreditBankRefund::sole()->status];
        throw new RuntimeException('Simulated Stripe timeout');
    });
    app()->instance(StripeRefundGateway::class,$gateway);
    $service=app(PaymentRefundService::class);$preview=$service->preview($this->admin,$p->id);
    $result=$service->refund($this->admin,$p->id,$preview['fingerprint'],'requested_by_customer','provider');
    expect($result['status'])->toBe('succeeded');
    $credit=\App\Models\CustomerBookingCredit::where('payment_id',$p->id)->sole();
    $bank=app(\App\Services\CustomerCreditBankRefunds::class)->issue($this->admin,$credit->id,10000,(string)Str::uuid(),'Membership refund');
    expect($during)->toBe([-633,'submitting'])->and($bank->status)->toBe('unknown')
        ->and(\App\Services\CustomerCreditBankRefunds::reserved($credit,true))->toBe(10000)
        ->and($this->ledger->balances($wallet)['available_minor'])->toBe(-633);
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
    expect(\App\Services\BookbollTreasury::reservations()['pending_refund_minor'])->toBe(1050);
    $charge['refunds']['data'][0]['status']='failed';$processor->reconcile($charge);
    expect(\App\Services\BookbollTreasury::reservations()['pending_refund_minor'])->toBe(0);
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
    expect(BusinessWalletDebt::count())->toBe(0);
    $receipt->refresh()->update(['platform_fee_minor'=>400,'platform_fee_rate'=>4]);
    $legacyDebt=BusinessWalletDebt::create(['business_id'=>$this->business->id,'event_key'=>'member-offline:'.$receipt->id,
        'type'=>'membership_fee','currency'=>$member->currency,'amount_minor'=>400]);
    app(\App\Services\SettlementWalletLedger::class)->postKnownDebt($legacyDebt);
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
it('collects assessed fees from Stripe-cleared provider funds without requiring a second Wise match',function () {
    [$p,$charge,$wallet]=auditReceipt($this,'AUD');walletStripePayoutEvidence($wallet);
    $debt=auditFee($this);
    $account=app(BookbollTreasury::class)->account('recorded');
    expect(app(\App\Services\SystemFeeCollections::class)->collect($this->business->id))->toBe(400);
    expect($account->entries()->where('type','system_fee_collection')->sum('amount_minor'))->toBe('400');
    expect($account->cashEntries()->count())->toBe(0);
    expect($debt->fresh()->conversion['rate_source'])->toBe('same_currency');
});

it('replays membership receipt reversals without changing dates or invalidating unchanged reports', function () {
    [$payment] = auditMember($this);
    $receipt = ProviderMember::sole()->payments()->where('method', 'stripe')->sole();
    $original = $receipt->only(['amount','paid_on','created_at','platform_fee_minor']);
    $service = app(\App\Services\MembershipReceiptReconciliation::class);

    foreach ([0,2500,10000,0] as $loss) {
        $this->travel(1)->minutes();
        $payment->forceFill(['processor_adjustment'=>['loss_minor'=>$loss],
            'status'=>$loss === 10000 ? 'refunded' : 'paid'])->saveQuietly();
        $before = $receipt->fresh();
        $version = \App\Support\PaymentReportCache::version();
        DB::transaction(fn () => $service->sync($payment->fresh()));
        $receipt->refresh();
        expect((float)$receipt->reversed_amount)->toBe($loss/100.0)
            ->and($receipt->only(array_keys($original)))->toEqual($original);
        if ((float)$before->reversed_amount === $loss/100.0) {
            expect(\App\Support\PaymentReportCache::version())->toBe($version)
                ->and($receipt->updated_at->toDateTimeString())->toBe($before->updated_at->toDateTimeString());
        } else {
            expect(\App\Support\PaymentReportCache::version())->not->toBe($version);
        }

        $version = \App\Support\PaymentReportCache::version();
        $updatedAt = $receipt->updated_at->toDateTimeString();
        $this->travel(5)->minutes();
        DB::transaction(fn () => $service->sync($payment->fresh()));
        expect(\App\Support\PaymentReportCache::version())->toBe($version)
            ->and($receipt->fresh()->updated_at->toDateTimeString())->toBe($updatedAt)
            ->and((float)$receipt->fresh()->reversed_amount)->toBe($loss/100.0);
    }
});

it('preserves system fee collection dates and cache versions on replay while collecting new funds once', function () {
    [$payment,,$wallet] = auditReceipt($this,'AUD');
    walletStripePayoutEvidence($wallet);
    $debt = auditFee($this,10000);
    $account = app(BookbollTreasury::class)->account('recorded');
    $collector = app(\App\Services\SystemFeeCollections::class);
    $version = \App\Support\PaymentReportCache::version();
    expect($collector->collect($this->business->id))->toBe(8700)
        ->and(\App\Support\PaymentReportCache::version())->not->toBe($version)
        ->and($debt->fresh()->conversion['collected_minor'])->toBe(8700);
    $fee = Payment::findOrFail($debt->charge_record_id);
    expect($fee->status)->toBe('unpaid')->and($fee->paid_at)->toBeNull();

    $version = \App\Support\PaymentReportCache::version();
    $updatedAt = $fee->updated_at->toDateTimeString();
    $this->travel(2)->minutes();
    expect($collector->collect($this->business->id))->toBe(0)
        ->and(\App\Support\PaymentReportCache::version())->toBe($version)
        ->and($fee->fresh()->updated_at->toDateTimeString())->toBe($updatedAt);

    [$second] = auditReceipt($this,'AUD');
    walletStripePayoutEvidence($wallet, now(), [$second->id]);
    $version = \App\Support\PaymentReportCache::version();
    expect($collector->collect($this->business->id))->toBe(1300)
        ->and(\App\Support\PaymentReportCache::version())->not->toBe($version)
        ->and($debt->fresh()->conversion['collected_minor'])->toBe(10000);
    $fee->refresh();
    $paidAt = $fee->paid_at->toDateTimeString();
    $updatedAt = $fee->updated_at->toDateTimeString();
    $collectedAt = $debt->fresh()->conversion['collected_at'];
    expect($fee->status)->toBe('paid')->and($paidAt)->toBe(now()->toDateTimeString());

    $version = \App\Support\PaymentReportCache::version();
    $this->travel(1)->days();
    expect($collector->collect($this->business->id))->toBe(0)
        ->and(\App\Support\PaymentReportCache::version())->toBe($version)
        ->and($fee->fresh()->paid_at->toDateTimeString())->toBe($paidAt)
        ->and($fee->fresh()->updated_at->toDateTimeString())->toBe($updatedAt)
        ->and($debt->fresh()->conversion['collected_at'])->toBe($collectedAt)
        ->and((int)$account->entries()->where('type','system_fee_collection')->sum('amount_minor'))->toBe(10000)
        ->and($account->entries()->where('type','system_fee_collection')->count())->toBe(2);

    // A missing display date can use the recorded collection evidence, never the replay time.
    $fee->forceFill(['paid_at'=>null])->saveQuietly();
    $version = \App\Support\PaymentReportCache::version();
    expect($collector->collect($this->business->id))->toBe(0)
        ->and($fee->fresh()->paid_at->toDateTimeString())->toBe($paidAt)
        ->and(\App\Support\PaymentReportCache::version())->not->toBe($version);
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

function auditDisputeCost(array $charge,string $status='needs_response',int $fee=2500): array {
    return ['id'=>'dp_actualfee','charge'=>$charge['id'],'currency'=>$charge['currency'],'amount'=>$charge['amount'],'status'=>$status,
        'balance_transactions'=>[['id'=>'txn_disputecost','source'=>'dp_actualfee','currency'=>'aud','amount'=>-4200,'fee'=>$fee,'net'=>-4200-$fee]]];
}
it('charges actual membership dispute fees to the provider and returns only fees Stripe returns', function () {
    [$p,$charge,$wallet]=auditMember($this);walletStripePayoutEvidence($wallet);
    $service=app(\App\Services\BusinessWalletProcessor::class);
    $d=auditDisputeCost($charge);$service->reconcile($charge,$d);$service->reconcile($charge,$d);
    expect($this->ledger->balances($wallet)['available_minor'])->toBe(-2713);
    expect($wallet->entries()->where('type','dispute_fee')->count())->toBe(1);
    $d['status']='won';$service->reconcile($charge,$d);
    expect($this->ledger->balances($wallet)['available_minor'])->toBe(-2713);
    $d['balance_transactions'][]=['id'=>'txn_principal_return','source'=>$d['id'],'currency'=>'aud','amount'=>4200,'fee'=>0,'net'=>4200];
    $service->reconcile($charge,$d);
    expect($this->ledger->balances($wallet)['available_minor'])->toBe(1067);
    expect(\App\Services\StripeDisputeFees::total($p->fresh()))->toBe(2500);
    $d['balance_transactions'][]=['id'=>'txn_fee_return','source'=>$d['id'],'currency'=>'aud','amount'=>0,'fee'=>-2500,'net'=>2500];
    $service->reconcile($charge,$d);$service->reconcile($charge,$d);
    expect($this->ledger->balances($wallet)['available_minor'])->toBe(3567);
    expect($wallet->entries()->where('type','dispute_fee')->count())->toBe(2);
    expect(\App\Services\StripeDisputeFees::total($p->fresh()))->toBe(0);
});
it('keeps Bookboll-paid dispute fees out of provider funds and reserves company funds instead', function () {
    [$p,$charge,$wallet]=auditMember($this);
    $c=$p->fresh()->processing_cost;$c['payer']='bookboll';$p->forceFill(['processing_cost'=>$c])->saveQuietly();
    $before=(int)$wallet->entries()->sum('amount_minor');
    $service=app(\App\Services\StripeDisputeFees::class);$d=auditDisputeCost($charge);
    $service->reconcile($charge,$d);$service->reconcile($charge,$d);
    expect((int)$wallet->entries()->sum('amount_minor'))->toBe($before);
    $treasury=app(BookbollTreasury::class);$a=$treasury->account('recorded');
    expect($treasury->balances($a)['cash_minor'])->toBe(-2500);
    $d['status']='won';$d['balance_transactions'][0]['fee']=0;$d['balance_transactions'][0]['net']=-4200;
    $service->reconcile($charge,$d);$service->reconcile($charge,$d);
    expect($treasury->balances($a)['cash_minor'])->toBe(0);
    expect($a->entries()->where('type','stripe_dispute_fee')->count())->toBe(2);
});
it('preserves dispute fees when original settlement refreshes and includes them once in fee reporting', function () {
    [$p,$charge,$wallet]=auditMember($this);$d=auditDisputeCost($charge);
    app(\App\Services\StripeDisputeFees::class)->reconcile($charge,$d);
    app(MembershipCollections::class)->settle(MembershipCollection::sole(),['id'=>'pi_auditmember','status'=>'succeeded','latest_charge'=>$charge]);
    $p->refresh();expect(\App\Services\StripeDisputeFees::total($p))->toBe(2500);
    $raw=app(\App\Services\PaymentReportService::class)->raw($p->load('ownedAllocations'));
    $rows=\App\Support\PaymentReportRules::rows([$raw]);
    $costs=collect($rows)->pluck('processing_cost')->filter();
    expect($costs->sum('amount_minor'))->toBe($p->processing_cost['amount_minor']+\App\Services\StripeDisputeFees::total($p,'original_amount_minor'));
    $e=app(\App\Services\StripeFeeEvidence::class)->data($this->admin,$p,true);
    expect($e['dispute_fee_minor'])->toBe(2500);
    expect(view('pdfs.stripe-processing-cost',['data'=>$e])->render())->toContain('Additional Stripe dispute fees');
    $this->actingAs($this->admin)->get('/api/admin/payments/'.$p->id.'/processing-cost?scope=checkout&download=1&format=pdf')
        ->assertOk()->assertDownload('bookboll-fee-statement-'.$p->id.'.pdf');
});
it('rejects mismatched dispute currency without changing either ledger', function () {
    [$p,$charge,$wallet]=auditMember($this);$d=auditDisputeCost($charge);$d['balance_transactions'][0]['currency']='usd';
    expect(fn()=>app(\App\Services\StripeDisputeFees::class)->reconcile($charge,$d))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
    expect($wallet->entries()->where('type','dispute_fee')->count())->toBe(0);
    expect($p->fresh()->dispute_costs)->toBeNull();
});

it('conserves an odd dispute fee across receipts with different fee payers', function () {
    [$p,$charge,$wallet]=auditMember($this);
    $original=$p->processing_cost;
    $p->forceFill(['amount'=>33.33])->saveQuietly();
    $second=$p->replicate();$second->amount=66.67;$second->payment_id='SECOND-COST';
    $cost=$original;$cost['payer']='bookboll';$second->processing_cost=$cost;$second->saveQuietly();
    $d=auditDisputeCost($charge,'needs_response',2501);
    $s=app(\App\Services\StripeDisputeFees::class);$s->reconcile($charge,$d);$s->reconcile($charge,$d);
    $one=\App\Services\StripeDisputeFees::total($p->fresh());$two=\App\Services\StripeDisputeFees::total($second->fresh());
    expect($one)->toBe(833);expect($two)->toBe(1668);expect($one+$two)->toBe(2501);
    expect(\App\Services\StripeDisputeFees::total($p->fresh(),'original_amount_minor')+\App\Services\StripeDisputeFees::total($second->fresh(),'original_amount_minor'))->toBe(5955);
    expect(-(int)$wallet->entries()->where('type','dispute_fee')->sum('amount_minor'))->toBe(833);
    $a=app(BookbollTreasury::class)->account('recorded');
    expect(-(int)$a->entries()->where('type','stripe_dispute_fee')->sum('amount_minor'))->toBe(1668);
});
it('keeps a dispute fee without complete fresh evidence and still reserves disputed principal', function () {
    [$p,$charge,$wallet]=auditMember($this);$d=auditDisputeCost($charge);
    $s=app(\App\Services\BusinessWalletProcessor::class);$s->reconcile($charge,$d);
    unset($d['balance_transactions']);$s->reconcile($charge,$d);
    expect(\App\Services\StripeDisputeFees::total($p->fresh()))->toBe(2500);
    expect((int)$wallet->entries()->sum('amount_minor'))->toBe(-2713);
});
it('reserves disputed principal even if its separate fee evidence is invalid', function () {
    [$p,$charge,$wallet]=auditMember($this);$d=auditDisputeCost($charge);
    $d['balance_transactions'][0]['currency']='usd';
    expect(fn()=>app(\App\Services\BusinessWalletProcessor::class)->reconcile($charge,$d))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
    expect((int)$wallet->entries()->sum('amount_minor'))->toBe(-213);
    expect($p->fresh()->processor_adjustment['loss_minor'])->toBe(10000);
});

it('uses the original deposit fee payer when processing a Stripe dispute webhook', function () {
    BusinessWallet::create(['business_id'=>$this->business->id,'currency'=>'AUD']);
    [$p,$charge,$wallet]=auditReceipt($this,'QAR','deposit');
    expect($p->fresh()->processing_cost['payer'])->toBe('bookboll');
    $before=(int)$wallet->entries()->sum('amount_minor');
    $d=auditDisputeCost($charge);$gateway=Mockery::mock(StripeRefundGateway::class);
    $gateway->shouldReceive('charge')->andReturn($charge);$gateway->shouldReceive('dispute')->andReturn($d);
    app()->instance(StripeRefundGateway::class,$gateway);
    app(StripeService::class)->handleWebhookEvent(\Stripe\Event::constructFrom(['id'=>'evt_deposit_dispute','type'=>'charge.dispute.created','data'=>['object'=>$d]]));
    expect($wallet->entries()->where('type','dispute_fee')->count())->toBe(0);
    expect((int)app(BookbollTreasury::class)->account('recorded')->entries()->where('type','stripe_dispute_fee')->sum('amount_minor'))->toBe(-2500);
});
it('posts legacy wallet dispute costs in the wallet currency instead of settlement units', function () {
    config(['business_wallet.settlement_currency'=>false]);
    [$p,$charge,$wallet]=auditReceipt($this);
    expect($wallet->currency)->toBe('QAR');
    $d=auditDisputeCost($charge);app(\App\Services\StripeDisputeFees::class)->reconcile($charge,$d);
    expect((int)$wallet->entries()->where('type','dispute_fee')->sum('amount_minor'))->toBe(-5952);
});

it('polls Bookboll-paid receipts even when no provider wallet entry exists', function () {
    BusinessWallet::create(['business_id'=>$this->business->id,'currency'=>'AUD']);
    [$p,$charge,$wallet]=auditReceipt($this,'QAR','deposit');
    expect($wallet->entries()->count())->toBe(0);
    $charge['disputed']=true;$d=auditDisputeCost($charge);
    $gateway=Mockery::mock(\App\Services\StripeWalletGateway::class);
    $gateway->shouldReceive('charge')->once()->with($charge['id'])->andReturn($charge);
    $gateway->shouldReceive('dispute')->once()->andReturn($d);
    $gateway->shouldReceive('payouts')->once()->andReturn([]);
    app()->instance(\App\Services\StripeWalletGateway::class,$gateway);
    DB::table('stripe_wallet_charges')->where('charge_id',$charge['id'])->update(['next_check_at'=>now()->subMinute()]);
    $result=app(\App\Services\StripeWalletAvailability::class)->reconcile();
    expect($result['charges'])->toBe(1);
    expect((int)app(BookbollTreasury::class)->account('recorded')->entries()->where('type','stripe_dispute_fee')->sum('amount_minor'))->toBe(-2500);
});

it('refunds a won membership dispute only after eligibility and return of the principal are verified', function () {
    [$p,$charge,$wallet]=auditMember($this);walletStripePayoutEvidence($wallet);
    $d=auditDisputeCost($charge,'won');$d['is_charge_refundable']=true;
    app(\App\Services\BusinessWalletProcessor::class)->reconcile($charge,$d);$charge['disputed']=true;
    $g=Mockery::mock(StripeRefundGateway::class);
    $g->shouldReceive('charge')->andReturn($charge);
    $g->shouldReceive('dispute')->with($d['id'],null)->times(4)->andReturnUsing(function () use (&$d) { return $d; });
    $g->shouldNotReceive('create');
    app()->instance(StripeRefundGateway::class,$g);$r=app(PaymentRefundService::class);
    $preview=$r->preview($this->admin,$p->id);
    expect($preview['credit_refund']['available'])->toBeFalse();
    expect(fn()=>$r->refund($this->admin,$p->id,$preview['fingerprint'],'requested_by_customer','provider'))
        ->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
    expect($p->fresh()->payment_refund_id)->toBeNull();
    $d['balance_transactions'][]=['id'=>'txn_principal_return','source'=>$d['id'],'currency'=>'aud','amount'=>4200,'fee'=>0,'net'=>4200];
    app(\App\Services\BusinessWalletProcessor::class)->reconcile($charge,$d);
    $preview=$r->preview($this->admin,$p->id);
    expect($preview['credit_refund']['available'])->toBeTrue();
    expect($r->refund($this->admin,$p->id,$preview['fingerprint'],'requested_by_customer','provider')['status'])->toBe('succeeded');
    expect($this->ledger->balances($wallet)['available_minor'])->toBe(-3133)
        ->and(\App\Models\CustomerBookingCredit::where('payment_id',$p->id)->sole()->native_amount_minor)->toBe(10000);
});
it('blocks refunds when current Stripe dispute evidence is not explicitly eligible', function ($status,$refundable,$matches) {
    [$p,$charge,$wallet]=auditMember($this);
    $d=auditDisputeCost($charge,'won');app(\App\Services\BusinessWalletProcessor::class)->reconcile($charge,$d);
    $charge['disputed']=true;$d['status']=$status;$d['is_charge_refundable']=$refundable;
    if(!$matches)$d['charge']='ch_another_charge';
    $g=Mockery::mock(StripeRefundGateway::class);$g->shouldReceive('charge')->andReturn($charge);
    $g->shouldReceive('dispute')->once()->andReturn($d);$g->shouldNotReceive('create');
    app()->instance(StripeRefundGateway::class,$g);
    expect(fn()=>app(PaymentRefundService::class)->preview($this->admin,$p->id))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
})->with([['needs_response',true,true],['under_review',true,true],['lost',true,true],['won',false,true],['won',true,false]]);
