<?php

use App\Models\Booking;
use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\Listing;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Models\User;
use App\Models\Venue;
use App\Services\BusinessWalletLedger;
use App\Services\BusinessWalletProcessor;
use App\Services\PaymentReportService;
use App\Services\StripeProcessingFees;
use App\Support\Money;
use App\Support\PaymentReportRules;
use App\Support\PaymentReportTotals;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);
beforeEach(function () {
    config(['business_wallet.settlement_currency'=>false]);
    config(['business_wallet.processing_fees' => true]);
    config(['business_wallet.enabled' => true, 'preview.workspace' => false, 'preview.enabled' => false]);
    foreach (['provider_admin', 'super_admin', 'manager', 'customer'] as $role) {
        Role::findOrCreate($role, 'web');
    }
    $this->owner = User::factory()->create(['status' => 'active']);
    $this->owner->assignRole('provider_admin');
    $this->business = Business::create(['name' => 'QA wallet', 'username' => 'qa-'.uniqid(), 'owner_id' => $this->owner->id, 'status' => 'active']);
    $this->venue = Venue::forceCreate(['name' => 'QA venue', 'status' => 'active', 'business_id' => $this->business->id, 'owner_user_id' => $this->owner->id, 'operator_type' => 'provider', 'currency_override' => 'QAR']);
    $this->listing = Listing::create(['name' => 'QA listing', 'venue_id' => $this->venue->id, 'status' => 'active', 'base_price' => 100, 'capacity' => 10, 'slot_duration' => 60, 'payment_options' => []]);
    $this->ledger = app(BusinessWalletLedger::class);
});
function costBooking($t, array $attributes = [])
{
    return Booking::create($attributes + ['user_id' => $t->owner->id, 'venue_id' => $t->venue->id, 'listing_id' => $t->listing->id,
        'date' => now()->addDay()->toDateString(), 'start_time' => '17:00', 'end_time' => '18:00', 'subtotal' => 100, 'total_price' => 100, 'currency' => 'QAR', 'status' => 'pending',
        'origin' => 'bookboll_web', 'commission_channel' => 'marketplace', 'commission_effective_pct' => 10, 'commission_fee_minor' => 1000, 'commission_currency' => 'QAR', 'payment_method' => 'online_payment']);
}
function costReceipt($b, $amount = 100, $type = 'full')
{
    return Payment::create(['booking_id' => $b->id, 'user_id' => $b->user_id, 'amount' => $amount, 'currency' => 'QAR', 'type' => $type, 'method' => 'online', 'status' => 'paid', 'paid_at' => now(), 'date' => now(), 'charge_id' => 'ch_qa_'.$b->id, 'payment_id' => 'QA-'.$b->id.'-'.$type]);
}
function costRefund($b, $p, $requested = 'bookboll')
{
    return PaymentRefund::create(['source_payment_id' => $p->id, 'requested_by' => $b->user_id, 'charge_id' => $p->charge_id, 'idempotency_key' => uniqid(), 'amount_minor' => (int) round($p->amount * 100), 'currency' => 'QAR', 'status' => 'pending', 'requested_for' => $requested, 'reason' => 'requested_by_customer', 'payment_ids' => [$p->id], 'before' => []]);
}

function costCharge($payments, $fee = 649, $settlementCurrency = 'QAR', $settlementAmount = null)
{
    $payments = collect($payments);
    $p = $payments->first();
    $total = $payments->sum(fn ($r) => Money::toMinor($r->amount, $r->currency));
    $gross = $settlementAmount ?? $total;

    return ['id' => $p->charge_id, 'currency' => strtolower($p->currency), 'amount' => $total, 'paid' => true, 'captured' => true, 'balance_transaction' => [
        'id' => 'txn_qa_'.$p->id, 'currency' => strtolower($settlementCurrency), 'amount' => $gross, 'fee' => $fee, 'net' => $gross - $fee,
        'exchange_rate' => $settlementCurrency === $p->currency ? null : $gross / $total,
        'fee_details' => [['amount' => $fee, 'currency' => strtolower($settlementCurrency), 'type' => 'stripe_fee', 'description' => 'Stripe processing fees']]]];
}
function costTotals($p)
{
    $r = app(PaymentReportService::class);
    $p = $p->fresh()->load('ownedAllocations');
    $totals = new PaymentReportTotals;
    foreach (PaymentReportRules::rows([$r->raw($p)], $p->booking->toArray()) as $row) {
        $totals->add($row);
    }

    return $totals->result()[0];
}

