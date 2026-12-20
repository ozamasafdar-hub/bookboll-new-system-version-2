<?php

use App\Models\{Booking, CustomerBookingCredit as Credit, CustomerBookingCreditUse as CreditUse, Payment, User};
use App\Services\CustomerBookingCredit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

beforeEach(function () {
    config(['database.default'=>'sqlite','database.connections.sqlite.database'=>':memory:','cache.default'=>'array','app.timezone'=>'UTC']);
    DB::purge('sqlite');
    $this->dispatcher=Model::getEventDispatcher(); Model::unsetEventDispatcher();
    (require database_path('migrations/2026_12_09_150000_create_customer_credit_bank_refunds.php'))->up();
    Schema::create('users',function(Blueprint $t){$t->id();$t->string('uuid')->nullable();$t->timestamps();});
    Schema::create('hosted_games',function(Blueprint $t){$t->id();$t->string('status');});
    Schema::create('game_join_requests',function(Blueprint $t){$t->id();$t->string('refund_state')->nullable();});
    Schema::create('bookings',function(Blueprint $t){$t->id();$t->string('booking_id');$t->unsignedBigInteger('user_id');$t->string('currency');$t->json('financial_context')->nullable();$t->string('loyalty_quote_id')->nullable();$t->timestamps();});
    Schema::create('payments',function(Blueprint $t){
        $t->id(); foreach(['booking_id','user_id','payment_refund_id']as$k)$t->unsignedBigInteger($k)->nullable();
        foreach(['payment_id','source_type','type','method','status','currency','recipient','notes','charge_id','payment_intent_id']as$k)$t->string($k)->nullable();
        $t->decimal('amount',12,3);$t->json('financial_context')->nullable();$t->json('processing_cost')->nullable();$t->json('processor_adjustment')->nullable();$t->date('date')->nullable();$t->timestamp('paid_at')->nullable();$t->timestamps();
    });
    Schema::create('payment_refunds',function(Blueprint $t){
        $t->id(); $t->string('status'); $t->string('charge_id')->nullable(); $t->string('booking_scope')->nullable();
        $t->unique(['charge_id', 'booking_scope'], 'refund_charge_scope_unique');
    });
    Schema::create('payment_allocations',function(Blueprint $t){$t->id();$t->unsignedBigInteger('payment_id');$t->string('bucket');$t->bigInteger('amount_minor');$t->string('currency');$t->decimal('fee_rate')->nullable();$t->string('basis');$t->timestamps();});
    Schema::create('loyalty_checkout_quotes',function(Blueprint $t){$t->id();$t->string('quote_id')->nullable();});
    (require database_path('migrations/2026_12_10_000002_create_customer_booking_credits.php'))->up();
    (require database_path('migrations/2026_12_11_000001_add_credit_refund_delivery.php'))->up();
    (require database_path('migrations/2026_12_12_000001_add_native_customer_credit.php'))->up();
    // Exercise the current credit schema. Eloquent caches these columns for the rest of this process.
    (require database_path('migrations/2026_12_19_000003_partial_refund_portions.php'))->up();
    Schema::create('bookboll_treasury_accounts',function(Blueprint $t){$t->id();$t->string('mode')->unique();$t->string('currency');$t->timestamps();});
    Schema::create('bookboll_treasury_entries',function(Blueprint $t){$t->id();$t->unsignedBigInteger('account_id');$t->unsignedBigInteger('payment_id');$t->string('event_key')->unique();$t->string('type');$t->bigInteger('amount_minor');$t->string('description');$t->json('metadata')->nullable();$t->timestamps();});
    Schema::create('stripe_wallet_payouts',function(Blueprint $t){$t->string('payout_id');$t->string('currency');$t->string('status');$t->boolean('automatic');$t->string('reconciliation_status');$t->timestamp('transactions_synced_at');});
    Schema::create('stripe_wallet_payout_items',function(Blueprint $t){$t->string('payout_id');$t->string('charge_id');$t->string('balance_transaction_id');$t->string('currency');});
    Schema::create('bookboll_wise_deposits',function(Blueprint $t){$t->string('stripe_payout');$t->timestamp('received_at');});
    DB::table('stripe_wallet_payouts')->insert(['payout_id'=>'po_credit','currency'=>'AUD','status'=>'paid','automatic'=>true,'reconciliation_status'=>'completed','transactions_synced_at'=>now()]);
    DB::table('stripe_wallet_payout_items')->insert(['payout_id'=>'po_credit','charge_id'=>'ch_credit','balance_transaction_id'=>'txn_credit','currency'=>'AUD']);
    DB::table('bookboll_wise_deposits')->insert(['stripe_payout'=>'po_credit','received_at'=>now()->subMinute()]);
    \App\Models\BookbollTreasuryAccount::create(['mode'=>'recorded','currency'=>'AUD']);
    $this->user=User::forceCreate(['uuid'=>'credit-host']);$this->service=app(CustomerBookingCredit::class);
    $this->source=Payment::forceCreate(['user_id'=>$this->user->id,'source_type'=>'event_join','method'=>'online','type'=>'full','status'=>'paid','amount'=>100,'currency'=>'QAR','charge_id'=>'ch_credit','paid_at'=>now(),
        'financial_context'=>['operator'=>'event_host','host_credit_minor'=>8000,'net_fee_minor'=>2000],
        'processing_cost'=>['status'=>'confirmed','balance_transaction_id'=>'txn_credit','settlement_currency'=>'AUD','settlement_payment_minor'=>4000,'settlement_bookboll_fee_minor'=>800,'settlement_fee_minor'=>150]]);
    $this->credit=Credit::create(['user_id'=>$this->user->id,'payment_id'=>$this->source->id,'game_id'=>1,'request_id'=>1,'currency'=>'AUD','amount_minor'=>3200,'native_currency'=>'QAR','native_amount_minor'=>8000,'available_at'=>now()->subHour()]);
});
afterEach(function(){Model::setEventDispatcher($this->dispatcher);DB::disconnect('sqlite');});

