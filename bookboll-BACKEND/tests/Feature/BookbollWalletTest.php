<?php
use App\Models\{BookbollTreasuryAccount,BookbollTreasuryEntry,BookbollTreasuryTransfer,BusinessWalletEntry,Payment,PaymentRefund,User};
use App\Services\{BookbollWallet,BookbollTreasury,StripeProcessingFees,StripeWalletAvailability,StripeWalletGateway,WiseTreasuryGateway};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB,Http};
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;
uses(RefreshDatabase::class);
beforeEach(function() {
    config(['preview.workspace'=>true,'preview.enabled'=>false,'bookboll_balance.wallet_payouts_enabled'=>true]);
    $this->actor=User::factory()->create(['status'=>'active']);
    Role::findOrCreate('super_admin','web');$this->actor->assignRole('super_admin');$this->actingAs($this->actor);
    $this->gateway=Mockery::mock(StripeWalletGateway::class);app()->instance(StripeWalletGateway::class,$this->gateway);
    $this->wallet=app(BookbollWallet::class);$this->treasury=app(BookbollTreasury::class);
    $this->account=$this->treasury->account('recorded');
    Http::preventStrayRequests();Http::fake([]);
});
it('lists adjusted payments individually and keeps the ordinary checkout grouped',function(){
    $a=bwPayment($this);
    $b=bwPayment($this);
    $a->forceFill(['processor_adjustment'=>['loss_minor'=>1000,'state'=>'refunded']])->saveQuietly();
    $b->forceFill(['charge_id'=>$a->charge_id,'processor_adjustment'=>['loss_minor'=>10000,'dispute_id'=>'dp_test','dispute_status'=>'lost']])->saveQuietly();
    bwPayment($this);
    $path='/api/admin/bookboll-balance';
    $this->getJson($path)->assertOk()->assertJsonPath('data.balances.adjusted_payment_count',2);
    $this->getJson($path.'/statement')->assertOk()->assertJsonPath('data.entries.total',2);
    $query=$path.'/statement?movement=adjusted';
    $this->getJson($query)->assertOk()->assertJsonPath('data.entries.total',2);
    $this->getJson($query.'&search=Payment%20%23'.$a->id)->assertOk()
        ->assertJsonPath('data.entries.total',1)->assertJsonPath('data.entries.data.0.adjustment_reason','Partially refunded');
    $this->getJson($query.'&status=Dispute%20lost')->assertOk()
        ->assertJsonPath('data.entries.total',1)->assertJsonPath('data.entries.data.0.payment_id',$b->id)
        ->assertJsonPath('data.entries.data.0.reversal_minor',1000);
    $this->getJson($path.'/statement?movement=evidence')->assertOk()->assertJsonPath('data.entries.total',0);
});
function bwPayment($t,string $operator='provider',string $payer='provider',string $source='booking',string $channel='marketplace',string $type='full'):Payment {
    $id=uniqid();
    return Payment::withoutEvents(fn()=>Payment::forceCreate(['user_id'=>$t->actor->id,'payment_id'=>'QA-BW-'.$id,
        'charge_id'=>'ch_bw'.$id,'type'=>$type,'source_type'=>$source,'method'=>'online','status'=>'paid','amount'=>100,'currency'=>'AUD','date'=>now(),'paid_at'=>now(),
        'financial_context'=>['operator'=>$operator,'channel'=>$channel,'processing_fee_policy'=>StripeProcessingFees::POLICY],
        'processing_cost'=>['status'=>'confirmed','settlement_currency'=>'AUD','settlement_payment_minor'=>10000,
            'settlement_bookboll_fee_minor'=>1000,'settlement_fee_minor'=>300,'payer'=>$payer,'balance_transaction_id'=>'txn_bw'.$id]]));
}
function bwClear($t,array $payments,string $status='paid',string $id='po_bw'):array {
    $items=[];
    foreach($payments as $p) {
        $bt=['id'=>$p->processing_cost['balance_transaction_id'],'source'=>$p->charge_id,'status'=>'available','currency'=>'aud','available_on'=>now()->subDay()->timestamp];
        app(StripeWalletAvailability::class)->recordCharge(['id'=>$p->charge_id,'paid'=>true,'captured'=>true,'livemode'=>false,'balance_transaction'=>$bt]);$items[]=$bt;
    }
    $po=['id'=>$id,'automatic'=>true,'type'=>'bank_account','currency'=>'aud','status'=>$status,'reconciliation_status'=>'completed','created'=>now()->subDay()->timestamp,'arrival_date'=>now()->timestamp,'livemode'=>false,'amount'=>999999999];
    $t->gateway->shouldReceive('transactions')->with($id)->andReturn($items);
    app(StripeWalletAvailability::class)->recordPayout($po);
    return $po;
}
it('explains a negative company balance from linked ledger records without posting or counting pending income',function(){
    $p=bwPayment($this,'bookboll','bookboll');
    $p->forceFill(['status'=>'refunded'])->saveQuietly();
    $this->account->entries()->create(['type'=>'stripe_dispute_fee','event_key'=>'coverage-dispute','payment_id'=>$p->id,
        'amount_minor'=>-2500,'description'=>'Stripe dispute fee']);
    bwPayment($this,'bookboll','bookboll'); // Confirmed Stripe payment, still under process.
    $this->account->update(['reserve_minor'=>200]);
    $before=BookbollTreasuryEntry::count();
    $summary=$this->wallet->balances($this->account,null,true);
    expect($summary['negative_minor'])->toBe(-3000)->and($summary['under_process_minor'])->toBe(9700)
        ->and($summary['coverage']['amount_minor'])->toBe(-3000)
        ->and(array_sum(array_column($summary['coverage']['entries'],'amount_minor')))->toBe(-3000)
        ->and(collect($summary['coverage']['entries'])->where('payment_id',$p->id)->sum('amount_minor'))->toBe(-2800)
        ->and(BookbollTreasuryEntry::count())->toBe($before);
    $this->getJson('/api/admin/bookboll-balance/coverage')->assertOk()->assertJsonPath('data.amount_minor',-3000);
});
it('calculates ownership for every online module and origin without using the pooled amount',function($operator,$payer,$source,$channel,$type){
    $p=bwPayment($this,$operator,$payer,$source,$channel,$type);
    $expected=($operator==='bookboll'?10000:1000)-($payer==='bookboll'?300:0);
    expect($this->wallet->balances($this->account)['available_minor'])->toBe(0)
        ->and($this->wallet->balances($this->account)['under_process_minor'])->toBe($expected);
    $po=bwClear($this,[$p]);
    app(StripeWalletAvailability::class)->recordPayout($po);
    expect($this->wallet->balances($this->account)['available_minor'])->toBe($expected)
        ->and($this->wallet->balances($this->account)['under_process_minor'])->toBe(0)
        ->and(BookbollTreasuryEntry::count())->toBe(0)->and(BusinessWalletEntry::count())->toBe(0);
    $r=$this->wallet->receipt($p);expect($r['income_minor']-$r['bookboll_processing_minor']+$r['adjustment_minor']+$r['fx_adjustment_minor'])->toBe($expected);
})->with([
    ['provider','provider','booking','marketplace','full'],['provider','provider','booking','site','remaining'],
    ['provider','bookboll','booking','marketplace','deposit'],['provider','bookboll','booking','site','commission'],
    ['provider','provider','membership','marketplace','full'],['provider','provider','membership','site','full'],
    ['bookboll','bookboll','booking','marketplace','full'],['bookboll','bookboll','booking','site','deposit'],
    ['bookboll','bookboll','membership','marketplace','full'],['bookboll','bookboll','membership','site','full'],
    ['bookboll','bookboll','hosted_game','marketplace','commission'],
]);
it('separates multiple beneficiaries sharing one payout and preserves legacy audit entries',function(){
    $a=bwPayment($this);$b=bwPayment($this,'provider','bookboll');$own=bwPayment($this,'bookboll','bookboll');
    bwClear($this,[$a,$b,$own]);
    $this->account->entries()->create(['type'=>'wise_deposit_share','event_key'=>'legacy-share','payment_id'=>$a->id,'amount_minor'=>1000,'description'=>'Verified historical share']);
    $this->account->entries()->create(['type'=>'opening','event_key'=>'unclassified-pool','amount_minor'=>99999999,'description'=>'Unclassified pooled funds']);
    expect($this->wallet->balances($this->account)['available_minor'])->toBe(11400)
        ->and($this->wallet->statement($this->account)->sum('amount_minor'))->toBe(11400)
        ->and(BookbollTreasuryEntry::count())->toBe(2);
});
it('does not release on Wednesday, in transit, failure, incomplete itemization or a manual payout',function($state){
    $p=bwPayment($this);$po=bwClear($this,[$p],$state);
    expect($this->wallet->balances($this->account)['available_minor'])->toBe(0);
    $po['status']='paid';app(StripeWalletAvailability::class)->recordPayout($po);
    expect($this->wallet->balances($this->account)['available_minor'])->toBe(1000);
    $po['status']='failed';app(StripeWalletAvailability::class)->recordPayout($po);
    expect($this->wallet->balances($this->account)['available_minor'])->toBe(0);
})->with(['pending','in_transit','failed']);
it('keeps partial and full refund losses and original processing costs with their payer',function($operator,$payer){
    $p=bwPayment($this,$operator,$payer);bwClear($this,[$p]);
    $basis=$operator==='bookboll'?10000:1000;$cost=$payer==='bookboll'?300:0;
    foreach([2500,5000,10000] as $loss) {
        $p->forceFill(['processor_adjustment'=>['loss_minor'=>$loss]])->saveQuietly();
        $expected=(int)round($basis*(10000-$loss)/10000)-$cost;
        $r=$this->wallet->balances($this->account);
        expect($r['cash_minor'])->toBe($expected)->and($r['available_minor'])->toBe(max(0,$expected));
    }
    $p->forceFill(['processor_adjustment'=>['loss_minor'=>0]])->saveQuietly();
    expect($this->wallet->balances($this->account)['cash_minor'])->toBe($basis-$cost);
})->with([['provider','provider'],['provider','bookboll'],['bookboll','bookboll']]);
it('separates the refund outcome from clearing and processing fees',function($source,$product){
    $p=bwPayment($this,'bookboll','bookboll',$source);
    $refund=PaymentRefund::create(['source_payment_id'=>$p->id,'requested_by'=>$this->actor->id,'charge_id'=>$p->charge_id,'idempotency_key'=>uniqid(),'amount_minor'=>10000,'currency'=>'AUD','status'=>'succeeded','requested_for'=>'bookboll','policy_version'=>4,'reason'=>'requested_by_customer','payment_ids'=>[$p->id],'delivery_method'=>'online','before'=>[]]);
    $p->forceFill(['status'=>'refunded','payment_refund_id'=>$refund->id])->saveQuietly();
    $this->getJson('/api/admin/bookboll-balance/earnings/'.$p->id)->assertOk()
        ->assertJsonPath('data.entry.product',$product)->assertJsonPath('data.entry.refund_status','Fully refunded')
        ->assertJsonPath('data.entry.refund_evidence.delivery_method','online')
        ->assertJsonPath('data.entry.refund_evidence.card_minor',10000)
        ->assertJsonPath('data.entry.refund_evidence.remaining_minor',0)
        ->assertJsonPath('data.entry.amount_minor',-300)->assertJsonPath('data.entry.adjustment_minor',-10000);
    $other=bwPayment($this,'bookboll','bookboll',$source);
    $other->forceFill(['charge_id'=>$p->charge_id])->saveQuietly();
    $this->getJson('/api/admin/bookboll-balance/statement?status=Partially%20refunded')->assertOk()
        ->assertJsonPath('data.entries.data.0.refund_payment_ids',[$p->id])
        ->assertJsonPath('data.entries.data.0.refund_status','Partially refunded');
    $refund->update(['status'=>'pending']);
    expect($this->wallet->receipt($p->fresh())['refund_status'])->toBe('Refund pending');
    $p->forceFill(['status'=>'paid','payment_refund_id'=>null,'processor_adjustment'=>['loss_minor'=>500,'state'=>'refunded']])->saveQuietly();
    expect($this->wallet->receipt($p->fresh())['refund_status'])->toBe('Partially refunded');
    $p->forceFill(['processor_adjustment'=>['loss_minor'=>500,'state'=>'refunded','dispute_id'=>'test']])->saveQuietly();
    expect($this->wallet->receipt($p->fresh())['refund_status'])->toBeNull();
})->with([['booking','Booking'],['membership','Membership'],['event_join','Event']]);

