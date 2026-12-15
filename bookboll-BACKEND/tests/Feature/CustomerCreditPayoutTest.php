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
    $venue=Venue::forceCreate(['name'=>'Credit test venue','status'=>'active','business_id'=>$this->business->id,'owner_user_id'=>$this->owner->id,'operator_type'=>'provider','currency_override'=>'AUD']);
    $listing=Listing::create(['name'=>'Credit test court','venue_id'=>$venue->id,'status'=>'active','base_price'=>40,'capacity'=>10,'slot_duration'=>60,'payment_options'=>[]]);
    $context=['wallet_version'=>2,'operator'=>'provider','business_id'=>$this->business->id,'channel'=>'marketplace','total_minor'=>4000,'net_fee_minor'=>400,'currency'=>'AUD'];
    $this->booking=Booking::create(['user_id'=>$this->customer->id,'venue_id'=>$venue->id,'listing_id'=>$listing->id,'date'=>'2027-02-01','start_time'=>'17:00','end_time'=>'18:00','subtotal'=>40,'total_price'=>40,'currency'=>'AUD','status'=>'pending','origin'=>'bookboll_web','financial_context'=>$context,'payment_method'=>'online_payment']);
    $this->booking->forceFill(['financial_context'=>$context])->saveQuietly();
    Payment::create(['payment_id'=>'CREDIT-BOOKING-QA','booking_id'=>$this->booking->id,'user_id'=>$this->customer->id,'amount'=>40,'currency'=>'AUD','status'=>'pending','method'=>'online','type'=>'full','financial_context'=>$context]);
    $this->account=app(BookbollTreasury::class)->account('recorded');
    $this->source=Payment::withoutEvents(fn()=>Payment::forceCreate(['user_id'=>$this->customer->id,'payment_id'=>'CREDIT-SOURCE','source_type'=>'event_join','method'=>'online','type'=>'full','status'=>'paid','amount'=>100,'currency'=>'AUD','paid_at'=>now(),'charge_id'=>'ch_credit_payout',
        'financial_context'=>['operator'=>'event_host','host_credit_minor'=>8000,'net_fee_minor'=>2000,'platform_fee_minor'=>2000,'processing_fee_policy'=>\App\Services\StripeProcessingFees::POLICY],
        'processing_cost'=>['status'=>'confirmed','payer'=>'bookboll','settlement_currency'=>'AUD','settlement_payment_minor'=>10000,'settlement_bookboll_fee_minor'=>2000,'settlement_fee_minor'=>300,'balance_transaction_id'=>'txn_credit_payout']]));
    DB::table('stripe_wallet_charges')->insert(['charge_id'=>'ch_credit_payout','balance_transaction_id'=>'txn_credit_payout','currency'=>'AUD','status'=>'available','available_on'=>now()->subDay()]);
    DB::table('stripe_wallet_payouts')->insert(['payout_id'=>'po_credit_payout','currency'=>'AUD','status'=>'paid','automatic'=>true,'reconciliation_status'=>'completed','payout_created_at'=>now()->subDay(),'arrival_at'=>now(),'paid_at'=>now(),'checked_at'=>now(),'transactions_synced_at'=>now()]);
    DB::table('stripe_wallet_payout_items')->insert(['payout_id'=>'po_credit_payout','charge_id'=>'ch_credit_payout','balance_transaction_id'=>'txn_credit_payout','currency'=>'AUD']);
    DB::table('bookboll_wise_deposits')->insert(['account_id'=>$this->account->id,'wise_reference'=>'wise_credit_payout','stripe_payout'=>'po_credit_payout','wise_balance'=>'qa','received_minor'=>9700,'company_minor'=>1700,'received_at'=>now()]);
    $this->credit=Credit::create(['user_id'=>$this->customer->id,'payment_id'=>$this->source->id,'game_id'=>999999,'request_id'=>999999,'currency'=>'AUD','amount_minor'=>8000,'available_at'=>now()->subHour()]);
    $this->service=app(CustomerBookingCredit::class);$q=app(CustomerCreditQuote::class)->create($this->customer,'AUD',4000);
    DB::transaction(function()use($q){$this->service->reserve($this->customer,[$this->booking->id],$q['id']);$this->service->consumeBookings([$this->booking->id]);});
    $this->wallet=app(BusinessWalletLedger::class)->wallet($this->business->id,'AUD');
    // Payout cases begin after the seven-day processing period.
    $this->travel(7)->days();
});

it('retains a credit-paid deposit when staff only cancel the booking',function(){
    $this->actingAs($this->owner);
    $use=CreditUse::firstOrFail();$use->payment->update(['type'=>'deposit']);
    $this->booking->update(['status'=>'cancelled']);
    processBookingCancellation($this->booking,$this->owner->id,'Cancel reservation only',false,'confirmed','deposit_paid');
    expect($use->fresh()->state)->toBe('spent')
        ->and($use->payment->fresh()->status)->toBe('paid')
        ->and($this->service->statement($this->customer)['balances'][0]['available_minor'])->toBe(4000)
        ->and(app(BusinessWalletLedger::class)->balances($this->wallet)['available_minor'])->toBe(3600);
});