it('displays credit purchases and returns using their own checkout conversion',function(){
    $b=creditBooking($this,5000);creditReserve($this,$b,5000);
    DB::transaction(fn()=>$this->service->consumeBookings([$b->id]));
    // The funding receipt must not replace the quote saved for this purchase.
    $this->source->update(['processing_cost'=>array_merge($this->source->processing_cost,['payment_amount_minor'=>20000])]);
    $entries=\App\Models\BookbollTreasuryEntry::all();
    $quotes=app(\App\Services\WalletDisplayConversion::class)->forEntries($entries);
    expect($quotes[$entries->first()->id])->toBe(['currency'=>'QAR','factor'=>100,'originalMinor'=>5000,'audMinor'=>2000]);
    $negative=0;creditCompanyFunds($this,$negative);
    DB::transaction(fn()=>$this->service->cancelBooking($b,true));
    $returned=\App\Models\BookbollTreasuryEntry::where('type','booking_credit_return')->firstOrFail();
    expect(app(\App\Services\WalletDisplayConversion::class)->forEntries(collect([$returned]))[$returned->id])->toBe($quotes[$entries->first()->id]);
});

it('displays bank refund movements from the saved refund backing and native currency',function(){
    $refund=\App\Models\CustomerCreditBankRefund::create(['credit_id'=>$this->credit->id,'requested_by'=>$this->user->id,
        'idempotency_key'=>'display-refund','charge_id'=>'ch_display','currency'=>'QAR','amount_minor'=>2500,'backing_minor'=>1000,'status'=>'succeeded','reason'=>'test']);
    $entry=new \App\Models\BookbollTreasuryEntry(['payment_id'=>$this->source->id,'amount_minor'=>-1000,
        'type'=>'customer_credit_bank_refund','metadata'=>['credit_bank_refund_id'=>$refund->id]]);
    $entry->id=123;
    expect(app(\App\Services\WalletDisplayConversion::class)->forEntries(collect([$entry]))[123])
        ->toBe(['currency'=>'QAR','factor'=>100,'originalMinor'=>2500,'audMinor'=>1000]);
    $entry->transfer_id=99;
    expect(app(\App\Services\WalletDisplayConversion::class)->forEntries(collect([$entry]))[123])->toBeNull();
});

