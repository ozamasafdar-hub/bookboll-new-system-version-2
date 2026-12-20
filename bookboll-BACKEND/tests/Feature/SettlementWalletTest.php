<?php

use App\Models\Booking;
use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\BusinessWalletDebt;
use App\Models\Listing;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Models\User;
use App\Models\Venue;
use App\Services\BusinessWalletLedger;
use App\Services\BusinessWalletProcessor;
use App\Services\SettlementWalletLedger;
use App\Services\StripeProcessingFees;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Nnjeim\World\Models\Country;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);
beforeEach(function () {
    config(['business_wallet.settlement_currency' => true, 'business_wallet.processing_fees' => true, 'business_wallet.enabled' => true, 'preview.enabled' => false, 'preview.workspace' => false]);
    foreach (['provider_admin', 'super_admin', 'manager', 'customer'] as $role) {
        Role::findOrCreate($role, 'web');
    }
    $this->owner = User::factory()->create(['status' => 'active']);
    $this->owner->assignRole('provider_admin');
    $this->business = Business::create(['name' => 'QA settlement', 'username' => 'qa-'.uniqid(), 'owner_id' => $this->owner->id, 'status' => 'active']);
    $this->venue = Venue::forceCreate(['name' => 'QA venue', 'status' => 'active', 'business_id' => $this->business->id, 'owner_user_id' => $this->owner->id, 'operator_type' => 'provider', 'currency_override' => 'QAR']);
    $this->listing = Listing::create(['name' => 'QA listing', 'venue_id' => $this->venue->id, 'status' => 'active', 'base_price' => 100, 'capacity' => 10, 'slot_duration' => 60, 'payment_options' => []]);
    $this->ledger = app(BusinessWalletLedger::class);
    $this->fees = app(StripeProcessingFees::class);
    $this->travelTo(CarbonImmutable::parse('2026-11-10 09:30:00', 'UTC'));
});
function settlementBooking($t, array $attributes = [])
{
    return Booking::create($attributes + ['user_id' => $t->owner->id, 'venue_id' => $t->venue->id, 'listing_id' => $t->listing->id, 'date' => now()->addDay()->toDateString(), 'start_time' => '17:00', 'end_time' => '18:00', 'subtotal' => 100, 'total_price' => 100, 'currency' => 'QAR', 'status' => 'pending', 'origin' => 'bookboll_web', 'commission_channel' => 'marketplace', 'commission_effective_pct' => 10, 'commission_fee_minor' => 1000, 'commission_currency' => 'QAR', 'payment_method' => 'online_payment']);
}
function settlementReceipt($b, $amount = 100, $type = 'full')
{
    return Payment::create(['booking_id' => $b->id, 'user_id' => $b->user_id, 'amount' => $amount, 'currency' => $b->currency, 'type' => $type, 'method' => 'online', 'status' => 'paid', 'paid_at' => now(), 'date' => now(), 'charge_id' => 'ch_settlement_'.$b->id, 'payment_id' => 'QA-'.$b->id.'-'.$type]);
}
function settlementCharge($payments, $gross = 4125, $fee = 257, $currency = 'AUD')
{
    $payments = collect($payments);
    $p = $payments->first();
    $total = $payments->sum(fn ($r) => Money::toMinor($r->amount, $r->currency));

    return ['id' => $p->charge_id, 'currency' => strtolower($p->currency), 'amount' => $total, 'paid' => true, 'captured' => true, 'balance_transaction' => ['id' => 'txn_settlement_'.$p->id, 'currency' => strtolower($currency), 'amount' => $gross, 'fee' => $fee, 'net' => $gross - $fee, 'exchange_rate' => $currency === $p->currency ? null : $gross / $total, 'fee_details' => [['amount' => $fee, 'currency' => strtolower($currency), 'type' => 'stripe_fee', 'description' => 'Stripe processing fees']]]];
}
function settlementRefund($b, $p, $by = 'bookboll')
{
    $r = PaymentRefund::create(['source_payment_id' => $p->id, 'requested_by' => $b->user_id, 'charge_id' => $p->charge_id, 'idempotency_key' => uniqid(), 'amount_minor' => Money::toMinor($p->amount, $p->currency), 'currency' => $p->currency, 'status' => 'pending', 'requested_for' => $by, 'reason' => 'requested_by_customer', 'payment_ids' => [$p->id], 'before' => []]);
    $p->forceFill(['payment_refund_id' => $r->id])->saveQuietly();

    return $r;
}

it('shows one net payment and one net refund with an accurate statement balance', function ($by, $refundAmount, $final) {
    $b = settlementBooking($this);
    $p = settlementReceipt($b);
    $this->fees->record(settlementCharge([$p]));
    $w = BusinessWallet::firstOrFail();
    $url = '/api/admin/business-wallets/'.$w->id.'/entries?statement=1';
    $this->actingAs($this->owner)->getJson($url)->assertOk()
        ->assertJsonPath('data.entries.total',1)->assertJsonPath('data.entries.data.0.amount_minor',3455)
        ->assertJsonPath('data.entries.data.0.balance_after_minor',3455)
        ->assertJsonPath('data.entries.data.0.statement_status','Awaiting Stripe confirmation');
    $this->travel(1)->hours();
    $r = settlementRefund($b,$p,$by);
    $r->update(['status'=>'succeeded']);
    $this->ledger->refund($r,'succeeded');
    $before = $w->entries()->get()->toArray();
    $result = $this->getJson($url)->assertOk()->json('data');
    expect($result['entries']['total'])->toBe(2)
        ->and($result['entries']['data'][0]['kind'])->toBe('refund')
        ->and($result['entries']['data'][0]['amount_minor'])->toBe($refundAmount)
        ->and($result['entries']['data'][0]['balance_after_minor'])->toBe($final)
        ->and($result['entries']['data'][1]['amount_minor'])->toBe(3455)
        ->and($result['entries']['data'][1]['statement_status'])->toBe('Refunded')
        ->and($result['balances']['balance_minor'])->toBe($final)
        ->and($w->entries()->get()->toArray())->toBe($before);
    $this->getJson($url.'&state=held')->assertOk()->assertJsonPath('data.entries.total',0);
    $filtered = $this->getJson($url.'&type=refund&search='.$b->booking_id)->assertOk()->json('data.entries');
    expect($filtered['total'])->toBe(1)->and($filtered['data'][0]['balance_after_minor'])->toBe($final);
    $admin = User::factory()->create(['status'=>'active']);$admin->assignRole('super_admin');
    $this->actingAs($admin)->getJson($url)->assertOk()->assertJsonPath('data.entries.data.0.amount_minor',$refundAmount);
})->with([['bookboll',-3712,-257],['provider',-4125,-670]]);