it('shows only the unused refund credit from this receipt alongside its card returns',function($source){
    $p=bwPayment($this,'bookboll','bookboll',$source);
    $refund=PaymentRefund::create(['source_payment_id'=>$p->id,'requested_by'=>$this->actor->id,'charge_id'=>$p->charge_id,
        'idempotency_key'=>uniqid(),'amount_minor'=>10000,'currency'=>'AUD','status'=>'succeeded','requested_for'=>'bookboll',
        'policy_version'=>4,'reason'=>'requested_by_customer','payment_ids'=>[$p->id],'delivery_method'=>'bookboll_credit','before'=>[]]);
    $p->forceFill(['status'=>'refunded','payment_refund_id'=>$refund->id])->saveQuietly();
    $route='/api/admin/bookboll-balance/earnings/'.$p->id;
    $this->getJson($route)->assertOk()->assertJsonMissingPath('data.entry.refund_evidence.remaining_minor');
    $credit=\App\Models\CustomerBookingCredit::create(['source_type'=>'refund_credit','user_id'=>$p->user_id,
        'payment_id'=>$p->id,'refund_id'=>$refund->id,'currency'=>'AUD','amount_minor'=>10000,'available_at'=>now()]);
    foreach (['succeeded'=>2500,'pending'=>500,'failed'=>1000,'canceled'=>1000] as $status=>$amount) {
        $credit->bankRefunds()->create(['requested_by'=>$p->user_id,'idempotency_key'=>uniqid(),'charge_id'=>$p->charge_id,
            'amount_minor'=>$amount,'currency'=>'AUD','backing_minor'=>$amount,'status'=>$status,'reason'=>'Test return']);
    }
    foreach (['spent'=>2000,'reserved'=>300,'refund_pending'=>200,'returned'=>400] as $state=>$amount) {
        $credit->uses()->create(['payment_id'=>bwPayment($this)->id,'state'=>$state,'amount_minor'=>$amount,'fee_minor'=>0]);
    }
    $this->getJson($route)->assertOk()->assertJsonPath('data.entry.amount_minor',-300)
        ->assertJsonPath('data.entry.refund_evidence.amount',100)
        ->assertJsonPath('data.entry.refund_evidence.card_minor',2500)
        ->assertJsonPath('data.entry.refund_evidence.pending_card_minor',500)
        ->assertJsonPath('data.entry.refund_evidence.remaining_minor',4500)
        ->assertJsonPath('data.entry.refund_evidence.spent_minor',2000)
        ->assertJsonPath('data.entry.refund_evidence.reserved_minor',300)
        ->assertJsonPath('data.entry.refund_evidence.restoring_minor',200);
})->with(['booking','membership','event_join']);

