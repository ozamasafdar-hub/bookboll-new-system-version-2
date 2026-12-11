<?php

use App\Models\{User,Business,Venue,Listing,Booking,Payment,CustomerBookingCredit as Credit,CustomerBookingCreditUse as CreditUse};
use App\Services\{CustomerBookingCredit,CustomerCreditQuote,BusinessWalletLedger,BookbollTreasury,BookbollWallet};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB,Notification};
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);
beforeEach(function(){
    config(['app.key'=>'base64:'.base64_encode(str_repeat('q',32))]);
    $this->withoutMiddleware(\App\Http\Middleware\RequirePaymentRelease::class);
    config(['preview.enabled'=>false,'preview.workspace'=>false,'business_wallet.enabled'=>true,'business_wallet.settlement_currency'=>true]);
    Notification::fake();$this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-07 12:00:00','UTC'));
    foreach(['customer','provider_admin','super_admin']as$role)Role::findOrCreate($role,'web');
    $this->customer=User::factory()->create(['status'=>'active']);$this->customer->assignRole('customer');
    $this->owner=User::factory()->create(['status'=>'active']);$this->owner->assignRole('provider_admin');
    $this->admin=User::factory()->create(['status'=>'active']);$this->admin->assignRole('super_admin');
    $this->business=Business::create(['name'=>'Credit payout QA','username'=>'credit-'.uniqid(),'owner_id'=>$this->owner->id,'status'=>'active']);
    $venue=Venue::forceCreate(['name'=>'Credit test venue','status'=>'active','business_id'=>$this->business->id,'owner_user_id'=>$this->owner->id,'operator_type'=>'provider','currency_override'=>'QAR']);
    $listing=Listing::create(['name'=>'Credit test court','venue_id'=>$venue->id,'status'=>'active','base_price'=>40,'capacity'=>10,'slot_duration'=>60,'payment_options'=>[]]);
    $context=['wallet_version'=>2,'operator'=>'provider','business_id'=>$this->business->id,'channel'=>'marketplace','total_minor'=>4000,'net_fee_minor'=>400,'currency'=>'QAR'];
    $this->booking=Booking::create(['user_id'=>$this->customer->id,'venue_id'=>$venue->id,'listing_id'=>$listing->id,'date'=>'2027-02-01','start_time'=>'17:00','end_time'=>'18:00','subtotal'=>40,'total_price'=>40,'currency'=>'QAR','status'=>'pending','origin'=>'bookboll_web','financial_context'=>$context,'payment_method'=>'online_payment']);
    $this->booking->forceFill(['financial_context'=>$context])->saveQuietly();
    Payment::create(['payment_id'=>'CREDIT-BOOKING-QA','booking_id'=>$this->booking->id,'user_id'=>$this->customer->id,'amount'=>40,'currency'=>'QAR','status'=>'pending','method'=>'online','type'=>'full','financial_context'=>$context]);
    $this->account=app(BookbollTreasury::class)->account('recorded');
    $this->source=Payment::withoutEvents(fn()=>Payment::forceCreate(['user_id'=>$this->customer->id,'payment_id'=>'CREDIT-SOURCE','source_type'=>'event_join','method'=>'online','type'=>'full','status'=>'paid','amount'=>100,'currency'=>'QAR','paid_at'=>now(),'charge_id'=>'ch_credit_payout',
        'financial_context'=>['operator'=>'event_host','host_credit_minor'=>8000,'net_fee_minor'=>2000,'platform_fee_minor'=>2000,'processing_fee_policy'=>\App\Services\StripeProcessingFees::POLICY],
        'processing_cost'=>['status'=>'confirmed','payer'=>'bookboll','settlement_currency'=>'AUD','settlement_payment_minor'=>4000,'settlement_bookboll_fee_minor'=>800,'settlement_fee_minor'=>150,'balance_transaction_id'=>'txn_credit_payout']]));
    DB::table('stripe_wallet_charges')->insert(['charge_id'=>'ch_credit_payout','balance_transaction_id'=>'txn_credit_payout','currency'=>'AUD','status'=>'available','available_on'=>now()->subDay()]);
    DB::table('stripe_wallet_payouts')->insert(['payout_id'=>'po_credit_payout','currency'=>'AUD','status'=>'paid','automatic'=>true,'reconciliation_status'=>'completed','payout_created_at'=>now()->subDay(),'arrival_at'=>now(),'paid_at'=>now(),'checked_at'=>now(),'transactions_synced_at'=>now()]);
    DB::table('stripe_wallet_payout_items')->insert(['payout_id'=>'po_credit_payout','charge_id'=>'ch_credit_payout','balance_transaction_id'=>'txn_credit_payout','currency'=>'AUD']);
    DB::table('bookboll_wise_deposits')->insert(['account_id'=>$this->account->id,'wise_reference'=>'wise_credit_payout','stripe_payout'=>'po_credit_payout','wise_balance'=>'qa','received_minor'=>3850,'company_minor'=>650,'received_at'=>now()]);
    $this->credit=Credit::create(['user_id'=>$this->customer->id,'payment_id'=>$this->source->id,'game_id'=>999999,'request_id'=>999999,'currency'=>'AUD','amount_minor'=>3200,'native_currency'=>'QAR','native_amount_minor'=>8000,'available_at'=>now()->subHour()]);
    $this->service=app(CustomerBookingCredit::class);
    $this->wallet=app(BusinessWalletLedger::class)->wallet($this->business->id,'AUD');
});