it('returns Bookboll fees on new provider refunds and leaves only actual Stripe costs', function ($state) {
    $b=settlementBooking($this); $p=settlementReceipt($b);
    $this->fees->record(settlementCharge([$p]));
    $w=BusinessWallet::firstOrFail();
    $r=settlementRefund($b,$p,'provider'); $r->update(['policy_version'=>2,'status'=>$state]);
    $this->ledger->refund($r,$state); $before=$w->entries()->count();
    $this->ledger->refund($r,$state);
    expect((int)$w->entries()->sum('amount_minor'))->toBe($state==='failed'?3455:-257)
        ->and($w->entries()->count())->toBe($before)
        ->and($w->entries()->where('type','retained_fee')->exists())->toBeFalse()
        ->and(Payment::where('type','retained_refund_fee')->exists())->toBeFalse();
})->with(['pending','succeeded','failed']);

it('does not debit a provider wallet for a new deposit refund', function () {
    $b=settlementBooking($this,['payment_method'=>'deposit_remaining_on_arrival']); $p=settlementReceipt($b,10,'deposit');
    $this->fees->record(settlementCharge([$p],413,50));
    $r=settlementRefund($b,$p,'provider'); $r->update(['policy_version'=>2,'status'=>'succeeded']);
    $this->ledger->refund($r,'succeeded');
    expect(\App\Models\BusinessWalletEntry::count())->toBe(0)
        ->and(Payment::where('type','retained_refund_fee')->exists())->toBeFalse();
});

it('preserves all net statement movements when a refund fails and funds are restored', function () {
    $b=settlementBooking($this);$p=settlementReceipt($b);$this->fees->record(settlementCharge([$p]));
    $w=BusinessWallet::firstOrFail();$r=settlementRefund($b,$p,'provider');$this->ledger->refund($r,'pending');
    $r->update(['status'=>'failed']);$this->ledger->refund($r,'failed');
    $rows=$this->actingAs($this->owner)->getJson('/api/admin/business-wallets/'.$w->id.'/entries?statement=1')->assertOk()->json('data.entries.data');
    expect($rows)->toHaveCount(3)->and(array_sum(array_column($rows,'amount_minor')))->toBe(3455)
        ->and($rows[0]['kind'])->toBe('refund_reversed')->and($rows[0]['amount_minor'])->toBe(4125)
        ->and($rows[0]['balance_after_minor'])->toBe(3455);
});

it('paginates complete payment groups and keeps balance independent of statement filters', function () {
    $w=$this->ledger->wallet($this->business->id,'AUD');
    for($i=0;$i<28;$i++) {
        $b=settlementBooking($this);$p=settlementReceipt($b);
        $this->ledger->entry($w,'receipt:'.$p->id,'online_payment',10000,now(),['payment_id'=>$p->id,'booking_id'=>$b->id,'channel'=>'site']);
        $this->ledger->entry($w,'fee:'.$p->id,'platform_fee',-1000,now(),['payment_id'=>$p->id,'booking_id'=>$b->id,'channel'=>'site']);
        $this->ledger->entry($w,'processing:'.$p->id,'processing_fee',-200,now(),['payment_id'=>$p->id,'booking_id'=>$b->id,'channel'=>'site']);
    }
    $url='/api/admin/business-wallets/'.$w->id.'/entries?statement=1';
    $this->actingAs($this->owner)->getJson($url)->assertOk()->assertJsonPath('data.entries.total',28)->assertJsonCount(25,'data.entries.data')->assertJsonPath('data.entries.data.0.balance_after_minor',246400);
    $page=$this->getJson($url.'&page=2')->assertOk()->json('data.entries.data');
    expect($page)->toHaveCount(3)->and($page[2]['amount_minor'])->toBe(8800)->and($page[2]['balance_after_minor'])->toBe(8800);
    $this->getJson($url.'&channel=site&search='.$b->booking_id)->assertOk()->assertJsonPath('data.entries.total',1)->assertJsonPath('data.entries.data.0.balance_after_minor',246400);
    $other=Business::create(['name'=>'Another business','username'=>'other-statement','status'=>'active']);
    $foreign=$this->ledger->wallet($other->id,'AUD');
    $this->getJson('/api/admin/business-wallets/'.$foreign->id.'/entries?statement=1')->assertForbidden();
});
it('waits for Stripe then reconciles actual AUD gross, fee, cost and fourteen-day hold', function () {
    $b = settlementBooking($this);
    $p = settlementReceipt($b);
    expect($b->financial_context['wallet_version'])->toBe(2);
    $this->ledger->online($b, [$p->id]);
    $pending = settlementCharge([$p]);
    $pending['balance_transaction'] = null;
    $this->fees->record($pending);
    expect(BusinessWallet::count())->toBe(0)->and(app(SettlementWalletLedger::class)->pending($this->business->id))->toBe(1);
    $charge = settlementCharge([$p]);
    $this->fees->record($charge);
    $this->fees->record($charge);
    $this->fees->record($pending);
    $w = BusinessWallet::firstOrFail();
    expect($w->currency)->toBe('AUD')->and($w->entries()->count())->toBe(3)
        ->and((int) $w->entries()->where('type', 'online_payment')->sum('amount_minor'))->toBe(4125)
        ->and((int) $w->entries()->where('type', 'platform_fee')->sum('amount_minor'))->toBe(-413)
        ->and((int) $w->entries()->where('type', 'processing_fee')->sum('amount_minor'))->toBe(-257)
        ->and($this->ledger->balances($w)['on_hold_minor'])->toBe(3455);
    $this->travelTo(CarbonImmutable::parse('2026-11-24 09:29:59', 'UTC'));
    expect($this->ledger->balances($w)['available_minor'])->toBe(0);
    $this->travelTo(CarbonImmutable::parse('2026-11-24 09:30:00', 'UTC'));
    expect($this->ledger->balances($w)['available_minor'])->toBe(0);
    walletStripePayoutEvidence($w);
    expect($this->ledger->balances($w)['available_minor'])->toBe(3455);
    $this->actingAs($this->owner)->getJson('/api/admin/business-wallets/'.$w->id.'/entries')->assertOk()->assertJsonPath('data.entries.data.0.original_minor_factor', 100);
    $report = $this->getJson('/api/admin/payments/dashboard?report_version=2')->assertOk()->json('data.summary');
    $analytics = $this->getJson('/api/admin/payments/analytics')->assertOk()->json('data.summary');
    expect($report)->toBe($analytics)->and(collect($report)->firstWhere('currency', 'QAR')['provider_received'])->toEqual(83.77);
});
it('conserves cents across two-slot full payments on both surfaces', function ($origin) {
    $a = settlementBooking($this, ['origin' => $origin]);
    $b = settlementBooking($this, ['origin' => $origin]);
    $p = settlementReceipt($a);
    $q = settlementReceipt($b);
    $q->update(['charge_id' => $p->charge_id]);
    $this->fees->record(settlementCharge([$p, $q], 8251, 484));
    $w = BusinessWallet::first();
    expect((int) $w->entries()->where('type', 'online_payment')->sum('amount_minor'))->toBe(8251)
        ->and((int) $w->entries()->where('type', 'platform_fee')->sum('amount_minor'))->toBe(-825)
        ->and((int) $w->entries()->where('type', 'processing_fee')->sum('amount_minor'))->toBe(-484)
        ->and($this->ledger->balances($w)['balance_minor'])->toBe(6942);
})->with(['bookboll_web', 'provider_site']);
it('handles zero-decimal booking and settlement currencies', function ($bookingCurrency, $settlementCurrency, $amount, $gross, $fee, $expected) {
    $b = settlementBooking($this, ['currency' => $bookingCurrency, 'commission_currency' => $bookingCurrency, 'commission_fee_minor' => Money::toMinor($amount / 10, $bookingCurrency), 'total_price' => $amount]);
    $p = settlementReceipt($b, $amount);
    $this->fees->record(settlementCharge([$p], $gross, $fee, $settlementCurrency));
    expect(BusinessWallet::first()->currency)->toBe($settlementCurrency)->and($this->ledger->balances(BusinessWallet::first())['balance_minor'])->toBe($expected);
})->with([['JPY', 'AUD', 1000, 640, 30, 546], ['QAR', 'JPY', 100, 4000, 200, 3400]]);