it('holds pending internal refunds immediately and restores only failed refunds',function(){
    $p=bwPayment($this,'bookboll','bookboll');bwClear($this,[$p]);
    $refund=PaymentRefund::create(['source_payment_id'=>$p->id,'requested_by'=>$this->actor->id,'charge_id'=>$p->charge_id,'idempotency_key'=>uniqid(),'amount_minor'=>10000,'currency'=>'AUD','status'=>'pending','requested_for'=>'provider','policy_version'=>2,'reason'=>'requested_by_customer','payment_ids'=>[$p->id],'before'=>[]]);
    $p->forceFill(['payment_refund_id'=>$refund->id])->saveQuietly();
    expect($this->wallet->balances($this->account)['cash_minor'])->toBe(-300);
    $refund->update(['status'=>'failed']);expect($this->wallet->balances($this->account)['available_minor'])->toBe(9700);
    $refund->update(['status'=>'succeeded']);expect($this->wallet->balances($this->account)['cash_minor'])->toBe(-300);
});
it('carries a refund after a completed company payout as debt and offsets future receipts',function(string $source){
    $p=bwPayment($this,'bookboll','bookboll',$source);bwClear($this,[$p]);
    $t=$this->treasury->quote($this->treasury->startSimulation(),5000,$this->actor->id,null);
    $t->update(['account_id'=>$this->account->id,'status'=>'processing']);
    expect($this->wallet->balances($this->account)['available_minor'])->toBe(4500);
    $this->treasury->transition($t,'sent');$this->treasury->transition($t,'sent');
    $p->forceFill(['status'=>'refunded'])->saveQuietly();
    expect($this->wallet->balances($this->account)['cash_minor'])->toBe(-5500)
        ->and($this->wallet->balances($this->account)['negative_minor'])->toBe(-5500);
    $next=bwPayment($this,'bookboll','bookboll');bwClear($this,[$next],'paid','po_next');
    expect($this->wallet->balances($this->account)['available_minor'])->toBe(4200);
    $this->treasury->transition($t,'bounced_back');$this->treasury->transition($t,'refunded',5000);$this->treasury->transition($t,'refunded',5000);
    expect($this->wallet->balances($this->account)['available_minor'])->toBe(9200);
})->with(['booking','membership']);
it('holds positive FX until its own automatic payout and deducts negative FX immediately',function(){
    $p=bwPayment($this,'bookboll','bookboll');bwClear($this,[$p]);
    DB::table('stripe_reversal_movements')->insert(['id'=>'txn_fx','charge_id'=>$p->charge_id,'source_id'=>'re_fx','kind'=>'refund','original_minor'=>-10000,'payment_ids'=>json_encode([$p->id]),'currency'=>'AUD','allocations'=>json_encode([$p->id=>['fx_minor'=>200]]),'created_at'=>now(),'updated_at'=>now()]);
    expect($this->wallet->balances($this->account)['available_minor'])->toBe(9700)
        ->and($this->wallet->balances($this->account)['under_process_minor'])->toBe(200);
    DB::table('stripe_wallet_payout_items')->insert(['payout_id'=>'po_bw','balance_transaction_id'=>'txn_fx','charge_id'=>'re_fx','currency'=>'AUD']);
    expect($this->wallet->balances($this->account)['available_minor'])->toBe(9900);
    DB::table('stripe_reversal_movements')->where('id','txn_fx')->update(['allocations'=>json_encode([$p->id=>['fx_minor'=>-200]])]);
    expect($this->wallet->balances($this->account)['available_minor'])->toBe(9500);
});
it('deducts Bookboll dispute fees and credits only explicit returns once',function(){
    $p=bwPayment($this,'bookboll','bookboll');bwClear($this,[$p]);
    foreach([['fee',-2500],['returned',1000]] as [$key,$amount])$this->account->entries()->firstOrCreate(['event_key'=>$key],['payment_id'=>$p->id,'type'=>'stripe_dispute_fee','amount_minor'=>$amount,'description'=>'Dispute fee','metadata'=>['dispute_fee_id'=>'du_test']]);
    expect($this->wallet->balances($this->account)['available_minor'])->toBe(8200);
    expect($this->getJson('/api/admin/bookboll-balance/statement')->assertOk()->json('data.entries.total'))->toBe(3);
});
it('keeps company payouts manual and rejects provider access and production sandbox transfers',function(){
    $p=bwPayment($this,'bookboll','bookboll');bwClear($this,[$p]);
    expect(BookbollTreasuryTransfer::count())->toBe(0);
    Role::findOrCreate('provider_admin','web');$u=User::factory()->create(['status'=>'active']);$u->assignRole('provider_admin');$this->actingAs($u);
    $this->getJson('/api/admin/bookboll-balance/statement')->assertForbidden();
    $this->postJson('/api/admin/bookboll-balance/prepare-payout',['bank_id'=>(string)\Illuminate\Support\Str::uuid()])->assertForbidden();
    config(['preview.workspace'=>false]);app()->detectEnvironment(fn()=>'production');
    expect(fn()=>$this->treasury->quote($this->account,100,$this->actor->id,null))->toThrow(HttpException::class);
});