it('retries a deadlocked card return posting without issuing another refund', function () {
    $refund=\App\Models\CustomerCreditBankRefund::create([
        'credit_id'=>$this->credit->id,'requested_by'=>$this->user->id,'idempotency_key'=>'qa-retry',
        'charge_id'=>'ch_credit','currency'=>'QAR','amount_minor'=>2500,'backing_minor'=>1000,
        'status'=>'pending','reason'=>'QA concurrent delivery',
    ]);
    $attempts=0;
    DB::connection()->beforeExecuting(function ($query) use (&$attempts) {
        if (str_contains($query,'insert into "bookboll_treasury_entries"') && ++$attempts===1) {
            throw new \PDOException('Deadlock found when trying to get lock; try restarting transaction', 40001);
        }
    });
    $gateway=Mockery::mock(\App\Services\StripeRefundGateway::class);
    $gateway->shouldNotReceive('create');
    $service=new \App\Services\CustomerCreditBankRefunds($gateway);
    $event=['id'=>'re_retry','charge'=>'ch_credit','amount'=>2500,'currency'=>'qar','status'=>'succeeded'];
    $service->record($refund,$event);
    $service->record($refund,$event);
    expect($attempts)->toBe(2)->and($refund->fresh()->status)->toBe('succeeded')
        ->and(DB::table('bookboll_treasury_entries')->sole()->amount_minor)->toBe(-1000);
});

function creditBooking($t,int $minor,string $currency='QAR'): Booking
{
    $c=['operator'=>'bookboll','channel'=>'marketplace','currency'=>$currency,'total_minor'=>$minor,'net_fee_minor'=>intdiv($minor,10)];
    $b=Booking::forceCreate(['user_id'=>$t->user->id,'booking_id'=>'BKN-'.uniqid(),'currency'=>$currency,'financial_context'=>$c]);
    Payment::forceCreate(['booking_id'=>$b->id,'user_id'=>$t->user->id,'amount'=>$minor/100,'currency'=>$currency,'status'=>'pending','method'=>'online','type'=>'full','financial_context'=>$c]);
    return $b;
}

function creditQuote($t,int $due,string $currency='QAR'): array { return app(\App\Services\CustomerCreditQuote::class)->create($t->user,$currency,$due); }
function creditReserve($t,Booking $b,int $due): void { $q=creditQuote($t,$due,$b->currency);DB::transaction(fn()=>$t->service->reserve($t->user,[$b->id],$q['id'])); }
function creditCompanyFunds($t,int &$negative): void {
    $mock=Mockery::mock(\App\Services\BookbollWallet::class);
    $mock->shouldReceive('balances')->andReturnUsing(fn()=>['negative_minor'=>$negative]);
    app()->instance(\App\Services\BookbollWallet::class,$mock);
}

it('requires both event completion and exact Wise receipt evidence',function(){
    expect($this->service->statement($this->user)['backing']['available_minor'])->toBe(3200);
    $this->credit->update(['available_at'=>now()->addHour()]);
    expect($this->service->statement($this->user)['backing'])->toMatchArray(['available_minor'=>0,'pending_minor'=>3200]);
    $this->credit->update(['available_at'=>now()->subHour()]);DB::table('bookboll_wise_deposits')->delete();
    expect($this->service->statement($this->user)['backing']['available_minor'])->toBe(0);
    DB::table('bookboll_wise_deposits')->insert(['stripe_payout'=>'po_wrong','received_at'=>now()]);
    expect($this->service->statement($this->user)['backing']['available_minor'])->toBe(0);
});