it('keeps the actual full-payment gateway cost when a booking has zero platform commission', function ($channel, $field) {
    $this->listing->forceFill([$field=>0])->save();
    $quote = \App\Support\CommissionPolicy::quote($this->listing->fresh(), $channel, 10000, 'QAR', 'online');
    expect($quote['fee_minor'])->toBe(0);
    $b = settlementBooking($this,['commission_channel'=>$channel,'commission_effective_pct'=>$quote['effective_rate_pct'],'commission_fee_minor'=>$quote['fee_minor']]);
    $p = settlementReceipt($b);
    $stripe = settlementCharge([$p], 4125, 257);
    $this->fees->record($stripe);
    $this->fees->record($stripe);
    $wallet = BusinessWallet::sole();
    expect((int)$wallet->entries()->where('type','platform_fee')->sum('amount_minor'))->toBe(0)
        ->and((int)$wallet->entries()->where('type','processing_fee')->sum('amount_minor'))->toBe(-257)
        ->and((int)$wallet->entries()->sum('amount_minor'))->toBe(3868);
})->with([['marketplace','commission_rate'],['site','website_commission_rate']]);
it('converts offline debts only once using the next actual matching Stripe exchange rate', function () {
    $old = settlementReceipt(settlementBooking($this));
    $this->actingAs($this->owner);
    request()->merge(['offline_fee_accepted' => true]);
    $b = settlementBooking($this, ['origin' => 'manual_admin']);
    expect(BusinessWalletDebt::count())->toBe(0);
    $b->forceFill(['financial_context'=>array_merge($b->financial_context,['offline_fee_assessed'=>true,'offline_fee_minor'=>Money::percentOf(Money::toMinor($b->total_price,$b->currency),4),'offline_fee_rate'=>4])])->saveQuietly();
    $this->ledger->offline($b);
    expect(BusinessWallet::count())->toBe(0)->and(BusinessWalletDebt::first()->amount_minor)->toBe(400);
    $this->fees->record(settlementCharge([$old]));
    expect(BusinessWalletDebt::first()->wallet_entry_id)->toBeNull();
    $new = settlementReceipt(settlementBooking($this));
    $charge = settlementCharge([$new]);
    $charge['balance_transaction']['exchange_rate'] = 0.41334;
    $this->fees->record($charge);
    $this->fees->record($charge);
    $d = BusinessWalletDebt::first();
    $w = BusinessWallet::first();
    expect((int) $w->entries()->where('type', 'offline_fee')->sum('amount_minor'))->toBe(-165)->and($d->conversion['source_payment_id'])->toBe($new->id)
        ->and($d->conversion['exchange_rate'])->toEqual(0.41334);
    $b->update(['status' => 'cancelled', 'total_price' => 20]);
    $this->ledger->offline($b->fresh());
    $later = settlementReceipt(settlementBooking($this));
    $this->fees->record(settlementCharge([$later], 5000, 100));
    expect($w->entries()->where('type', 'offline_fee')->count())->toBe(1)->and(BusinessWalletDebt::count())->toBe(1)
        ->and(Payment::find($d->charge_record_id)->financial_context['conversion_pending'])->toBeFalse();
});
it('cannot use another business or another original currency to settle a debt', function () {
    $this->actingAs($this->owner);
    request()->merge(['offline_fee_accepted' => true]);
    $b = settlementBooking($this, ['origin' => 'manual_admin']);
    expect(BusinessWalletDebt::count())->toBe(0);
    $b->forceFill(['financial_context'=>array_merge($b->financial_context,['offline_fee_assessed'=>true,'offline_fee_minor'=>Money::percentOf(Money::toMinor($b->total_price,$b->currency),4),'offline_fee_rate'=>4])])->saveQuietly();
    $this->ledger->offline($b);
    $otherCurrency = settlementReceipt(settlementBooking($this, ['currency' => 'USD', 'commission_currency' => 'USD']));
    $this->fees->record(settlementCharge([$otherCurrency]));
    $other = Business::create(['name' => 'Other', 'username' => 'other', 'status' => 'active']);
    $this->venue->forceFill(['business_id' => $other->id])->save();
    $otherBusiness = settlementReceipt(settlementBooking($this));
    $this->fees->record(settlementCharge([$otherBusiness]));
    expect(BusinessWalletDebt::first()->wallet_entry_id)->toBeNull();
    $this->getJson('/api/admin/business-wallets')->assertOk()->assertJsonCount(1, 'data.pending_debts');
});
it('uses a deposit rate for offline conversion without charging its processing fee to the provider', function () {
    $this->actingAs($this->owner);
    request()->merge(['offline_fee_accepted' => true]);
    $b = settlementBooking($this, ['origin' => 'manual_admin']);
    expect(BusinessWalletDebt::count())->toBe(0);
    $b->forceFill(['financial_context'=>array_merge($b->financial_context,['offline_fee_assessed'=>true,'offline_fee_minor'=>Money::percentOf(Money::toMinor($b->total_price,$b->currency),4),'offline_fee_rate'=>4])])->saveQuietly();
    $this->ledger->offline($b);
    $p = settlementReceipt(settlementBooking($this, ['payment_method' => 'deposit_remaining_on_arrival']), 10, 'deposit');
    $this->fees->record(settlementCharge([$p], 413, 52));
    $w = BusinessWallet::first();
    expect($w->currency)->toBe('AUD')->and($w->entries()->count())->toBe(1)->and($this->ledger->balances($w)['balance_minor'])->toBe(-165);
});
it('leaves normal deposits outside the provider wallet', function () {
    $p = settlementReceipt(settlementBooking($this, ['payment_method' => 'deposit_remaining_on_arrival']), 10, 'deposit');
    $this->fees->record(settlementCharge([$p], 413, 52));
    expect(BusinessWallet::count())->toBe(0)->and($p->fresh()->processing_cost['payer'])->toBe('bookboll');
});
it('allocates each multi-slot deposit entirely to Bookboll without exceeding that slot settlement', function () {
    $p = settlementReceipt(settlementBooking($this), 10, 'deposit');
    $q = settlementReceipt(settlementBooking($this), 10, 'deposit');
    $q->update(['charge_id' => $p->charge_id]);
    $this->fees->record(settlementCharge([$p, $q], 825, 72));
    foreach ([$p, $q] as $receipt) {
        $c = $receipt->fresh()->processing_cost;
        expect($c['settlement_bookboll_fee_minor'])->toBe($c['settlement_payment_minor']);
    }
    expect(BusinessWallet::count())->toBe(0);
});
it('keeps actual AUD processing costs after refunds, keeps only provider-requested Bookboll fees and releases failed refunds', function ($by, $net) {
    $b = settlementBooking($this);
    $p = settlementReceipt($b);
    $this->fees->record(settlementCharge([$p]));
    $r = settlementRefund($b, $p, $by);
    $this->ledger->refund($r, 'pending');
    $this->ledger->refund($r, 'pending');
    $w = BusinessWallet::first();
    expect($this->ledger->balances($w)['on_hold_minor'])->toBe(0)->and($this->ledger->balances($w)['available_minor'])->toBe($net);
    $r->update(['status' => 'failed']);
    $this->ledger->refund($r, 'failed');
    expect($this->ledger->balances($w)['on_hold_minor'])->toBe(3455)->and($this->ledger->balances($w)['available_minor'])->toBe(0);
})->with([['provider', -670], ['bookboll', -257]]);
it('applies late settlement after a successful refund and records a retained fee once', function () {
    $b = settlementBooking($this);
    $p = settlementReceipt($b);
    $r = settlementRefund($b, $p, 'provider');
    $r->update(['status' => 'succeeded']);
    $this->ledger->refund($r, 'succeeded');
    expect(BusinessWallet::count())->toBe(0);
    $this->fees->record(settlementCharge([$p]));
    $this->fees->record(settlementCharge([$p]));
    expect($this->ledger->balances(BusinessWallet::first())['balance_minor'])->toBe(-670)
        ->and(Payment::where('type', 'retained_refund_fee')->count())->toBe(1);
});
it('charges a provider-refunded deposit only the original AUD Bookboll allocation', function () {
    $b = settlementBooking($this);
    $p = settlementReceipt($b, 10, 'deposit');
    $r = settlementRefund($b, $p, 'provider');
    $r->update(['status' => 'succeeded']);
    expect(app(SettlementWalletLedger::class)->pending($this->business->id))->toBe(1);
    $this->fees->record(settlementCharge([$p], 413, 52));
    expect($this->ledger->balances(BusinessWallet::first())['balance_minor'])->toBe(-413)
        ->and(BusinessWallet::first()->entries()->where('type', 'processing_fee')->count())->toBe(0);
});
it('reconciles external reversals and recoveries without duplicate debits', function () {
    $p = settlementReceipt(settlementBooking($this));
    $charge = settlementCharge([$p]);
    $this->fees->record($charge);
    $charge['amount_refunded'] = 10000;
    app(BusinessWalletProcessor::class)->reconcile($charge);
    app(BusinessWalletProcessor::class)->reconcile($charge);
    $w = BusinessWallet::first();
    expect($this->ledger->balances($w)['balance_minor'])->toBe(-257)->and($this->ledger->balances($w)['on_hold_minor'])->toBe(0);
    $charge['amount_refunded'] = 0;
    app(BusinessWalletProcessor::class)->reconcile($charge);
    expect($this->ledger->balances($w)['balance_minor'])->toBe(3455);
});
it('reconciles a processor loss after an in-app refund failed or was cancelled', function ($state) {
    $p = settlementReceipt(settlementBooking($this));
    $charge = settlementCharge([$p]);
    $this->fees->record($charge);
    $refund = settlementRefund($p->booking, $p, 'provider');
    $this->ledger->refund($refund, 'pending');
    $refund->update(['status' => $state]);
    $this->ledger->refund($refund, $state);
    $charge['amount_refunded'] = 10000;
    $processor = app(BusinessWalletProcessor::class);
    $processor->reconcile($charge);
    $processor->reconcile($charge);
    $wallet = BusinessWallet::firstOrFail();
    expect($this->ledger->balances($wallet)['balance_minor'])->toBe(-257)
        ->and($this->ledger->balances($wallet)['on_hold_minor'])->toBe(0);
    $report = $this->actingAs($this->owner)->getJson('/api/admin/payments/dashboard?report_version=2')->assertOk()->json('data');
    $qar = collect($report['summary'])->firstWhere('currency', 'QAR');
    // Non-returned AUD 2.57 processing cost remains the provider's expense;
    // reporting uses its original QAR 6.23 allocation, while the wallet uses AUD.
    expect($qar['total_sales'])->toEqual(0)->and($qar['platform_fees'])->toEqual(0)
        ->and($qar['provider_received'])->toEqual(-6.23)->and($qar['refunded'])->toEqual(100);
    $charge['amount_refunded'] = 0;
    $processor->reconcile($charge);
    expect($this->ledger->balances($wallet)['balance_minor'])->toBe(3455);
})->with(['failed', 'canceled']);