it('runs the company preview verification with every fixture rolled back',function(){
    $before=[Payment::count(),BookbollTreasuryEntry::count(),BookbollTreasuryTransfer::count(),DB::transactionLevel()];
    $database=config('database.connections.mysql.database');
    config(['preview.enabled'=>true,'preview.workspace'=>true,'database.connections.mysql.database'=>'bookboll_preview']);
    DB::connection()->setDatabaseName('bookboll_preview');
    try{$exit=\Illuminate\Support\Facades\Artisan::call('preview:verify-bookboll-wallet');$this->assertSame(0,$exit,\Illuminate\Support\Facades\Artisan::output());}
    finally{config(['database.connections.mysql.database'=>$database]);DB::connection()->setDatabaseName($database);}
    expect([Payment::count(),BookbollTreasuryEntry::count(),BookbollTreasuryTransfer::count(),DB::transactionLevel()])->toBe($before);
});

it('withholds mismatched settlement identities and incomplete payout itemization',function(){
    $p=bwPayment($this);bwClear($this,[$p]);
    DB::table('stripe_wallet_payouts')->where('payout_id','po_bw')->update(['transactions_synced_at'=>null]);
    expect($this->wallet->balances($this->account)['available_minor'])->toBe(0);
    DB::table('stripe_wallet_payouts')->where('payout_id','po_bw')->update(['transactions_synced_at'=>now()]);
    $cost=$p->processing_cost;$cost['balance_transaction_id']='txn_other';$p->forceFill(['processing_cost'=>$cost])->saveQuietly();
    expect($this->wallet->balances($this->account)['available_minor'])->toBe(0);
});