it('repairs incomplete original settlement allocations before confirming refund movements',function(){
    $p=costReceipt(costBooking($this));$this->ledger->online($p->booking,[$p->id]);
    $charge=costCharge([$p],200,'AUD',4000);
    app(StripeProcessingFees::class)->record($charge);
    $cost=$p->fresh()->processing_cost;
    unset($cost['settlement_payment_minor'],$cost['settlement_bookboll_fee_minor']);
    $p->forceFill(['processing_cost'=>$cost])->saveQuietly();
    $charge['refunds']['data']=[['id'=>'re_old_snapshot','charge'=>$p->charge_id,'currency'=>'qar','amount'=>10000,
        'balance_transaction'=>['id'=>'txn_old_refund','source'=>'re_old_snapshot','currency'=>'aud','amount'=>-4010,'fee'=>0,'net'=>-4010]]];
    $service=app(\App\Services\StripeReversalMovements::class);
    $service->reconcile($charge);$service->reconcile($charge);
    expect($p->fresh()->processing_cost)->toMatchArray(['settlement_payment_minor'=>4000,'settlement_bookboll_fee_minor'=>400]);
    $row=\Illuminate\Support\Facades\DB::table('stripe_reversal_movements')->where('id','txn_old_refund')->first();
    $allocation=json_decode($row->allocations,true)[$p->id];
    expect($allocation['company_minor']+$allocation['provider_minor'])->toBe(-4010)
        ->and($allocation['fx_minor'])->toBe(-10)
        ->and(\Illuminate\Support\Facades\DB::table('stripe_reversal_movements')->where('id','txn_old_refund')->count())->toBe(1);
});