it('does not debit a processor loss again when an internal full refund takes over', function () {
    $payment = settlementReceipt(settlementBooking($this));
    $charge = settlementCharge([$payment]);
    $this->fees->record($charge);
    $processor = app(BusinessWalletProcessor::class);
    $dispute = ['id' => 'dp_settlement', 'amount' => 5000, 'status' => 'under_review'];
    $processor->reconcile($charge, $dispute);
    $wallet = BusinessWallet::firstOrFail();
    expect($this->ledger->balances($wallet)['balance_minor'])->toBe(1599);
    $refund = settlementRefund($payment->booking, $payment, 'bookboll');
    $this->ledger->refund($refund, 'pending');
    expect($this->ledger->balances($wallet)['balance_minor'])->toBe(-257);
    $refund->update(['status' => 'failed']);
    $this->ledger->refund($refund, 'failed');
    expect($this->ledger->balances($wallet)['balance_minor'])->toBe(1599);
    $dispute['status'] = 'lost';
    $processor->reconcile($charge, $dispute);
    expect($this->ledger->balances($wallet)['balance_minor'])->toBe(1599);
    $dispute['status'] = 'won';
    $processor->reconcile($charge, $dispute);
    $processor->reconcile($charge, $dispute);
    expect($this->ledger->balances($wallet)['balance_minor'])->toBe(3455);
});