it('quarantines unverified ownership and malformed settlement allocations',function($operator,$payer,$fee){
    $p=bwPayment($this,$operator,$payer);$cost=$p->processing_cost;$cost['settlement_bookboll_fee_minor']=$fee;$p->forceFill(['processing_cost'=>$cost])->saveQuietly();
    bwClear($this,[$p]);
    $r=$this->wallet->balances($this->account);
    expect($r['available_minor'])->toBe(0)->and($r['pending_evidence_count'])->toBe(1);
})->with([['unknown','provider',1000],['provider','unknown',1000],['bookboll','provider',1000],['provider','provider',10001],['provider','provider',-1]]);


it('keeps a shared charge clearing status separate from a refunded booking',function(){
    $a=bwPayment($this);$b=bwPayment($this);
    $b->forceFill(['charge_id'=>$a->charge_id,'processing_cost'=>$a->processing_cost,'status'=>'refunded'])->saveQuietly();
    $pending=$this->wallet->statement($this->account)->first();
    expect($pending['state'])->not->toContain('Mixed')->and($pending['adjustment_status'])->toBe('Partially refunded / reversed');
    bwClear($this,[$a]);
    $cleared=$this->wallet->statement($this->account)->first();
    expect($cleared['stripe_availability']['balance_status'])->toBe('available')
        ->and($cleared['state'])->toBe('Cleared for payout')->and($cleared['adjustment_status'])->toBe('Partially refunded / reversed');
});