it('requires the original settlement allocation when a refund has only reversal evidence',function(){
    $p=costReceipt(costBooking($this));$this->ledger->online($p->booking,[$p->id]);
    $charge=costCharge([$p],200,'AUD',4000);
    app(StripeProcessingFees::class)->record($charge);
    $cost=$p->fresh()->processing_cost;unset($cost['settlement_payment_minor']);
    $p->forceFill(['processing_cost'=>$cost])->saveQuietly();
    unset($charge['balance_transaction']);
    $charge['refunds']['data']=[['id'=>'re_missing_basis','charge'=>$p->charge_id,'currency'=>'qar','amount'=>10000,
        'balance_transaction'=>['id'=>'txn_missing_basis','source'=>'re_missing_basis','currency'=>'aud','amount'=>-4010,'fee'=>0,'net'=>-4010]]];
    expect(fn()=>app(\App\Services\StripeReversalMovements::class)->reconcile($charge))
        ->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class,'Reversal settlement is not confirmed');
    expect(\Illuminate\Support\Facades\DB::table('stripe_reversal_movements')->where('id','txn_missing_basis')->value('allocations'))->toBeNull();
});
it('deducts confirmed full-payment costs once, with equal wallet and report earnings', function () {
    $b = costBooking($this);
    $p = costReceipt($b);
    $this->ledger->online($b, [$p->id]);
    $service = app(StripeProcessingFees::class);
    $service->record(costCharge([$p]));
    $service->record(costCharge([$p]));
    $w = BusinessWallet::firstOrFail();
    expect($this->ledger->balances($w)['on_hold_minor'])->toBe(8351)->and($w->entries()->where('type', 'processing_fee')->count())->toBe(1);
    $totals = costTotals($p);
    expect($totals['total_sales'])->toBe(100.0)->and($totals['platform_fees'])->toBe(10.0)->and($totals['provider_received'])->toBe(83.51)->and($totals['provider_processing_fees'])->toBe(6.49);
});
it('Bookboll absorbs deposit processing costs, also after refunds', function ($by) {
    $b = costBooking($this, ['payment_method' => 'deposit_remaining_on_arrival']);
    $p = costReceipt($b, 10, 'deposit');
    app(StripeProcessingFees::class)->record(costCharge([$p], 130));
    expect(BusinessWallet::count())->toBe(0)->and($p->fresh()->processing_cost['payer'])->toBe('bookboll');
    $totals = costTotals($p);
    expect($totals['platform_fees'])->toBe(10.0)->and($totals['bookboll_net_received'])->toBe(8.7)->and($totals['provider_processing_fees'])->toBe(0.0);
    $r = costRefund($b, $p, $by);
    $p->forceFill(['payment_refund_id' => $r->id])->saveQuietly();
    $this->ledger->refund($r, 'succeeded');
    expect(BusinessWallet::first()->entries()->where('type', 'processing_fee')->count())->toBe(0);
})->with(['provider', 'bookboll']);
it('retains full-payment processing fees after either refund and restores only timing on failure', function ($by, $expected) {
    $b = costBooking($this);
    $p = costReceipt($b);
    $this->ledger->online($b, [$p->id]);
    app(StripeProcessingFees::class)->record(costCharge([$p]));
    $r = costRefund($b, $p, $by);
    $p->forceFill(['payment_refund_id' => $r->id])->saveQuietly();
    $this->ledger->refund($r, 'pending');
    $w = BusinessWallet::first();
    expect($this->ledger->balances($w)['on_hold_minor'])->toBe(0)->and($this->ledger->balances($w)['available_minor'])->toBe($expected);
    $r->update(['status' => 'failed']);
    $this->ledger->refund($r, 'failed');
    expect($this->ledger->balances($w)['on_hold_minor'])->toBe(8351)->and($this->ledger->balances($w)['available_minor'])->toBe(0);
})->with([['provider', -1649], ['bookboll', -649]]);
it('allocates a shared converted Stripe fee without losing cents', function () {
    $a = costBooking($this);
    $b = costBooking($this);
    $p = costReceipt($a);
    $q = costReceipt($b);
    $q->update(['charge_id' => $p->charge_id]);
    $this->ledger->online($a, [$p->id]);
    $this->ledger->online($b, [$q->id]);
    app(StripeProcessingFees::class)->record(costCharge([$p, $q], 287, 'USD', 5495));
    $costs = [$p->fresh()->processing_cost, $q->fresh()->processing_cost];
    expect(array_sum(array_column($costs, 'settlement_fee_minor')))->toBe(287)->and(array_sum(array_column($costs, 'amount_minor')))->toBe(1045)
        ->and($this->ledger->balances(BusinessWallet::first())['balance_minor'])->toBe(16955);
});
it('waits for actual fees before requesting or paying out and accepts a genuine zero fee', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-10', 'UTC'));
    $b = costBooking($this);
    $p = costReceipt($b);
    $this->ledger->online($b, [$p->id]);
    $w = BusinessWallet::first();
    $w->update(['bank_details' => ['country' => 'US', 'account' => '1234']]);
    $this->travelTo(CarbonImmutable::parse('2026-12-01', 'UTC'));
    $c = costCharge([$p]);
    $c['balance_transaction'] = null;
    app(StripeProcessingFees::class)->record($c);
    expect($this->ledger->requestMonthEnd($w))->toBeNull()->and($this->ledger->balances($w)['processing_costs_pending'])->toBe(1);
    app(StripeProcessingFees::class)->record(costCharge([$p], 0));
    walletStripePayoutEvidence($w, '2026-11-25 12:00:00 UTC');
    $payout = $this->ledger->requestMonthEnd($w);
    expect($payout->amount_minor)->toBe(9000);
    app(StripeProcessingFees::class)->record($c);
    expect($p->fresh()->processing_cost['status'])->toBe('confirmed');
});
it('leaves earlier bookings and their still-unpaid receipts unchanged', function () {
    config(['business_wallet.processing_fees' => false]);
    $b = costBooking($this);
    config(['business_wallet.processing_fees' => true]);
    $p = costReceipt($b);
    $this->ledger->online($b, [$p->id]);
    app(StripeProcessingFees::class)->record(costCharge([$p]));
    expect($p->fresh()->processing_cost)->toBeNull()->and($this->ledger->balances(BusinessWallet::first())['on_hold_minor'])->toBe(9000);
});
it('keeps actual costs after external reversals and reconciles later cost corrections', function () {
    $b = costBooking($this);
    $p = costReceipt($b);
    $this->ledger->online($b, [$p->id]);
    $s = app(StripeProcessingFees::class);
    $s->record(costCharge([$p]));
    $c = costCharge([$p]);
    $c['amount_refunded'] = 10000;
    app(BusinessWalletProcessor::class)->reconcile($c);
    $w = BusinessWallet::first();
    expect($this->ledger->balances($w)['on_hold_minor'])->toBe(0)->and($this->ledger->balances($w)['available_minor'])->toBe(-649);
    $s->record(costCharge([$p], 600));
    $s->record(costCharge([$p], 600));
    expect($this->ledger->balances($w)['balance_minor'])->toBe(-600);
});
it('limits evidence to the authorized business and produces a labelled statement', function () {
    $b = costBooking($this);
    $p = costReceipt($b);
    $this->ledger->online($b, [$p->id]);
    app(StripeProcessingFees::class)->record(costCharge([$p]));
    $this->actingAs($this->owner)->getJson('/api/admin/payments/'.$p->id.'/processing-cost')->assertOk()->assertJsonPath('data.cost.amount_minor', 649);
    $this->get('/api/admin/payments/'.$p->id.'/processing-cost?download=1')->assertOk()->assertDownload('bookboll-processing-cost-'.$p->id.'.csv');
    $other = User::factory()->create(['status' => 'active']);
    $other->assignRole('provider_admin');
    $this->actingAs($other)->getJson('/api/admin/payments/'.$p->id.'/processing-cost')->assertNotFound();
});