it('does not label an unresolved refund as completed in the wallet statement', function ($state) {
    $p = settlementReceipt(settlementBooking($this));
    $this->fees->record(settlementCharge([$p]));
    $refund = settlementRefund($p->booking, $p);
    $refund->update(['status' => $state]);
    $this->ledger->refund($refund, $state);
    $wallet = BusinessWallet::firstOrFail();
    $this->actingAs($this->owner)->getJson('/api/admin/business-wallets/'.$wallet->id.'/entries?statement=1&type=refund')
        ->assertOk()->assertJsonPath('data.entries.data.0.statement_status', 'Pending');
})->with(['pending', 'submitting', 'unknown', 'requires_action']);

it('uses Stripe minor-unit exchange multipliers for zero-decimal offline fees', function ($bookingCurrency, $walletCurrency, $total, $gross, $rate, $expected) {
    $this->actingAs($this->owner);
    request()->merge(['offline_fee_accepted' => true]);
    $attrs = ['currency' => $bookingCurrency, 'commission_currency' => $bookingCurrency,
        'total_price' => $total, 'subtotal' => $total, 'commission_fee_minor' => Money::toMinor($total / 10, $bookingCurrency)];
    $b = settlementBooking($this, ['origin' => 'manual_admin'] + $attrs);
    expect(BusinessWalletDebt::count())->toBe(0);
    $b->forceFill(['financial_context'=>array_merge($b->financial_context,['offline_fee_assessed'=>true,'offline_fee_minor'=>Money::percentOf(Money::toMinor($b->total_price,$b->currency),4),'offline_fee_rate'=>4])])->saveQuietly();
    $this->ledger->offline($b);
    $payment = settlementReceipt(settlementBooking($this, $attrs), $total);
    $charge = settlementCharge([$payment], $gross, 0, $walletCurrency);
    $charge['balance_transaction']['exchange_rate'] = $rate;
    $this->fees->record($charge);
    expect(BusinessWalletDebt::firstOrFail()->conversion['amount_minor'])->toBe($expected);
})->with([['JPY', 'AUD', 1000, 640, 0.64, 26], ['QAR', 'JPY', 100, 4000, 0.4, 160]]);
it('blocks monthly payout until pending offline fees are converted, then snapshots the receiving bank', function () {
    $p = settlementReceipt(settlementBooking($this));
    $this->fees->record(settlementCharge([$p]));
    $w = BusinessWallet::first();
    $w->update(['bank_details' => ['country' => 'AU', 'account' => '12345678']]);
    $this->travelTo(CarbonImmutable::parse('2026-11-30', 'UTC'));
    $this->actingAs($this->owner);
    request()->merge(['offline_fee_accepted' => true]);
    $b = settlementBooking($this, ['origin' => 'manual_admin']);
    expect(BusinessWalletDebt::count())->toBe(0);
    $b->forceFill(['financial_context'=>array_merge($b->financial_context,['offline_fee_assessed'=>true,'offline_fee_minor'=>Money::percentOf(Money::toMinor($b->total_price,$b->currency),4),'offline_fee_rate'=>4])])->saveQuietly();
    $this->ledger->offline($b);
    $this->travelTo(CarbonImmutable::parse('2026-12-01', 'UTC'));
    expect($this->ledger->requestMonthEnd($w))->toBeNull();
    $next = settlementReceipt(settlementBooking($this), 10, 'deposit');
    $this->fees->record(settlementCharge([$next], 413, 52));
    walletStripePayoutEvidence($w, '2026-11-25 12:00:00 UTC', [$p->id]);
    $payout = $this->ledger->requestMonthEnd($w);
    expect($payout->amount_minor)->toBe(3290)->and($payout->bank_snapshot['account'])->toBe('12345678');
    $w->update(['bank_details' => ['country' => 'AU', 'account' => '87654321']]);
    expect($payout->fresh()->bank_snapshot['account'])->toBe('12345678');
});
it('saves an encrypted owner-only bank profile before Stripe determines wallet currency', function () {
    Country::create(['name' => 'Australia', 'iso2' => 'AU', 'iso3' => 'AUS', 'phone_code' => '61', 'region' => 'Oceania', 'subregion' => 'Australia and New Zealand', 'status' => 1]);
    $bank = ['country' => 'AU', 'bank_name' => 'QA Bank', 'holder' => 'QA Business', 'account' => '123456789', 'routing' => '062000'];
    $url = '/api/admin/business-wallet-banks/'.$this->business->id;
    $body = ['bank' => $bank, 'confirmed' => true, 'auto_payout' => true];
    $this->actingAs($this->owner)->putJson($url, $body)->assertOk();
    expect(BusinessWallet::count())->toBe(0)->and(DB::table('businesses')->where('id', $this->business->id)->value('wallet_bank_profile'))->not->toContain('123456789');
    $this->getJson('/api/admin/business-wallets')->assertOk()->assertDontSee('123456789');
    $p = settlementReceipt(settlementBooking($this));
    $this->fees->record(settlementCharge([$p]));
    expect(BusinessWallet::first()->currency)->toBe('AUD')->and(BusinessWallet::first()->bank_details['account'])->toBe('123456789');
    $admin = User::factory()->create(['status' => 'active']);
    $admin->assignRole('super_admin');
    $this->actingAs($admin)->putJson($url, $body)->assertForbidden();
    $other = User::factory()->create(['status' => 'active']);
    $other->assignRole('provider_admin');
    Business::create(['name'=>'Separate wallet', 'username'=>'other-wallet-owner', 'owner_id'=>$other->id, 'status'=>'active']);
    $this->actingAs($other)->putJson($url, $body)->assertForbidden();
    $this->getJson('/api/admin/business-wallets')->assertOk()->assertJsonCount(0, 'data.pending_debts');
});
it('does not convert previously recorded wallet credits when the policy changes', function () {
    config(['business_wallet.settlement_currency' => false]);
    $b = settlementBooking($this);
    $p = settlementReceipt($b);
    config(['business_wallet.settlement_currency' => true]);
    $this->ledger->online($b,[$p->id]);
    $this->fees->record(settlementCharge([$p]));
    expect(BusinessWallet::first()->currency)->toBe('QAR')->and($this->ledger->balances(BusinessWallet::first())['balance_minor'])->toBe(8377);
});