it('moves credit ownership exactly once and makes the provider share eligible for month end',function(){
    $ledger=app(BusinessWalletLedger::class);$this->wallet->update(['auto_payout'=>true,'bank_details'=>['country'=>'AU','account'=>'12345678']]);
    expect($ledger->balances($this->wallet)['available_minor'])->toBe(3600)
        ->and(app(BookbollWallet::class)->balances($this->account)['available_minor'])->toBe(2100)
        ->and(app(BookbollWallet::class)->balances($this->account)['customer_credit_pool']['protected_minor'])->toBe(4000)
        ->and($this->service->statement($this->customer)['balances'][0]['available_minor'])->toBe(4000)
        ->and($this->booking->fresh()->status)->toBe('confirmed');
    $clock=\Carbon\CarbonImmutable::parse('2027-01-01 08:00:00','UTC');
    $payout=$ledger->requestMonthEnd($this->wallet,$clock);
    expect($payout->amount_minor)->toBe(3600)->and($payout->fresh()->status)->toBe('pending')->and($ledger->requestMonthEnd($this->wallet,$clock))->toBeNull();
    DB::transaction(fn()=>$this->service->cancelBooking($this->booking,true));
    expect(CreditUse::first()->state)->toBe('returned')->and($ledger->balances($this->wallet)['available_minor'])->toBe(-3600)
        ->and($ledger->balances($this->wallet)['owed_minor'])->toBe(0);
    expect(fn()=>$ledger->markPaid($payout,$this->admin->id,'Must not pay a stale request',null))
        ->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class,'reduced the balance');
    $payout->update(['status'=>'cancelled']);$this->service->reconcileReturns();
    expect(CreditUse::first()->state)->toBe('returned')->and($this->service->statement($this->customer)['balances'][0]['available_minor'])->toBe(8000);
});

it('returns event-earned credit immediately after payout and carries provider debt into the next payout',function(){
    $ledger=app(BusinessWalletLedger::class);
    $ledger->entry($this->wallet,'qa-credit-paid','payout',-3600,now(),['stripe_settlement_required'=>false]);
    DB::transaction(fn()=>$this->service->cancelBooking($this->booking,true));
    expect(CreditUse::first()->state)->toBe('returned')->and($ledger->balances($this->wallet)['available_minor'])->toBe(-3600)
        ->and($this->service->statement($this->customer)['balances'][0]['available_minor'])->toBe(8000);
    $count=$this->wallet->entries()->count();
    DB::transaction(fn()=>$this->service->cancelBooking($this->booking,true));
    expect($this->wallet->entries()->count())->toBe($count);
    $ledger->entry($this->wallet,'qa-credit-recovery','online_payment',3600,now()->addDay(),['stripe_settlement_required'=>false]);
    $this->service->reconcileReturns();expect(CreditUse::first()->state)->toBe('returned');
    $this->travel(2)->days();$this->service->reconcileReturns();
    expect(CreditUse::first()->state)->toBe('returned')->and($ledger->balances($this->wallet)['available_minor'])->toBe(0)
        ->and($this->service->statement($this->customer)['balances'][0]['available_minor'])->toBe(8000);
});

it('keeps the customer dashboard platform only and prevents providers seeing the event source receipt',function(){
    $this->actingAs($this->owner)->getJson('/api/admin/customer-wallets')->assertForbidden();
    $this->actingAs($this->admin)->getJson('/api/admin/customer-wallets')->assertOk()->assertJsonPath('data.data.0.available_minor',4000);
    $this->actingAs($this->admin)->postJson('/api/admin/customer-wallets/credits/'.$this->credit->id.'/hold',['hold'=>true,'reason'=>'Review source evidence'])->assertOk();
    expect($this->credit->fresh()->metadata['review_history'][0]['actor_id'])->toBe($this->admin->id)
        ->and($this->service->statement($this->customer)['balances'][0]['available_minor'])->toBe(0);
});

it('runs deployed wallet acceptance checks with every synthetic row rolled back',function(){
    $before=[Payment::count(),Credit::count(),CreditUse::count(),DB::transactionLevel()];
    $database=DB::connection()->getDatabaseName();
    config(['preview.enabled'=>true,'preview.workspace'=>true]);DB::connection()->setDatabaseName('bookboll_preview');
    try{$exit=\Illuminate\Support\Facades\Artisan::call('preview:verify-customer-wallets');$this->assertSame(0,$exit,\Illuminate\Support\Facades\Artisan::output());}
    finally{DB::connection()->setDatabaseName($database);}
    expect([Payment::count(),Credit::count(),CreditUse::count(),DB::transactionLevel()])->toBe($before);
});

