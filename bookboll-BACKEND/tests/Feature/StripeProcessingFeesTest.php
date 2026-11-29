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