it('links a booking only to a wallet the account can view', function () {
    $booking=settlementBooking($this);$payment=settlementReceipt($booking);
    $this->fees->record(settlementCharge([$payment]));$wallet=BusinessWallet::firstOrFail();
    $url='/api/admin/business-wallets/for-booking/'.$booking->id;
    $this->actingAs($this->owner)->getJson($url)->assertOk()->assertJsonPath('data.wallet.id',$wallet->id);
    $otherOwner=User::factory()->create(['status'=>'active']);$otherOwner->assignRole('provider_admin');
    Business::create(['name'=>'Unrelated business','username'=>'unrelated-links','owner_id'=>$otherOwner->id,'status'=>'active']);
    $this->actingAs($otherOwner)->getJson($url)->assertOk()->assertJsonPath('data.wallet',null);
    $admin=User::factory()->create(['status'=>'active']);$admin->assignRole('super_admin');
    $this->actingAs($admin)->getJson($url)->assertOk()->assertJsonPath('data.wallet.business_id',$this->business->id);
    $noWallet=settlementBooking($this);
    $this->getJson('/api/admin/business-wallets/for-booking/'.$noWallet->id)->assertOk()->assertJsonPath('data.wallet',null);
});


it('presents a provider customer payment once with its fees and reconciled net earnings', function () {
    $b=settlementBooking($this);$p=settlementReceipt($b);
    $this->fees->record(settlementCharge([$p],10000,300,'QAR'));
    $url='/api/admin/payments/dashboard?report_version=2&presentation=payments';
    $this->actingAs($this->owner)->getJson($url)->assertOk()->assertJsonPath('data.presentation','payments')
        ->assertJsonPath('data.payments.total',1)->assertJsonPath('data.payments.data.0.amount',100)
        ->assertJsonPath('data.payments.data.0.fee_amount',10)->assertJsonPath('data.payments.data.0.processing_amount',3)
        ->assertJsonPath('data.payments.data.0.net_amount',87)->assertJsonPath('data.summary.0.provider_received',87);
    $this->getJson($url.'&amount_min=99&method=online')->assertOk()->assertJsonPath('data.payments.total',1)
        ->assertJsonPath('data.summary.0.provider_received',87);
    $this->getJson($url.'&amount_min=101')->assertOk()->assertJsonPath('data.payments.total',0);
    $this->getJson('/api/admin/payments/'.$p->id.'/details')->assertOk()
        ->assertJsonPath('data.provider_payment.amount',100)->assertJsonPath('data.provider_payment.net_amount',87);
    $this->getJson('/api/admin/payments/analytics?presentation=payments&amount_min=99&method=online')->assertOk()
        ->assertJsonPath('data.summary.0.provider_received',87);
    $w=BusinessWallet::firstOrFail();
    $this->getJson('/api/admin/business-wallets/'.$w->id.'/entries?statement=1')->assertOk()
        ->assertJsonPath('data.statement_summary.money_in_minor',8700)->assertJsonPath('data.statement_summary.money_out_minor',0)
        ->assertJsonPath('data.statement_summary.net_minor',8700);
});

it('excludes Bookboll deposits from provider payments and keeps arrival collections', function () {
    $b=settlementBooking($this,['payment_method'=>'deposit_remaining_on_arrival']);
    $p=settlementReceipt($b,10,'deposit');$this->fees->record(settlementCharge([$p],1000,100,'QAR'));
    $arrival=Payment::withoutEvents(fn()=>Payment::create(['booking_id'=>$b->id,'user_id'=>$b->user_id,'type'=>'remaining','amount'=>90,'currency'=>'QAR','method'=>'cash','status'=>'pending','date'=>now(),'payment_id'=>'QA-arrival','financial_context'=>$b->financial_context]));
    $data=$this->actingAs($this->owner)->getJson('/api/admin/payments/dashboard?report_version=2&presentation=payments')->assertOk()->json('data');
    expect($data['payments']['total'])->toBe(1)->and((float)$data['summary'][0]['provider_received'])->toBe(0.0)
        ->and((float)$data['summary'][0]['provider_pending'])->toBe(90.0);
    $deposit=collect($data['payments']['data'])->firstWhere('method','online');
    expect($deposit)->toBeNull();
    $this->getJson('/api/admin/payments/analytics?presentation=payments')->assertOk()->assertJsonPath('data.summary.0.provider_pending',90)->assertJsonPath('data.summary.0.provider_received_online',0);
    $this->getJson('/api/admin/payments/'.$p->id.'/details')->assertOk()->assertJsonCount(1,'data.provider_payments');
    $arrival->update(['status'=>'paid']);
    $this->getJson('/api/admin/payments/dashboard?report_version=2&presentation=payments&refresh=1&method=cash')->assertOk()
        ->assertJsonPath('data.payments.total',1)->assertJsonPath('data.payments.data.0.net_amount',90);
});

it('folds same-day staff booking charges into customer payments without losing fees to method filters', function () {
    $b=settlementBooking($this,['origin'=>'manual_admin','payment_method'=>'cash_on_arrival']);
    $p=Payment::withoutEvents(fn()=>Payment::create(['booking_id'=>$b->id,'user_id'=>$b->user_id,'type'=>'full','amount'=>100,'currency'=>'QAR','method'=>'cash','status'=>'paid','date'=>now(),'paid_at'=>now(),'payment_id'=>'QA-cash','financial_context'=>$b->financial_context]));
    Payment::withoutEvents(fn()=>Payment::create(['user_id'=>$b->user_id,'type'=>'offline_fee','source_type'=>'wallet_fee','amount'=>3,'currency'=>'QAR','method'=>'wallet','status'=>'paid','date'=>now(),'paid_at'=>now(),'payment_id'=>'QA-offline-fee','financial_context'=>array_merge($b->financial_context,['wallet_charge'=>true,'wallet_booking_id'=>$b->id,'booking_ref'=>$b->booking_id])]));
    $this->actingAs($this->owner)->getJson('/api/admin/payments/dashboard?report_version=2&presentation=payments&method=cash')->assertOk()
        ->assertJsonPath('data.payments.total',1)->assertJsonPath('data.payments.data.0.amount',100)
        ->assertJsonPath('data.payments.data.0.fee_amount',3)->assertJsonPath('data.payments.data.0.net_amount',97)
        ->assertJsonPath('data.summary.0.provider_received',97);
    $this->getJson('/api/admin/payments/'.$p->id.'/details')->assertOk()->assertJsonPath('data.provider_payment.net_amount',97);
});