it('stops a provider payout when spent event credit loses its backing',function(){
    $ledger=app(BusinessWalletLedger::class);
    $this->wallet->update(['auto_payout'=>true,'bank_details'=>['country'=>'AU','account'=>'12345678']]);
    $payout=$ledger->requestMonthEnd($this->wallet,\Carbon\CarbonImmutable::parse('2027-01-01 08:00:00','UTC'));
    $this->source->update(['status'=>'refunded']);
    expect(fn()=>$ledger->markPaid($payout,$this->admin->id,'QA backing check',null))
        ->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class,'Customer credit backing has a shortfall');
    expect($payout->fresh()->status)->toBe('pending')
        ->and($this->wallet->entries()->where('type','payout')->count())->toBe(0);
});

it('does not count a guaranteed credit return as recovered cash when its original source is reversed',function(){
    $ledger=app(BusinessWalletLedger::class);
    $ledger->entry($this->wallet,'qa-source-loss-paid','payout',-3600,now(),['stripe_settlement_required'=>false]);
    DB::transaction(fn()=>$this->service->cancelBooking($this->booking,true));
    $this->source->update(['status'=>'refunded']);
    expect(CreditUse::first()->state)->toBe('returned')
        ->and($ledger->balances($this->wallet)['available_minor'])->toBe(-3600)
        ->and(app(BookbollWallet::class)->balances($this->account)['negative_minor'])->toBe(-3900);
    // The guarantee is a company debt; neither it nor replay creates cash.
    expect(fn()=>$this->service->assertPayoutBacking())
        ->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class,'shortfall');
    $this->service->reconcileReturns();
    expect(CreditUse::first()->state)->toBe('returned')
        ->and(app(BookbollWallet::class)->balances($this->account)['negative_minor'])->toBe(-3900)
        ->and($this->service->statement($this->customer)['balances'][0]['available_minor'])->toBe(0);
});


it('holds credit earnings for seven days and returns a held share without creating debt',function(){
    $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-07 12:00:00','UTC'));
    $ledger=app(BusinessWalletLedger::class);
    expect($ledger->balances($this->wallet)['under_process_minor'])->toBe(3600)
        ->and($ledger->balances($this->wallet)['available_minor'])->toBe(0);
    $this->travel(7)->days();$this->travel(-1)->seconds();
    expect($ledger->balances($this->wallet)['available_minor'])->toBe(0);
    $this->travel(1)->seconds();
    expect($ledger->balances($this->wallet)['available_minor'])->toBe(3600);
    $this->travel(-1)->seconds();
    DB::transaction(fn()=>$this->service->cancelBooking($this->booking,true));
    expect($ledger->balances($this->wallet)['under_process_minor'])->toBe(0)
        ->and($ledger->balances($this->wallet)['owed_minor'])->toBe(0)
        ->and($this->service->statement($this->customer)['balances'][0]['available_minor'])->toBe(8000);
    $this->travel(1)->days();
    expect($ledger->balances($this->wallet)['available_minor'])->toBe(0);
});


it('keeps receipt-backed credit processing until both seven days and gateway release evidence exist',function(){
    $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-07 12:00:00','UTC'));
    $entry=$this->wallet->entries()->where('type','booking_credit_payment')->firstOrFail();
    $entry->update(['stripe_settlement_required'=>true]);
    $ledger=app(BusinessWalletLedger::class);
    expect($ledger->balances($this->wallet)['available_minor'])->toBe(0);
    $this->travel(7)->days();
    DB::table('stripe_wallet_payouts')->where('payout_id','po_credit_payout')->update(['status'=>'in_transit']);
    expect($ledger->balances($this->wallet)['available_minor'])->toBe(0)
        ->and($ledger->balances($this->wallet)['under_process_minor'])->toBe(3600);
    DB::table('stripe_wallet_payouts')->where('payout_id','po_credit_payout')->update(['status'=>'paid']);
    expect($ledger->balances($this->wallet)['available_minor'])->toBe(3600);
});

it('holds only the credit-funded provider share of a mixed payment and never duplicates it',function(){
    DB::transaction(fn()=>$this->service->cancelBooking($this->booking,true));
    $booking=$this->booking->replicate();$booking->uuid=(string)\Illuminate\Support\Str::uuid();$booking->booking_id=null;$booking->status='pending';$booking->save();
    $ctx=$booking->financial_context;$ctx['total_minor']=10000;$ctx['net_fee_minor']=1000;
    $payment=Payment::create(['payment_id'=>'MIXED-CREDIT-HOLD','booking_id'=>$booking->id,'user_id'=>$this->customer->id,
        'amount'=>100,'currency'=>'AUD','status'=>'pending','method'=>'online','type'=>'full','financial_context'=>$ctx]);
    $q=app(CustomerCreditQuote::class)->create($this->customer,'AUD',10000);
    DB::transaction(function()use($booking,$q){$this->service->reserve($this->customer,[$booking->id],$q['id']);$this->service->consumeBookings([$booking->id]);$this->service->consumeBookings([$booking->id]);});
    expect($payment->fresh()->amount)->toBe('20.00');
    $ledger=app(BusinessWalletLedger::class);
    expect($ledger->balances($this->wallet)['under_process_minor'])->toBe(7200)
        ->and($ledger->balances($this->wallet)['available_minor'])->toBe(0);
    $this->travel(7)->days();
    expect($ledger->balances($this->wallet)['available_minor'])->toBe(7200);
});