it('uses the same actual-cost totals in the payments API and analytics', function () {
    $b = costBooking($this);
    $p = costReceipt($b);
    $this->ledger->online($b, [$p->id]);
    app(StripeProcessingFees::class)->record(costCharge([$p]));
    $this->actingAs($this->owner);
    $q = '?report_version=2&search='.urlencode($b->booking_id);
    $report = $this->getJson('/api/admin/payments/dashboard'.$q)->assertOk()->json('data.summary');
    $analytics = $this->getJson('/api/admin/payments/analytics'.$q)->assertOk()->json('data.summary');
    expect($report)->toBe($analytics)->and((float) $report[0]['provider_received'])->toBe(83.51);
});

function feeProofFixture($t): Payment
{
    $p=costReceipt(costBooking($t));$t->ledger->online($p->booking,[$p->id]);
    $charge=costCharge([$p],484,'AUD',8255);
    $charge['balance_transaction']['fee_details']=[
        ['amount'=>150,'currency'=>'aud','description'=>'Stripe currency conversion fee','type'=>'stripe_fee'],
        ['amount'=>290,'currency'=>'aud','description'=>'Stripe processing fees','type'=>'stripe_fee'],
        ['amount'=>44,'currency'=>'aud','description'=>'GST','type'=>'tax']];
    app(StripeProcessingFees::class)->record($charge);
    return $p->fresh();
}