it('shows filtered wallet movements across all pages without changing the current balance', function () {
    $b=settlementBooking($this);$p=settlementReceipt($b);$this->fees->record(settlementCharge([$p],10000,300,'QAR'));
    $w=BusinessWallet::firstOrFail();$this->travel(1)->days();
    $refund=settlementRefund($b,$p,'bookboll');$refund->update(['status'=>'succeeded']);$this->ledger->refund($refund,'succeeded');
    $p->forceFill(['status'=>'refunded'])->saveQuietly();
    $url='/api/admin/business-wallets/'.$w->id.'/entries?statement=1';
    $this->actingAs($this->owner)->getJson($url)->assertOk()->assertJsonPath('data.statement_summary.money_in_minor',8700)
        ->assertJsonPath('data.statement_summary.money_out_minor',9000)->assertJsonPath('data.statement_summary.net_minor',-300)
        ->assertJsonPath('data.balances.balance_minor',-300);
    $this->getJson($url.'&type=refund&payment_id='.$p->id)->assertOk()->assertJsonPath('data.statement_summary.count',1)
        ->assertJsonPath('data.statement_summary.money_in_minor',0)->assertJsonPath('data.statement_summary.money_out_minor',9000)
        ->assertJsonPath('data.entries.data.0.balance_after_minor',-300)->assertJsonPath('data.balances.balance_minor',-300);
    $this->getJson($url.'&payment_id=999999')->assertOk()->assertJsonPath('data.statement_summary.count',0);
    $this->getJson('/api/admin/payments/dashboard?report_version=2&presentation=payments&refresh=1')->assertOk()
        ->assertJsonPath('data.payments.total',1)->assertJsonPath('data.payments.data.0.refunded_amount',100)
        ->assertJsonPath('data.payments.data.0.net_amount',-3)->assertJsonPath('data.summary.0.provider_received',-3);
});


it('keeps shared checkout totals exact while listing filters show only their matching part', function () {
    $b1=settlementBooking($this);$p1=settlementReceipt($b1);
    $second=Listing::create(['name'=>'Second listing','venue_id'=>$this->venue->id,'status'=>'active','base_price'=>100,'capacity'=>10,'slot_duration'=>60,'payment_options'=>[]]);
    $b2=settlementBooking($this,['listing_id'=>$second->id]);$p2=settlementReceipt($b2);
    $p2->forceFill(['charge_id'=>$p1->charge_id])->saveQuietly();
    $this->fees->record(settlementCharge([$p1,$p2],20000,600,'QAR'));
    $url='/api/admin/payments/dashboard?report_version=2&presentation=payments';
    $this->actingAs($this->owner)->getJson($url)->assertOk()->assertJsonPath('data.payments.total',1)
        ->assertJsonPath('data.payments.data.0.amount',200)->assertJsonPath('data.payments.data.0.net_amount',174)
        ->assertJsonPath('data.payments.data.0.booking_count',2)->assertJsonPath('data.payments.data.0.partial',false);
    $this->getJson($url.'&listing_id='.$second->id)->assertOk()->assertJsonPath('data.payments.total',1)
        ->assertJsonPath('data.payments.data.0.amount',100)->assertJsonPath('data.payments.data.0.net_amount',87)
        ->assertJsonPath('data.payments.data.0.partial',true)->assertJsonPath('data.summary.0.provider_received',87);
    $this->getJson('/api/admin/payments/'.$p1->id.'/details')->assertOk()
        ->assertJsonPath('data.provider_payment.amount',200)->assertJsonPath('data.provider_payment.net_amount',174);
    $other=User::factory()->create(['status'=>'active']);$other->assignRole('provider_admin');
    Business::create(['name'=>'Other provider','username'=>'other-provider-projection','owner_id'=>$other->id,'status'=>'active']);
    $this->actingAs($other)->getJson('/api/admin/payments/'.$p1->id.'/details')->assertNotFound();
    $this->getJson($url)->assertOk()->assertJsonPath('data.payments.total',0);
});

it('retains provider-requested refund fees in the payment breakdown and wallet', function () {
    $b=settlementBooking($this);$p=settlementReceipt($b);$this->fees->record(settlementCharge([$p],10000,300,'QAR'));
    $r=settlementRefund($b,$p,'provider');$r->update(['status'=>'succeeded']);$this->ledger->refund($r,'succeeded');
    $p->forceFill(['status'=>'refunded'])->saveQuietly();
    $this->actingAs($this->owner)->getJson('/api/admin/payments/dashboard?report_version=2&presentation=payments&refresh=1')->assertOk()
        ->assertJsonPath('data.payments.total',1)->assertJsonPath('data.payments.data.0.refunded_amount',100)
        ->assertJsonPath('data.payments.data.0.fee_amount',10)->assertJsonPath('data.payments.data.0.net_amount',-13);
    $this->getJson('/api/admin/payments/'.$p->id.'/details')->assertOk()->assertJsonPath('data.provider_payment.net_amount',-13);
    $w=BusinessWallet::firstOrFail();
    $this->getJson('/api/admin/business-wallets/'.$w->id.'/entries?statement=1')->assertOk()
        ->assertJsonPath('data.statement_summary.net_minor',-1300)->assertJsonPath('data.balances.balance_minor',-1300);
});

it('includes every retained fee when opening either booking in a refunded shared checkout', function () {
    $b1=settlementBooking($this);$p1=settlementReceipt($b1);
    $b2=settlementBooking($this);$p2=settlementReceipt($b2);
    $p2->forceFill(['charge_id'=>$p1->charge_id])->saveQuietly();
    $this->fees->record(settlementCharge([$p1,$p2],20000,600,'QAR'));
    $r=settlementRefund($b1,$p1,'provider');
    $r->update(['status'=>'succeeded','amount_minor'=>20000,'payment_ids'=>[$p1->id,$p2->id]]);
    $p2->forceFill(['payment_refund_id'=>$r->id])->saveQuietly();
    $this->ledger->refund($r,'succeeded');
    foreach ([$p1,$p2] as $p) $p->forceFill(['status'=>'refunded'])->saveQuietly();
    $this->actingAs($this->owner)->getJson('/api/admin/payments/dashboard?report_version=2&presentation=payments')->assertOk()
        ->assertJsonPath('data.payments.total',1)->assertJsonPath('data.payments.data.0.refunded_amount',200)
        ->assertJsonPath('data.payments.data.0.fee_amount',20)->assertJsonPath('data.payments.data.0.net_amount',-26);
    foreach ([$p1,$p2] as $p) {
        $this->getJson('/api/admin/payments/'.$p->id.'/details')->assertOk()
            ->assertJsonPath('data.provider_payment.amount',200)->assertJsonPath('data.provider_payment.fee_amount',20)
            ->assertJsonPath('data.provider_payment.net_amount',-26)->assertJsonPath('data.provider_payment.booking_count',2);
    }
    $w=BusinessWallet::firstOrFail();
    $this->getJson('/api/admin/business-wallets/'.$w->id.'/entries?statement=1')->assertOk()
        ->assertJsonPath('data.statement_summary.net_minor',-2600)->assertJsonPath('data.balances.balance_minor',-2600);
});