function nativeCreditRate($t, int $aud): void {
    Payment::withoutEvents(fn()=>Payment::forceCreate(['user_id'=>$t->customer->id,'payment_id'=>'RATE-'.uniqid(),'source_type'=>'rate_reference','method'=>'online','type'=>'full','status'=>'paid','amount'=>100,'currency'=>'QAR','paid_at'=>now()->addSecond(),'charge_id'=>'ch_rate_'.uniqid(),
        'processing_cost'=>['status'=>'confirmed','settlement_currency'=>'AUD','settlement_payment_minor'=>$aud,'balance_transaction_id'=>'txn_reference']]));
    $t->travel(2)->seconds();
}
function nativeCreditSpend($t): void {
    $q=app(CustomerCreditQuote::class)->create($t->customer,'QAR',4000);
    DB::transaction(fn()=>$t->service->reserve($t->customer,[$t->booking->id],$q['id']));
    DB::transaction(fn()=>$t->service->consumeBookings([$t->booking->id]));
}
function nativeCreditWithdrawCompanyCash($t): void {
    $transfer=$t->account->transfers()->create(['request_key'=>(string)\Illuminate\Support\Str::uuid(),'quote_id'=>'qa-native-credit-pool','status'=>'sent','debit_minor'=>3850,'target_minor'=>3850,'target_currency'=>'AUD','fee_minor'=>0,'expires_at'=>now()->addHour(),'bank_snapshot'=>[],'quote'=>[],'created_by'=>$t->admin->id]);
    $t->account->entries()->create(['event_key'=>'qa-company-withdrawal','type'=>'bank_transfer','transfer_id'=>$transfer->id,'amount_minor'=>-3850,'description'=>'QA cleared cash withdrawal']);
    expect(app(BookbollWallet::class)->balances($t->account)['available_minor'])->toBe(0);
}

it('keeps QAR face value and debits Bookboll FX while paying the new provider correctly',function(){
    nativeCreditRate($this,4200);nativeCreditSpend($this);
    $use=CreditUse::first();
    expect($use)->native_amount_minor->toBe(4000)->amount_minor->toBe(1600)->settlement_minor->toBe(1680)->settlement_fee_minor->toBe(168);
    expect($this->service->statement($this->customer)['balances'][0])->toMatchArray(['currency'=>'QAR','available_minor'=>4000]);
    expect(app(BusinessWalletLedger::class)->balances($this->wallet))->toMatchArray(['available_minor'=>0,'under_process_minor'=>1512,'owed_minor'=>0]);
    // AUD 38.50 cleared cash is split between Bookboll (including unused
    // customer-credit backing) and the provider's seven-day held share.
    expect(app(BookbollWallet::class)->balances($this->account)['available_minor'])->toBe(3850-1512);
    expect((int)\App\Models\BookbollTreasuryEntry::where('type','booking_credit_fx')->sum('amount_minor'))->toBe(-80);
    nativeCreditRate($this,4500);
    DB::transaction(fn()=>$this->service->cancelBooking($this->booking,true));
    DB::transaction(fn()=>$this->service->cancelBooking($this->booking,true));
    expect($this->credit->uses()->first()->state)->toBe('returned');
    expect($this->service->statement($this->customer)['balances'][0]['available_minor'])->toBe(8000);
    expect(app(BusinessWalletLedger::class)->balances($this->wallet)['available_minor'])->toBe(0);
    expect(app(BookbollWallet::class)->balances($this->account)['available_minor'])->toBe(3850);
    expect(app(BusinessWalletLedger::class)->balances($this->wallet)['under_process_minor'])->toBe(0);
    expect(\App\Models\BusinessWalletDebt::count())->toBe(0);
});