it('allocates 80 percent of actual AUD settlement without deducting platform processing costs',function(){
    $this->credit->update(['amount_minor'=>0]);$this->service->syncPayment($this->source);
    expect($this->credit->fresh()->amount_minor)->toBe(3200);
    $this->service->syncPayment($this->source);expect($this->credit->fresh()->amount_minor)->toBe(3200);
    $this->source->processing_cost=array_merge($this->source->processing_cost,['settlement_payment_minor'=>4100]);
    expect(fn()=>$this->service->syncPayment($this->source))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
});

it('quotes cross-currency credit and conserves cash plus credit and the saved fee',function(){
    $b=creditBooking($this,10000);$q=creditQuote($this,10000);
    expect($q)->toMatchArray(['native_minor'=>8000,'aud_minor'=>3200]);
    DB::transaction(fn()=>$this->service->reserve($this->user,[$b->id],$q['id']));
    $cash=Payment::where('booking_id',$b->id)->where('method','online')->first();$credit=Payment::where('method','account_credit')->first();
    expect($cash->amount)->toBe('20.00')->and($credit->amount)->toBe('80.00')
        ->and($credit->financial_context['net_fee_minor']+$cash->financial_context['net_fee_minor'])->toBe(1000)
        ->and(CreditUse::sum('amount_minor'))->toBe(3200)->and($this->service->statement($this->user)['backing']['available_minor'])->toBe(0);
});

it('rejects stale, mismatched and foreign quotes without reserving money',function(){
    $b=creditBooking($this,5000);$q=creditQuote($this,5000);
    DB::table('customer_credit_quotes')->where('id',$q['id'])->update(['expires_at'=>now()->subSecond()]);
    expect(fn()=>DB::transaction(fn()=>$this->service->reserve($this->user,[$b->id],$q['id'])))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
    $q=creditQuote($this,6000);
    expect(fn()=>DB::transaction(fn()=>$this->service->reserve($this->user,[$b->id],$q['id'])))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
    $q=creditQuote($this,5000);DB::table('customer_credit_quotes')->where('id',$q['id'])->update(['user_id'=>999]);
    expect(fn()=>DB::transaction(fn()=>$this->service->reserve($this->user,[$b->id],$q['id'])))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
    expect(CreditUse::count())->toBe(0);
});

it('prevents two valid quotes from spending the same credit',function(){
    $a=creditBooking($this,6000);$b=creditBooking($this,6000);$qa=creditQuote($this,6000);$qb=creditQuote($this,6000);
    DB::transaction(fn()=>$this->service->reserve($this->user,[$a->id],$qa['id']));
    expect(fn()=>DB::transaction(fn()=>$this->service->reserve($this->user,[$b->id],$qb['id'])))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
    expect(CreditUse::sum('amount_minor'))->toBe(2400);
});

it('consumes once and refunds exact AUD despite a later exchange rate change',function(){
    $b=creditBooking($this,5000);creditReserve($this,$b,5000);
    DB::transaction(function()use($b){$this->service->consumeBookings([$b->id]);$this->service->consumeBookings([$b->id]);});
    expect(CreditUse::first()->settlement_minor)->toBe(2000)->and(DB::table('bookboll_treasury_entries')->sum('amount_minor'))->toBe(2000);
    $negative=0;creditCompanyFunds($this,$negative);
    DB::transaction(function()use($b){$this->service->cancelBooking($b,true);$this->service->cancelBooking($b,true);});
    expect(CreditUse::first()->state)->toBe('returned')->and(DB::table('bookboll_treasury_entries')->sum('amount_minor'))->toBe(0)
        ->and($this->service->statement($this->user)['backing']['available_minor'])->toBe(3200)
        ->and(Payment::where('method','account_credit')->first()->status)->toBe('refunded');
});