it('keeps deposit refund charges in the wallet without showing Bookboll deposits in provider online earnings', function () {
    $b=settlementBooking($this,['payment_method'=>'deposit_remaining_on_arrival']);
    $p=settlementReceipt($b,10,'deposit');$this->fees->record(settlementCharge([$p],1000,100,'QAR'));
    Payment::withoutEvents(fn()=>Payment::create(['booking_id'=>$b->id,'user_id'=>$b->user_id,'type'=>'remaining','amount'=>90,'currency'=>'QAR','method'=>'cash','status'=>'paid','paid_at'=>now(),'date'=>now(),'payment_id'=>'QA-refunded-deposit-arrival','financial_context'=>$b->financial_context]));
    $r=settlementRefund($b,$p,'provider');$r->update(['status'=>'succeeded']);$this->ledger->refund($r,'succeeded');
    $p->forceFill(['status'=>'refunded'])->saveQuietly();
    $this->actingAs($this->owner)->getJson('/api/admin/payments/dashboard?report_version=2&presentation=payments&method=online')->assertOk()
        ->assertJsonPath('data.payments.total',0);
    $this->getJson('/api/admin/payments/dashboard?report_version=2&presentation=payments&method=cash')->assertOk()
        ->assertJsonPath('data.payments.total',1)->assertJsonPath('data.payments.data.0.net_amount',90);
    $this->getJson('/api/admin/payments/'.$p->id.'/details')->assertOk()
        ->assertJsonPath('data.provider_payment',null)->assertJsonCount(1,'data.provider_payments');
    $w=BusinessWallet::firstOrFail();
    $this->getJson('/api/admin/business-wallets/'.$w->id.'/entries?statement=1')->assertOk()->assertJsonPath('data.balances.balance_minor',-1000);
});


it('shows refund initiator and staff submitter consistently in payment and wallet evidence', function ($initiator) {
    $admin=User::factory()->create(['name'=>'QA refund operator','status'=>'active']);$admin->assignRole('super_admin');
    $b=settlementBooking($this);$p=settlementReceipt($b);$this->fees->record(settlementCharge([$p]));
    $r=settlementRefund($b,$p,$initiator);$r->update(['requested_by'=>$admin->id,'status'=>'succeeded','receipt_url'=>'https://pay.stripe.com/receipts/qa-refund']);
    $this->ledger->refund($r,'succeeded');$p->forceFill(['status'=>'refunded'])->saveQuietly();
    $w=BusinessWallet::firstOrFail();
    foreach ([$this->owner,$admin] as $actor) {
        $this->actingAs($actor)->getJson('/api/admin/payments/'.$p->id.'/details')->assertOk()
            ->assertJsonPath('data.refund.requested_for',$initiator)->assertJsonPath('data.refund.submitted_by','QA refund operator')
            ->assertJsonPath('data.refund.receipt_url','https://pay.stripe.com/receipts/qa-refund');
        $this->getJson('/api/admin/business-wallets/'.$w->id.'/entries?statement=1&type=refund')->assertOk()
            ->assertJsonPath('data.entries.data.0.refund.requested_for',$initiator)
            ->assertJsonPath('data.entries.data.0.refund.submitted_by','QA refund operator');
    }
    $view=(new \ReflectionClass(\App\Services\BookingService::class))->newInstanceWithoutConstructor();
    $method=new \ReflectionMethod($view,'mapDashboardPayment');
    expect($method->invoke($view,$p->fresh())['refund']['submitted_by'])->toBe('QA refund operator');
})->with(['provider','bookboll']);

it('returns pending offline fees and settlement work before the first settled wallet exists', function () {
    $b=settlementBooking($this,['origin'=>'manual_admin','payment_method'=>'cash_on_arrival']);
    $b->forceFill(['financial_context'=>array_merge($b->financial_context,['offline_fee_minor'=>300,'offline_fee_rate'=>3])])->saveQuietly();
    app(SettlementWalletLedger::class)->offline($b);
    $online=settlementBooking($this);$p=settlementReceipt($online);
    $charge=settlementCharge([$p]);$charge['balance_transaction']=null;$this->fees->record($charge);
    expect(BusinessWallet::count())->toBe(0);
    $data=$this->actingAs($this->owner)->getJson('/api/admin/business-wallets')->assertOk()->json('data');
    expect($data['wallets'])->toBeEmpty()->and($data['pending_debts'])->toHaveCount(1)
        ->and($data['pending_debts'][0]['booking_id'])->toBe($b->id)->and($data['pending_debts'][0]['amount_minor'])->toBe(300)
        ->and($data['pending_settlements'])->toHaveCount(1)->and($data['pending_settlements'][0]['payment_id'])->toBe($p->id);
    $other=User::factory()->create(['status'=>'active']);$other->assignRole('provider_admin');
    Business::create(['name'=>'Other wallet','username'=>'other-pending-wallet','owner_id'=>$other->id,'status'=>'active']);
    $this->actingAs($other)->getJson('/api/admin/business-wallets')->assertOk()->assertJsonCount(0,'data.pending_debts')->assertJsonCount(0,'data.pending_settlements');
});

it('separates payouts awaiting approval, transfers processing and amounts already sent', function () {
    $w=$this->ledger->wallet($this->business->id,'AUD');
    $this->ledger->entry($w,'qa-stage-credit','adjustment',10000,now());
    $waiting=$w->payouts()->create(['cycle'=>'2026-08','amount_minor'=>1000,'bank_snapshot'=>[]]);
    $processing=$w->payouts()->create(['cycle'=>'2026-09','amount_minor'=>2000,'bank_snapshot'=>[]]);
    \App\Models\ProviderWiseTransfer::create(['payout_id'=>$processing->id,'request_key'=>(string)\Illuminate\Support\Str::uuid(),
        'status'=>'processing','bank_snapshot'=>[],'profile_id'=>1,'balance_id'=>1,'debit_minor'=>2000,'created_by'=>$this->owner->id,'submitted_at'=>now()]);
    $w->payouts()->create(['cycle'=>'2026-07','amount_minor'=>3000,'bank_snapshot'=>[],'status'=>'paid','paid_at'=>now()]);
    $w->payouts()->create(['cycle'=>'2026-06','amount_minor'=>500,'bank_snapshot'=>[],'status'=>'cancelled']);
    $this->actingAs($this->owner)->getJson('/api/admin/business-wallets/'.$w->id.'/entries?statement=1')->assertOk()
        ->assertJsonPath('data.balances.payout_review_minor',1000)->assertJsonPath('data.balances.payout_processing_minor',2000)
        ->assertJsonPath('data.balances.payout_sent_minor',3000)->assertJsonPath('data.balances.awaiting_payout_minor',3000)
        ->assertJsonPath('data.balances.available_minor',7000)->assertJsonPath('data.balances.month_end_minor',7000);
});