it('finds displayed payment labels, numeric IDs and checkout allocations without changing balances',function(){
    $p=bwPayment($this);
    $other=bwPayment($this);
    $part=bwPayment($this);
    $part->forceFill(['charge_id'=>$p->charge_id])->saveQuietly();
    $this->account->entries()->create(['type'=>'stripe_dispute_fee','event_key'=>'lookup-fee','payment_id'=>$p->id,
        'amount_minor'=>-300,'description'=>'Stripe dispute fee']);
    $path='/api/admin/bookboll-balance/statement';
    $search=fn($q)=>$this->getJson($path.'?'.http_build_query(['search'=>$q,'sort'=>'transaction']))->assertOk()->json('data.entries.data');
    $all=collect($search(''));
    $expected=$all->where('payment_id',$p->id);
    expect($expected)->toHaveCount(2);
    foreach (["Payment #$p->id", "  pAYment  # $p->id ", "#$p->id", 'PAY-'.str_pad($p->id,6,'0',STR_PAD_LEFT)] as $query) {
        expect(array_column($search($query),'balance_after_minor','key'))->toBe($expected->pluck('balance_after_minor','key')->all());
    }
    expect(array_column($search((string)$p->id),'key'))->toContain(...$expected->pluck('key')->all());
    expect(array_column($search("Payment #$part->id"),'payment_id'))->toBe([$p->id]);
    expect(array_column($search($other->payment_id),'payment_id'))->toBe([$other->id]);
    expect($search("Payment #{$p->id}999999"))->toBeEmpty();
    $this->getJson($path.'?search='.urlencode("Payment #$p->id").'&channel=site')->assertOk()->assertJsonPath('data.entries.total',0);
});