it('returns credit immediately when Bookboll owes its backing',function(){
    $b=creditBooking($this,5000);creditReserve($this,$b,5000);DB::transaction(fn()=>$this->service->consumeBookings([$b->id]));
    $negative=-2000;creditCompanyFunds($this,$negative);DB::transaction(fn()=>$this->service->cancelBooking($b,true));
    expect(CreditUse::first()->state)->toBe('returned')->and($this->service->statement($this->user)['backing'])->toMatchArray(['available_minor'=>3200,'refund_pending_minor'=>0]);
    $display = new ReflectionMethod(\App\Services\CustomerBookingCancellation::class, 'display');
    $cancellation = app(\App\Services\CustomerBookingCancellation::class);
    $decision = ['booking_credit_refund_minor' => 2000];
    expect($display->invoke($cancellation, $decision, 'none', $b->id))->toMatchArray(['booking_credit_refund_state'=>'returned','booking_credit_returned_minor'=>2000]);
    $negative=0;creditCompanyFunds($this,$negative);$this->service->reconcileReturns();
    expect(CreditUse::first()->state)->toBe('returned')->and($this->service->statement($this->user)['backing']['available_minor'])->toBe(3200);
    expect($display->invoke($cancellation, $decision, 'none', $b->id))->toMatchArray(['booking_credit_refund_state'=>'returned','booking_credit_returned_minor'=>2000]);
});

it('releases an abandoned checkout and rejects a held source credit',function(){
    $b=creditBooking($this,5000);creditReserve($this,$b,5000);DB::transaction(fn()=>$this->service->cancelBooking($b,false));
    expect($this->service->statement($this->user)['backing']['available_minor'])->toBe(3200);
    $this->credit->update(['blocked_at'=>now(),'blocked_reason'=>'Review test']);
    expect($this->service->statement($this->user)['backing']['available_minor'])->toBe(0);
});

it('retains customer-cancelled credit deposits but returns them for a venue cancellation',function(){
    $b=creditBooking($this,5000);Payment::where('booking_id',$b->id)->update(['type'=>'deposit']);creditReserve($this,$b,5000);
    DB::transaction(fn()=>$this->service->consumeBookings([$b->id]));$negative=0;creditCompanyFunds($this,$negative);
    DB::transaction(fn()=>$this->service->cancelBooking($b,true));expect(CreditUse::first()->state)->toBe('spent');
    DB::transaction(fn()=>$this->service->cancelBooking($b,true,true));expect(CreditUse::first()->state)->toBe('returned');
});

it('holds unknown refunds and disputes and recovers credit only from verified reversals',function(){
    DB::table('payment_refunds')->insert(['id'=>1,'status'=>'unknown']);$this->source->forceFill(['payment_refund_id'=>1])->save();
    expect($this->service->statement($this->user)['backing']['available_minor'])->toBe(0);
    DB::table('payment_refunds')->where('id',1)->update(['status'=>'failed']);
    $this->source->forceFill(['processor_adjustment'=>['loss_minor'=>5000,'state'=>'disputed']])->save();
    expect($this->service->statement($this->user)['backing']['available_minor'])->toBe(1600);
    $this->source->forceFill(['processor_adjustment'=>['loss_minor'=>0,'state'=>'recovered']])->save();
    expect($this->service->statement($this->user)['backing']['available_minor'])->toBe(3200);
});

it('does not use stale currency rates or create a fake conversion',function(){
    expect(fn()=>creditQuote($this,1000,'AUD'))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
    $this->source->update(['paid_at'=>now()->subDays(4)]);
    expect(fn()=>creditQuote($this,5000))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
});

it('ignores future-dated receipts when choosing the actual settlement reference',function(){
    $future=$this->source->replicate();
    $future->fill(['paid_at'=>now()->addDays(14),'charge_id'=>'ch_future',
        'processing_cost'=>array_merge($future->processing_cost,['settlement_payment_minor'=>9000])])->save();
    $q=creditQuote($this,1000);
    expect($q['rate']['payment_id'])->toBe($this->source->id)->and($q['aud_minor'])->toBe(400);
    $this->source->update(['paid_at'=>now()->subDays(4)]);
    expect(fn()=>creditQuote($this,1000))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
});