it('credits the FX gain to Bookboll and reverses it exactly on refund',function(){
    nativeCreditRate($this,3800);nativeCreditSpend($this);
    expect(app(BusinessWalletLedger::class)->balances($this->wallet))->toMatchArray(['available_minor'=>0,'under_process_minor'=>1368]);
    expect(app(BookbollWallet::class)->balances($this->account)['available_minor'])->toBe(3850-1368);
    expect((int)\App\Models\BookbollTreasuryEntry::where('type','booking_credit_fx')->sum('amount_minor'))->toBe(80);
    DB::transaction(fn()=>$this->service->cancelBooking($this->booking,true));
    expect(app(BookbollWallet::class)->balances($this->account)['available_minor'])->toBe(3850);
});

it('does not allow cross-currency use and keeps other balances separate',function(){
    expect(fn()=>app(CustomerCreditQuote::class)->create($this->customer,'AUD',1000))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
    expect(CreditUse::count())->toBe(0);
    expect($this->service->statement($this->customer)['balances'][0]['available_minor'])->toBe(8000);
});

it('reserves the FX top-up against Bookboll withdrawals before confirmation',function(){
    nativeCreditRate($this,4200);$q=app(CustomerCreditQuote::class)->create($this->customer,'QAR',4000);
    DB::transaction(fn()=>$this->service->reserve($this->customer,[$this->booking->id],$q['id']));
    expect(app(BookbollWallet::class)->balances($this->account))->toMatchArray(['available_minor'=>3850-1600-80,'credit_fx_reserved_minor'=>80]);
    DB::transaction(fn()=>$this->service->cancelBooking($this->booking,false));
    expect(app(BookbollWallet::class)->balances($this->account))->toMatchArray(['available_minor'=>3850,'credit_fx_reserved_minor'=>0]);
});

it('rejects an unfunded legacy FX shortfall atomically without using provider money',function(){
    nativeCreditRate($this,8000);
    // The original event lot has no guarantee policy. Withdraw its cleared
    // backing first so the FX shortfall is genuinely unfunded.
    nativeCreditWithdrawCompanyCash($this);
    $q=app(CustomerCreditQuote::class)->create($this->customer,'QAR',4000);
    expect(fn()=>DB::transaction(fn()=>$this->service->reserve($this->customer,[$this->booking->id],$q['id'])))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
    expect(CreditUse::count())->toBe(0)->and(Payment::where('method','account_credit')->count())->toBe(0);
    expect($this->service->statement($this->customer)['balances'][0]['available_minor'])->toBe(8000);
});

it('makes credit-funded provider earnings eligible for month-end approval without another Stripe charge',function(){
    nativeCreditRate($this,4200);nativeCreditSpend($this);
    $this->wallet->update(['auto_payout'=>true,'bank_details'=>['country'=>'AU','account'=>'12345678']]);
    $ledger=app(BusinessWalletLedger::class);$clock=\Carbon\CarbonImmutable::parse('2027-01-01 08:00:00','UTC');
    expect($ledger->requestMonthEnd($this->wallet,$clock))->toBeNull();
    $this->travel(7)->days();$this->travel(-1)->seconds();
    expect($ledger->balances($this->wallet)['available_minor'])->toBe(0);
    $this->travel(1)->seconds();
    expect($ledger->balances($this->wallet))->toMatchArray(['available_minor'=>1512,'under_process_minor'=>0]);
    $this->travelTo($clock);
    $payout=$ledger->requestMonthEnd($this->wallet,$clock);
    expect($payout->amount_minor)->toBe(1512)->and($payout->fresh()->status)->toBe('pending');
    DB::transaction(fn()=>$this->service->cancelBooking($this->booking,true));
    expect(CreditUse::first()->state)->toBe('returned');
    expect($this->service->statement($this->customer)['balances'][0]['available_minor'])->toBe(8000);
    expect($ledger->balances($this->wallet))->toMatchArray(['available_minor'=>-1512,'owed_minor'=>0]);
    expect(\App\Models\BusinessWalletDebt::count())->toBe(0);
    expect(fn()=>$ledger->markPaid($payout,$this->admin->id,'Stale request',null))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class,'reduced the balance');
    $payout->update(['status'=>'cancelled']);$this->service->reconcileReturns();
    expect(CreditUse::first()->state)->toBe('returned')->and($this->service->statement($this->customer)['balances'][0]['available_minor'])->toBe(8000);
    expect($ledger->balances($this->wallet)['available_minor'])->toBe(0);
    expect(app(BookbollWallet::class)->balances($this->account)['available_minor'])->toBe(3850);
});