it('shows the entire online payment Stripe fee across bookings while wallet evidence remains per booking', function () {
    $a=costReceipt(costBooking($this));$b=costReceipt(costBooking($this));
    $b->forceFill(['charge_id'=>$a->charge_id])->saveQuietly();
    app(StripeProcessingFees::class)->record(costCharge([$a,$b],484,'AUD',8255));
    $this->actingAs($this->owner)->getJson('/api/admin/payments/'.$a->id.'/processing-cost?scope=checkout')->assertOk()
        ->assertJsonPath('data.scope','checkout')->assertJsonPath('data.booking_count',2)
        ->assertJsonPath('data.cost.settlement_fee_minor',484)->assertJsonPath('data.cost.payment_amount_minor',20000)
        ->assertJsonPath('data.cost.stripe_fee_minor',484);
    $this->getJson('/api/admin/payments/'.$a->id.'/processing-cost')->assertOk()->assertJsonPath('data.cost.settlement_fee_minor',242);
    $pdf=$this->get('/api/admin/payments/'.$a->id.'/processing-cost?scope=checkout&download=1&format=pdf')->assertOk();
    expect($pdf->getContent())->toStartWith('%PDF-');
});
it('shows Bookboll-paid deposit fees only to platform staff and keeps arrival costs empty', function ($role) {
    $actor=$this->owner;
    if ($role==='super_admin') { $actor=User::factory()->create(['status'=>'active']);$actor->assignRole($role); }
    $a=costReceipt(costBooking($this,['payment_method'=>'deposit_remaining_on_arrival']),10,'deposit');
    $b=costReceipt(costBooking($this,['payment_method'=>'deposit_remaining_on_arrival']),10,'deposit');
    $b->forceFill(['charge_id'=>$a->charge_id])->saveQuietly();
    app(StripeProcessingFees::class)->record(costCharge([$a,$b],76,'AUD',825));
    $arrival=Payment::create(['booking_id'=>$a->booking_id,'user_id'=>$this->owner->id,'amount'=>90,'currency'=>'QAR',
        'type'=>'remaining','method'=>'cash','status'=>'pending','payment_id'=>'QA-ARRIVAL-COST']);
    $this->actingAs($actor);
    foreach ([$a,$b,$arrival] as $p) {
        $response=$this->getJson('/api/admin/payments/'.$p->id.'/details')->assertOk();
        if ($role==='super_admin' && $p->method==='online') {
            $response->assertJsonPath('data.processing_cost.payer','bookboll')->assertJsonPath('data.processing_cost_payment_id',$p->id);
        } else {
            $response->assertJsonPath('data.processing_cost',null)->assertJsonPath('data.processing_cost_payment_id',null);
        }
    }
    expect(BusinessWallet::count())->toBe(0)->and($a->fresh()->processing_cost['payer'])->toBe('bookboll')
        ->and($a->fresh()->processing_cost['settlement_fee_minor'])->toBe(38);
    $proof=$this->getJson('/api/admin/payments/'.$a->id.'/processing-cost?scope=checkout');
    if ($role==='super_admin') {
        $proof->assertOk()->assertJsonPath('data.cost.settlement_fee_minor',76)->assertJsonPath('data.cost.payer','bookboll');
    } else {
        $proof->assertNotFound();
        $this->getJson('/api/admin/payments/'.$a->id.'/processing-cost?download=1&format=pdf')->assertNotFound();
        $this->postJson('/api/admin/payments/'.$a->id.'/fee-report')->assertNotFound();
    }
})->with(['provider_admin','super_admin']);