it('sorts company wallet by record date rather than future paid dates and preserves ledger balances across sorting',function(){
    $old=bwPayment($this);$new=bwPayment($this,'bookboll','bookboll');
    $old->forceFill(['created_at'=>now()->subDays(2),'paid_at'=>now()->addMonth()])->saveQuietly();
    $new->forceFill(['created_at'=>now()->subDay(),'paid_at'=>now()->subWeek()])->saveQuietly();
    $path='/api/admin/bookboll-balance/statement';
    $rows=$this->getJson($path)->assertOk()->json('data.entries.data');
    expect(array_column($rows,'payment_id'))->toBe([$new->id,$old->id]);
    $balances=array_column($rows,'balance_after_minor','payment_id');
    $asc=$this->getJson($path.'?sort=date&direction=asc')->assertOk()->json('data.entries.data');
    expect(array_column($asc,'payment_id'))->toBe([$old->id,$new->id]);
    foreach($asc as $row)expect($row['balance_after_minor'])->toBe($balances[$row['payment_id']]);
    $amount=$this->getJson($path.'?sort=amount&direction=desc')->assertOk()->json('data.entries.data');
    expect(array_column($amount,'payment_id'))->toBe([$new->id,$old->id]);
    $this->getJson($path.'?sort=invalid')->assertStatus(422);
    $this->getJson('/api/admin/bookboll-balance/earnings/'.$new->id.'/link')->assertOk()->assertJsonPath('data.available',true);
});

it('rejects a pre-existing company quote when its debit would touch protected host credit',function(){
    $p=bwPayment($this,'event_host','bookboll','event_join');
    bwClear($this,[$p]);
    $bank=['recipient_id'=>12,'currency'=>'AUD'];
    $this->account->update(['bank'=>$bank]);
    $gateway=Mockery::mock(WiseTreasuryGateway::class);
    $gateway->shouldReceive('guardSnapshot')->with($bank);
    $gateway->shouldReceive('connection')->andReturn(['bank'=>$bank,'available_minor'=>9500]);
    $gateway->shouldNotReceive('create','fund');
    $service=Mockery::mock(BookbollTreasury::class,[$gateway])->makePartial();
    $service->shouldReceive('refreshRecordedEvidence')->once();
    $quote=$this->account->transfers()->create(['request_key'=>(string)\Illuminate\Support\Str::uuid(),
        'quote_id'=>'customer-pool-check','status'=>'quoted','debit_minor'=>700,'target_minor'=>650,
        'target_currency'=>'AUD','fee_minor'=>50,'expires_at'=>now()->addMinutes(10),'bank_snapshot'=>$bank,
        'quote'=>[],'created_by'=>$this->actor->id]);
    \App\Models\CustomerBookingCredit::create(['user_id'=>$this->actor->id,'payment_id'=>$p->id,
        'game_id'=>0,'request_id'=>0,'currency'=>'AUD','source_type'=>'event_earnings','amount_minor'=>9000,'available_at'=>now()->addDay()]);
    expect($this->wallet->balances($this->account)['available_minor'])->toBe(700);
    expect(fn()=>$service->submit($quote,$service->fingerprint($quote->fresh())))
        ->toThrow(HttpException::class,'Insufficient funds after protecting customer credit');
    expect($quote->fresh()->status)->toBe('quoted')->and(BookbollTreasury::poolReservations())->toBe(9000);
});