it('splits mixed credit and card once and releases the full native reservation on abandonment',function(){
    nativeCreditRate($this,4200);
    $p=Payment::where('booking_id',$this->booking->id)->first();$ctx=$p->financial_context;$ctx['total_minor']=10000;$ctx['net_fee_minor']=1000;
    $p->update(['amount'=>100,'financial_context'=>$ctx]);
    $q=app(CustomerCreditQuote::class)->create($this->customer,'QAR',10000);
    DB::transaction(fn()=>$this->service->reserve($this->customer,[$this->booking->id],$q['id']));
    expect($p->fresh()->amount)->toBe('20.00')->and($p->fresh()->financial_context['net_fee_minor'])->toBe(200);
    $tender=Payment::where('booking_id',$this->booking->id)->where('method','account_credit')->first();
    expect($tender->amount)->toBe('80.00')->and($tender->financial_context['net_fee_minor'])->toBe(800);
    expect(CreditUse::first()->tender_aud_minor)->toBe(3360)->and(CreditUse::first()->amount_minor)->toBe(3200);
    DB::transaction(fn()=>$this->service->cancelBooking($this->booking,false));
    expect($this->service->statement($this->customer)['balances'][0]['available_minor'])->toBe(8000)
        ->and(app(BookbollWallet::class)->balances($this->account)['credit_fx_reserved_minor'])->toBe(0);
});

it('routes all credit revenue to Bookboll for its own venue and returns it without duplicating cash',function(){
    nativeCreditRate($this,4200);
    $p=Payment::where('booking_id',$this->booking->id)->first();$ctx=$p->financial_context;$ctx['operator']='bookboll';
    $p->update(['financial_context'=>$ctx]);nativeCreditSpend($this);
    expect(app(BusinessWalletLedger::class)->balances($this->wallet)['available_minor'])->toBe(0)
        ->and(app(BookbollWallet::class)->balances($this->account)['available_minor'])->toBe(3850);
    DB::transaction(fn()=>$this->service->cancelBooking($this->booking,true));
    expect(app(BookbollWallet::class)->balances($this->account)['available_minor'])->toBe(3850)
        ->and($this->service->statement($this->customer)['balances'][0]['available_minor'])->toBe(8000);
});

it('advances native credit after a completed payout and recovers provider debt from future earnings',function(){
    nativeCreditRate($this,5500);nativeCreditSpend($this);
    $ledger=app(BusinessWalletLedger::class);
    expect(app(BookbollWallet::class)->balances($this->account)['available_minor'])->toBe(3850-1980);
    $this->wallet->update(['auto_payout'=>true,'bank_details'=>['country'=>'AU','account'=>'12345678']]);
    $this->travelTo(\Carbon\CarbonImmutable::parse('2027-01-01 08:00:00','UTC'));
    $payout=$ledger->requestMonthEnd($this->wallet);
    expect($payout->amount_minor)->toBe(1980);
    // Simulate a completed bank payout locally; no external transfer is made.
    $ledger->entry($this->wallet,'qa-provider-paid','payout',-1980,now(),['stripe_settlement_required'=>false]);
    $payout->update(['status'=>'paid']);
    DB::transaction(fn()=>$this->service->cancelBooking($this->booking,true));
    expect(CreditUse::first()->state)->toBe('returned')
        ->and(app(BookbollWallet::class)->balances($this->account)['available_minor'])->toBe(3850-1980)
        ->and($ledger->balances($this->wallet))->toMatchArray(['available_minor'=>-1980,'owed_minor'=>1980])
        ->and($this->service->statement($this->customer)['balances'][0]['available_minor'])->toBe(8000);
    expect((int)\App\Models\BusinessWalletDebt::sum('amount_minor'))->toBe(1980);
    $entries=$this->wallet->entries()->count();
    DB::transaction(fn()=>$this->service->cancelBooking($this->booking,true));
    $this->service->reconcileReturns();
    expect($this->wallet->entries()->count())->toBe($entries)->and(\App\Models\BusinessWalletDebt::count())->toBe(1);
    $ledger->entry($this->wallet,'qa-future-income','online_payment',2500,now()->addDay(),['stripe_settlement_required'=>false]);
    expect($ledger->balances($this->wallet)['owed_minor'])->toBe(1980);
    $this->travelTo(\Carbon\CarbonImmutable::parse('2027-02-01 08:00:00','UTC'));
    expect($ledger->balances($this->wallet))->toMatchArray(['available_minor'=>520,'owed_minor'=>0]);
    expect($ledger->requestMonthEnd($this->wallet)->amount_minor)->toBe(520);
});