it('keeps full online payment fee evidence available for both perspectives and both booking entry points', function ($role) {
    $actor=$this->owner;
    if ($role==='super_admin') { $actor=User::factory()->create(['status'=>'active']);$actor->assignRole($role); }
    $a=costReceipt(costBooking($this));$b=costReceipt(costBooking($this));
    $b->forceFill(['charge_id'=>$a->charge_id])->saveQuietly();
    app(StripeProcessingFees::class)->record(costCharge([$a,$b],484,'AUD',8255));
    $this->actingAs($actor);
    foreach ([$a,$b] as $p) {
        $detail=$this->getJson('/api/admin/payments/'.$p->id.'/details')->assertOk()
            ->assertJsonPath('data.processing_cost.payer','provider');
        $source=$detail->json('data.processing_cost_payment_id');
        $this->getJson('/api/admin/payments/'.$source.'/processing-cost?scope=checkout')->assertOk()
            ->assertJsonPath('data.cost.settlement_fee_minor',484)->assertJsonPath('data.cost.stripe_fee_minor',484)
            ->assertJsonPath('data.booking_count',2)->assertJsonPath('data.booking_ref',null);
    }
})->with(['provider_admin','super_admin']);
function feeProofCsv(Payment $p, string $amount='4.40', string $tax='0.44', string $currency='aud'): string
{
    return "incurred_by,incurred_by_type,fee_description,amount,tax,currency,balance_transaction_id,fee_transaction_id,incurred_at\n"
        ."ch_other,charge,PRIVATE OTHER BUSINESS,100,0,aud,txn_other,fee_other,2026-11-01\n"
        .$p->charge_id.",charge,Stripe processing and conversion fees,$amount,$tax,$currency,txn_source,fee_this,2026-11-01\n";
}
function mockFeeProofGateway($t, Payment $p, array $run, ?string $csv=null): void
{
    app()->instance(\App\Services\StripeProcessingFeeGateway::class, \Mockery::mock(\App\Services\StripeProcessingFeeGateway::class,function($mock)use($p){
        $mock->shouldReceive('charge')->once()->with($p->charge_id)->andReturn(['id'=>$p->charge_id,'created'=>100,'livemode'=>false,'balance_transaction'=>['id'=>$p->processing_cost['balance_transaction_id']]]);
    }));
    app()->instance(\App\Services\StripeFeeReportGateway::class, \Mockery::mock(\App\Services\StripeFeeReportGateway::class,function($mock)use($run,$csv){
        $mock->shouldReceive('type')->once()->andReturn(['livemode'=>false,'data_available_start'=>1,'data_available_end'=>200]);
        $mock->shouldReceive('start')->once()->with(1,200,'AUD',\Mockery::type('string'))->andReturn($run);
        if($csv!==null)$mock->shouldReceive('contents')->once()->andReturn($csv);
    }));
}
function feeProofRun(array $extra=[]): array
{
    return $extra+['id'=>'frr_qa','report_type'=>\App\Services\StripeFeeReportGateway::TYPE,'livemode'=>false,'status'=>'succeeded','result'=>['id'=>'file_qa','type'=>'csv','size'=>500]];
}
it('shows actual Stripe components and creates a clearly labelled PDF without changing the wallet',function(){
    $p=feeProofFixture($this);$before=BusinessWallet::first()->entries()->count();
    $this->actingAs($this->owner)->getJson('/api/admin/payments/'.$p->id.'/processing-cost')->assertOk()
        ->assertJsonPath('data.breakdown_verified',true)->assertJsonPath('data.cost.fee_details.2.description','GST')
        ->assertJsonPath('data.stripe_invoices_url',null)->assertJsonPath('data.report.status','not_requested');
    $pdf=$this->get('/api/admin/payments/'.$p->id.'/processing-cost?download=1&format=pdf')->assertOk()->assertDownload('bookboll-fee-statement-'.$p->id.'.pdf');
    expect($pdf->getContent())->toStartWith('%PDF-');
    expect(view('pdfs.stripe-processing-cost',['data'=>app(\App\Services\StripeFeeEvidence::class)->data($this->owner,$p)])->render())
        ->toContain('not a Stripe-issued receipt or tax invoice','AUD 1.50','AUD 2.90','AUD 0.44','AUD 4.84');
    expect(BusinessWallet::first()->entries()->count())->toBe($before);
});
it('downloads only charge-matched Stripe report rows after reconciling tax and prevents duplicate report creation',function(){
    $p=feeProofFixture($this);mockFeeProofGateway($this,$p,feeProofRun(),feeProofCsv($p));
    $this->actingAs($this->owner)->postJson('/api/admin/payments/'.$p->id.'/fee-report')->assertOk()->assertJsonPath('data.status','ready');
    $this->postJson('/api/admin/payments/'.$p->id.'/fee-report')->assertOk()->assertJsonPath('data.report_id','frr_qa');
    $csv=$this->get('/api/admin/payments/'.$p->id.'/fee-report')->assertOk()->assertDownload()->streamedContent();
    expect($csv)->toContain($p->charge_id,'4.40','0.44')->not->toContain('ch_other','PRIVATE OTHER BUSINESS');
    expect(json_encode(\App\Models\StripeFeeReport::first()->extracted_rows))->not->toContain('ch_other');
});
it('refuses a report that cannot substantiate the exact processing cost',function($amount,$tax,$currency){
    $p=feeProofFixture($this);mockFeeProofGateway($this,$p,feeProofRun(),feeProofCsv($p,$amount,$tax,$currency));
    $this->actingAs($this->owner)->postJson('/api/admin/payments/'.$p->id.'/fee-report')->assertOk()->assertJsonPath('data.status','retry');
    $this->get('/api/admin/payments/'.$p->id.'/fee-report')->assertNotFound();
    expect(\App\Models\StripeFeeReport::first()->extracted_rows)->toBeNull();
})->with([['4.40','0','aud'],['4.40','0.44','usd'],['invalid','0.44','aud']]);
it('polls a pending Stripe report without creating another report',function(){
    $p=feeProofFixture($this);mockFeeProofGateway($this,$p,feeProofRun(['status'=>'pending']));
    $this->actingAs($this->owner)->postJson('/api/admin/payments/'.$p->id.'/fee-report')->assertOk()->assertJsonPath('data.status','pending');
    $this->travel(11)->seconds();
    $this->mock(\App\Services\StripeFeeReportGateway::class,function($mock)use($p){
        $mock->shouldReceive('report')->once()->with('frr_qa')->andReturn(feeProofRun());
        $mock->shouldReceive('contents')->once()->andReturn(feeProofCsv($p));
    });
    $this->postJson('/api/admin/payments/'.$p->id.'/fee-report')->assertOk()->assertJsonPath('data.status','ready');
});
it('shows an honest unavailable state when Stripe does not support sandbox reports',function(){
    $p=feeProofFixture($this);
    $this->mock(\App\Services\StripeProcessingFeeGateway::class,fn($mock)=>$mock->shouldReceive('charge')->once()->andReturn(['created'=>100,'livemode'=>false,'balance_transaction'=>['id'=>$p->processing_cost['balance_transaction_id']]]));
    $this->mock(\App\Services\StripeFeeReportGateway::class,fn($mock)=>$mock->shouldReceive('type')->once()->andThrow(\Stripe\Exception\InvalidRequestException::factory('Report requires live mode.')));
    $this->actingAs($this->owner)->postJson('/api/admin/payments/'.$p->id.'/fee-report')->assertOk()->assertJsonPath('data.status','unavailable');
    $this->get('/api/admin/payments/'.$p->id.'/fee-report')->assertNotFound();
});
it('waits for the report data window instead of requesting an incomplete report',function(){
    $p=feeProofFixture($this);
    $this->mock(\App\Services\StripeProcessingFeeGateway::class,fn($mock)=>$mock->shouldReceive('charge')->once()->andReturn(['created'=>300,'livemode'=>false,'balance_transaction'=>['id'=>$p->processing_cost['balance_transaction_id']]]));
    $this->mock(\App\Services\StripeFeeReportGateway::class,fn($mock)=>$mock->shouldReceive('type')->once()->andReturn(['data_available_start'=>1,'data_available_end'=>200,'livemode'=>false]));
    $this->actingAs($this->owner)->postJson('/api/admin/payments/'.$p->id.'/fee-report')->assertOk()->assertJsonPath('data.status','waiting')->assertJsonPath('data.can_check',false);
});
it('does not expose fee proof or original charge totals outside the authorized scope',function(){
    $p=feeProofFixture($this);
    $other=User::factory()->create(['status'=>'active']);$other->assignRole('provider_admin');
    $this->actingAs($other)->get('/api/admin/payments/'.$p->id.'/processing-cost?download=1&format=pdf')->assertNotFound();
    $this->postJson('/api/admin/payments/'.$p->id.'/fee-report')->assertNotFound();
    $this->get('/api/admin/payments/'.$p->id.'/fee-report')->assertNotFound();
    // A second business receipt on the same charge makes original totals private.
    Payment::withoutEvents(fn()=>Payment::create(['payment_id'=>'FEE-OTHER-PRIVATE','amount'=>100,'currency'=>'QAR','type'=>'full','method'=>'online','status'=>'paid','charge_id'=>$p->charge_id,'user_id'=>$other->id,'financial_context'=>['operator'=>'provider','provider_owner_id'=>$other->id,'business_id'=>99999]]));
    $this->actingAs($this->owner)->getJson('/api/admin/payments/'.$p->id.'/processing-cost')->assertOk()
        ->assertJsonPath('data.report.status','restricted')->assertJsonMissingPath('data.cost.fee_details')->assertJsonMissingPath('data.cost.stripe_fee_minor');
    $this->postJson('/api/admin/payments/'.$p->id.'/fee-report')->assertForbidden();
    $this->get('/api/admin/payments/'.$p->id.'/fee-report')->assertForbidden();
});
it('escapes spreadsheet formulas in extracted source descriptions',function(){
    $p=feeProofFixture($this);mockFeeProofGateway($this,$p,feeProofRun(),str_replace('Stripe processing and conversion fees','=HYPERLINK(1)',feeProofCsv($p)));
    $this->actingAs($this->owner)->postJson('/api/admin/payments/'.$p->id.'/fee-report')->assertOk();
    expect($this->get('/api/admin/payments/'.$p->id.'/fee-report')->streamedContent())->toContain("'=HYPERLINK(1)");
});
it('invalidates a previously downloaded report after the recorded cost changes',function(){
    $p=feeProofFixture($this);mockFeeProofGateway($this,$p,feeProofRun(),feeProofCsv($p));
    $this->actingAs($this->owner)->postJson('/api/admin/payments/'.$p->id.'/fee-report')->assertOk();
    $p->forceFill(['processing_cost'=>array_replace($p->processing_cost,['stripe_fee_minor'=>500])])->saveQuietly();
    $this->get('/api/admin/payments/'.$p->id.'/fee-report')->assertNotFound();
});
it('gives only platform admins the account-wide Stripe invoice links',function(){
    $p=feeProofFixture($this);$admin=User::factory()->create(['status'=>'active']);$admin->assignRole('super_admin');
    $this->actingAs($admin)->getJson('/api/admin/payments/'.$p->id.'/processing-cost')->assertOk()
        ->assertJsonPath('data.stripe_invoices_url','https://dashboard.stripe.com/settings/plans-and-fees/invoice-history');
});

it('never presents QA simulated processing costs as Stripe-issued evidence',function(){
    $p=feeProofFixture($this);
    $p->forceFill(['processing_cost'=>array_replace($p->processing_cost,['source'=>'QA simulation — NOT Stripe API evidence'])])->saveQuietly();
    $this->actingAs($this->owner)->get('/api/admin/payments/'.$p->id.'/processing-cost?download=1&format=pdf')->assertConflict();
    $this->postJson('/api/admin/payments/'.$p->id.'/fee-report')->assertConflict();
    $this->get('/api/admin/payments/'.$p->id.'/fee-report')->assertConflict();
});

it('fetches report contents only from the authenticated Stripe file endpoint',function(){
    config(['preview.enabled'=>false,'services.stripe.secret'=>'sk_test_fee_evidence_fixture']);
    \Illuminate\Support\Facades\Http::preventStrayRequests();
    \Illuminate\Support\Facades\Http::fake(['https://files.stripe.com/v1/files/file_qa/contents'=>\Illuminate\Support\Facades\Http::response('fixture csv')]);
    $contents=app(\App\Services\StripeFeeReportGateway::class)->contents(['id'=>'file_qa','size'=>11,'type'=>'csv','url'=>'https://untrusted.invalid/contents']);
    expect($contents)->toBe('fixture csv');
    \Illuminate\Support\Facades\Http::assertSent(fn($r)=>$r->url()==='https://files.stripe.com/v1/files/file_qa/contents'
        && $r->hasHeader('Authorization','Basic '.base64_encode('sk_test_fee_evidence_fixture:')));
});

it('rejects invalid or oversized report files before using credentials',function($file){
    \Illuminate\Support\Facades\Http::fake();
    try { app(\App\Services\StripeFeeReportGateway::class)->contents($file); $this->fail('Invalid file accepted'); }
    catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) { expect($e->getStatusCode())->toBe(409); }
    \Illuminate\Support\Facades\Http::assertNothingSent();
})->with([
    [['id'=>'../file','size'=>10,'type'=>'csv']],
    [['id'=>'file_qa','size'=>30*1024*1024,'type'=>'csv']],
    [['id'=>'file_qa','size'=>10,'type'=>'pdf']],
]);
