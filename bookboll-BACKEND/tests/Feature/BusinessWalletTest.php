<?php

use App\Models\Booking;
use App\Models\Business;
use App\Models\BusinessMembership;
use App\Models\BusinessWallet;
use App\Models\BusinessWalletEntry;
use App\Models\Listing;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Models\User;
use App\Models\Venue;
use App\Models\WalletTransaction;
use App\Services\BusinessWalletLedger;
use App\Services\BusinessWalletProcessor;
use App\Services\CustomerGameService;
use App\Services\ProviderStripeService;
use App\Services\StripeRefundGateway;
use App\Services\StripeService;
use App\Support\PaymentReportRules;
use App\Support\PaymentReportTotals;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Nnjeim\World\Models\Country;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(RefreshDatabase::class);
beforeEach(function () {
    config(['business_wallet.settlement_currency'=>false]);
    config(['business_wallet.processing_fees'=>false]);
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
function walletBooking($t, array $attributes = [])
{
    return Booking::create($attributes + ['user_id' => $t->owner->id, 'venue_id' => $t->venue->id, 'listing_id' => $t->listing->id,
        'date' => now()->addDay()->toDateString(), 'start_time' => '17:00', 'end_time' => '18:00', 'subtotal' => 100, 'total_price' => 100, 'currency' => 'QAR', 'status' => 'pending',
        'origin' => 'bookboll_web', 'commission_channel' => 'marketplace', 'commission_effective_pct' => 10, 'commission_fee_minor' => 1000, 'commission_currency' => 'QAR', 'payment_method' => 'online_payment']);
}
function walletReceipt($b, $amount = 100, $type = 'full')
{
    return Payment::create(['booking_id' => $b->id, 'user_id' => $b->user_id, 'amount' => $amount, 'currency' => 'QAR', 'type' => $type, 'method' => 'online', 'status' => 'paid', 'paid_at' => now(), 'date' => now(), 'charge_id' => 'ch_qa_'.$b->id, 'payment_id' => 'QA-'.$b->id.'-'.$type]);
}
function walletRefund($b, $p, $requested = 'bookboll')
{
    return PaymentRefund::create(['source_payment_id' => $p->id, 'requested_by' => $b->user_id, 'charge_id' => $p->charge_id, 'idempotency_key' => uniqid(), 'amount_minor' => (int) round($p->amount * 100), 'currency' => 'QAR', 'status' => 'pending', 'requested_for' => $requested, 'reason' => 'requested_by_customer', 'payment_ids' => [$p->id], 'before' => []]);
}

it('batches directory display balances with exact ledger parity and constant query count', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-06 09:00:00', 'UTC'));
    $wallets = collect();
    foreach (range(1,4) as $n) {
        $business = Business::create(['name'=>'Directory '.$n,'username'=>'directory-'.$n,'owner_id'=>User::factory()->create()->id,'status'=>'active']);
        $wallet = $this->ledger->wallet($business->id, 'AUD');
        $wallet->entries()->create(['event_key'=>'directory-credit-'.$n,'description'=>'Cleared receipt','type'=>'online_payment','amount_minor'=>10000,'available_at'=>now()->subDay(),'stripe_settlement_required'=>false,'metadata'=>['settlement_version'=>2]]);
        $wallet->entries()->create(['event_key'=>'directory-refund-'.$n,'description'=>'Refund','type'=>'refund','amount_minor'=>-$n*1000,'available_at'=>now()->subDay(),'stripe_settlement_required'=>false]);
        $wallet->entries()->create(['event_key'=>'directory-held-'.$n,'description'=>'Pending receipt','type'=>'online_payment','amount_minor'=>2100,'available_at'=>now()->addDay(),'stripe_settlement_required'=>false]);
        $wallet->payouts()->create(['cycle'=>'2026-11','amount_minor'=>1500,'status'=>'pending','bank_snapshot'=>[]]);
        $wallets->push($wallet);
    }
    $models = BusinessWallet::whereIn('id',$wallets->pluck('id'))->get();
    DB::enableQueryLog(); DB::flushQueryLog();
    $summaries = app(\App\Services\BusinessWalletDirectory::class)->summaries($models);
    expect(count(DB::getQueryLog()))->toBe(2);
    DB::disableQueryLog();
    foreach ($models as $wallet) {
        $expected = \Illuminate\Support\Arr::only($this->ledger->balances($wallet), ['month_end_minor','under_process_minor','awaiting_payout_minor']);
        expect($summaries[$wallet->id]['balances'])->toBe($expected)->and($summaries[$wallet->id]['basis'])->toBe('stripe_settlement');
    }
});

it('limits selected wallet reads to the authorized business while preserving the selector', function () {
    $first = $this->ledger->wallet($this->business->id, 'AUD');
    $other = Business::create(['name'=>'Other wallet','username'=>'other-wallet','owner_id'=>User::factory()->create()->id,'status'=>'active']);
    $this->ledger->wallet($other->id, 'AUD');
    $admin = User::factory()->create(['status'=>'active']); $admin->assignRole('super_admin');
    $this->actingAs($admin)->getJson('/api/admin/business-wallets?business_id='.$this->business->id)->assertOk()
        ->assertJsonCount(2,'data.businesses')->assertJsonCount(1,'data.wallets')->assertJsonPath('data.wallets.0.id',$first->id);
    $this->actingAs($this->owner)->getJson('/api/admin/business-wallets?business_id='.$other->id)->assertNotFound();
});

it('keeps directory Stripe clearing and failed payout holds identical to ledger balances', function () {
    $booking = walletBooking($this);
    $receipt = walletReceipt($booking);
    $this->ledger->online($booking, [$receipt->id]);
    $wallet = BusinessWallet::firstOrFail();
    $models = BusinessWallet::whereKey($wallet->id)->get();
    $check = function () use ($wallet,$models) {
        $summary = app(\App\Services\BusinessWalletDirectory::class)->summaries($models)[$wallet->id]['balances'];
        expect($summary)->toBe(\Illuminate\Support\Arr::only($this->ledger->balances($wallet), ['month_end_minor','under_process_minor','awaiting_payout_minor']));
        return $summary;
    };
    expect($check()['under_process_minor'])->toBe(9000);
    walletStripePayoutEvidence($wallet);
    expect($check()['month_end_minor'])->toBe(9000);
    DB::table('stripe_wallet_payouts')->update(['status'=>'failed']);
    expect($check()['under_process_minor'])->toBe(9000)->and($check()['month_end_minor'])->toBe(0);
});
it('credits each receipt once and releases only after confirmed Stripe payout', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-10 09:30:00', 'UTC'));
    $b = walletBooking($this);
    $p = walletReceipt($b);
    $this->ledger->online($b, [$p->id]);
    $this->ledger->online($b, [$p->id]);
    $w = BusinessWallet::firstOrFail();
    expect($w->entries()->count())->toBe(2)->and($this->ledger->balances($w)['on_hold_minor'])->toBe(9000)->and($this->ledger->balances($w)['available_minor'])->toBe(0);
    $this->travelTo(CarbonImmutable::parse('2026-11-24 09:29:59', 'UTC'));
    expect($this->ledger->balances($w)['available_minor'])->toBe(0);
    $this->travelTo(CarbonImmutable::parse('2026-11-24 09:30:00', 'UTC'));
    expect($this->ledger->balances($w)['available_minor'])->toBe(0);
    walletStripePayoutEvidence($w);
    expect($this->ledger->balances($w)['available_minor'])->toBe(9000);
    expect(app(ProviderStripeService::class)->checkoutData([$b->id], 'full', 100))->toBe([]);
});
it('leaves legacy receipts outside the new wallet', function () {
    config(['business_wallet.enabled' => false]);
    $b = walletBooking($this);
    config(['business_wallet.enabled' => true]);
    $p = walletReceipt($b);
    $this->ledger->online($b, [$p->id]);
    expect(BusinessWallet::count())->toBe(0);
});
it('keeps offline fees after cancellations and price edits and allows negative balances', function () {
    $this->actingAs($this->owner);
    request()->merge(['offline_fee_accepted' => true]);
    $b = walletBooking($this, ['origin' => 'manual_admin']);
    $b->forceFill(['financial_context'=>array_merge($b->financial_context,['offline_fee_assessed'=>true,'offline_fee_minor'=>400,'offline_fee_rate'=>4])])->saveQuietly();
    $this->ledger->offline($b);
    $w = BusinessWallet::firstOrFail();
    expect($this->ledger->balances($w)['available_minor'])->toBe(-400);
    $b->update(['total_price' => 20, 'status' => 'cancelled']);
    $this->ledger->offline($b->fresh());
    expect($this->ledger->balances($w)['available_minor'])->toBe(-400)->and(Payment::where('source_type', 'wallet_fee')->count())->toBe(1);
    $charge = Payment::where('source_type', 'wallet_fee')->first();
    $rows = PaymentReportRules::rows([$charge->toArray()]);
    $totals = new PaymentReportTotals;
    $totals->add($rows[0]);
    expect($totals->result()[0]['platform_fees'])->toBe(4.0)->and($totals->result()[0]['total_sales'])->toBe(0.0);
});
it('ignores old offline overrides without requiring acceptance', function () {
    $this->actingAs($this->owner);
    $this->business->forceFill(['offline_commission_rate' => 4])->save();
    $b = walletBooking($this, ['origin' => 'manual_admin']);
    expect($b->financial_context['offline_fee_minor']??0)->toBe(0)->and(BusinessWalletEntry::count())->toBe(0);
});
it('does not assess an offline fee on customer cash or Bookboll staff bookings', function () {
    $this->actingAs($this->owner);
    $b = walletBooking($this, ['payment_method' => 'cash_on_arrival']);
    expect($b->financial_context)->not->toHaveKey('offline_fee_assessed');
    $admin = User::factory()->create();
    $admin->assignRole('super_admin');
    $this->actingAs($admin);
    walletBooking($this, ['origin' => 'manual_admin']);
    expect(BusinessWallet::count())->toBe(0);
});
it('reverses refunds with the right fee treatment', function ($by, $expected) {
    $b = walletBooking($this);
    $p = walletReceipt($b);
    $this->ledger->online($b, [$p->id]);
    $refund = walletRefund($b, $p, $by);
    $this->ledger->refund($refund, 'pending');
    $this->ledger->refund($refund, 'succeeded');
    $this->ledger->refund($refund, 'succeeded');
    $w = BusinessWallet::firstOrFail();
    expect($this->ledger->balances($w)['balance_minor'])->toBe($expected)->and($this->ledger->balances($w)['on_hold_minor'])->toBe(0);
})->with([['bookboll', 0], ['provider', -1000]]);
it('restores a failed refund once and refunds deposits without an earning credit', function () {
    $b = walletBooking($this);
    $p = walletReceipt($b);
    $this->ledger->online($b, [$p->id]);
    $refund = walletRefund($b, $p, 'provider');
    $this->ledger->refund($refund, 'pending');
    $this->ledger->refund($refund, 'failed');
    $this->ledger->refund($refund, 'failed');
    $w = BusinessWallet::firstOrFail();
    expect($this->ledger->balances($w)['balance_minor'])->toBe(9000);
    $b2 = walletBooking($this);
    $deposit = walletReceipt($b2, 10, 'deposit');
    $this->ledger->refund(walletRefund($b2, $deposit, 'provider'), 'succeeded');
    expect($this->ledger->balances($w)['balance_minor'])->toBe(8000);
});
it('requests only matured month-end funds and preserves the bank snapshot', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-10 12:00:00', 'UTC'));
    $b = walletBooking($this);
    $p = walletReceipt($b);
    $this->ledger->online($b, [$p->id]);
    $w = BusinessWallet::first();
    $w->update(['bank_details' => ['country' => 'QA', 'bank_name' => 'QA bank', 'holder' => 'QA', 'iban' => 'QA58DOHB00001234567890ABCDEFG']]);
    $this->travelTo(CarbonImmutable::parse('2026-11-25 12:00:00', 'UTC'));
    $b2 = walletBooking($this);
    $p2 = walletReceipt($b2);
    $this->ledger->online($b2, [$p2->id]);
    $this->travelTo(CarbonImmutable::parse('2026-12-01 01:00:00', 'UTC'));
    walletStripePayoutEvidence($w, '2026-11-25 12:00:00 UTC', [$p->id]);
    $request = $this->ledger->requestMonthEnd($w);
    expect($request->amount_minor)->toBe(9000)->and($this->ledger->requestMonthEnd($w))->toBeNull()->and($this->ledger->balances($w)['on_hold_minor'])->toBe(9000);
    $snapshot = $request->fresh()->statement_snapshot;
    expect($snapshot['estimated'])->toBeFalse()
        ->and(array_sum(array_column($snapshot['rows'],'amount')))->toBe(9000)
        ->and($snapshot['total'])->toBe(9000)
        ->and($request->toArray())->not->toHaveKey('statement_snapshot');
    $url = '/api/admin/business-wallets/'.$w->id.'/report?';
    $this->actingAs($this->owner)->getJson($url.'payout_id='.$request->id)->assertOk()->assertJsonPath('data.total',9000);
    $this->getJson($url.'month=2026-11')->assertOk()->assertJsonPath('data.total',18000);
    $this->getJson($url.'payout_id=999999')->assertNotFound();
    $csv = $this->get($url.'month=2026-11&format=csv')->assertOk()->assertDownload()->streamedContent();
    expect($csv)->toContain('180.00')->not->toContain('QA58');
    $legacy = $request->fresh();
    $legacy->statement_snapshot = null;
    $history = app(\App\Services\ProviderWalletReport::class)->payout($w,$legacy);
    expect($history['estimated'])->toBeTrue()->and($history['total'])->toBe(9000);
    $this->getJson('/api/admin/business-wallets/'.$w->id.'/entries?statement=1&type=fees')
        ->assertOk()->assertJsonPath('data.entries.total',2);
    $this->get($url.'month=2026-11&format=pdf')->assertOk()->assertDownload();
    $w->update(['bank_details' => ['country' => 'US', 'account' => 'new-account']]);
    expect($request->fresh()->bank_snapshot['country'])->toBe('QA');
    $this->ledger->markPaid($request, $this->owner->id, 'QA transfer reference', null);
    expect($this->ledger->balances($w)['balance_minor'])->toBe(9000)->and($this->ledger->balances($w)['awaiting_payout_minor'])->toBe(0);
    expect(fn () => $this->ledger->markPaid($request, $this->owner->id, 'duplicate', null))->toThrow(HttpException::class);
});
it('does not mark a manual payout paid without bank coverage for protected customer funds', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-10', 'UTC'));
    $b = walletBooking($this);
    $p = walletReceipt($b);
    $this->ledger->online($b, [$p->id]);
    $w = BusinessWallet::first();
    $w->update(['bank_details' => ['country' => 'QA', 'account' => '123456']]);
    $this->travelTo(CarbonImmutable::parse('2026-12-01', 'UTC'));
    walletStripePayoutEvidence($w, '2026-11-25 12:00:00 UTC');
    $payout = $this->ledger->requestMonthEnd($w);
    \App\Models\CustomerBookingCredit::create(['user_id'=>$this->owner->id,'payment_id'=>$p->id,
        'source_type'=>'event_earnings','game_id'=>0,'request_id'=>0,'currency'=>'AUD','amount_minor'=>100,'available_at'=>now()->addDay()]);
    expect(fn () => $this->ledger->markPaid($payout, $this->owner->id, 'unverified', null))->toThrow(HttpException::class)
        ->and($payout->fresh()->status)->toBe('pending');
});

it('prevents a payout after a refund reduces reserved funds', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-10', 'UTC'));
    $b = walletBooking($this);
    $p = walletReceipt($b);
    $this->ledger->online($b, [$p->id]);
    $w = BusinessWallet::first();
    $w->update(['bank_details' => ['country' => 'QA', 'account' => '123456']]);
    $this->travelTo(CarbonImmutable::parse('2026-12-01', 'UTC'));
    walletStripePayoutEvidence($w, '2026-11-25 12:00:00 UTC');
    $payout = $this->ledger->requestMonthEnd($w);
    $this->ledger->refund(walletRefund($b, $p), 'pending');
    expect(fn () => $this->ledger->markPaid($payout, $this->owner->id, 'invalid', null))->toThrow(HttpException::class);
});
it('does not pay the same month-end earnings twice when an older request is paid late', function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-10', 'UTC'));
    $booking = walletBooking($this);
    $this->ledger->online($booking, [walletReceipt($booking)->id]);
    $wallet = BusinessWallet::firstOrFail();
    $wallet->update(['bank_details' => ['country' => 'AU', 'account' => '12345678']]);
    $this->travelTo(CarbonImmutable::parse('2026-11-01', 'UTC'));
    walletStripePayoutEvidence($wallet, '2026-10-28 12:00:00 UTC');
    $october = $this->ledger->requestMonthEnd($wallet);
    expect($october->amount_minor)->toBe(9000);
    $this->travelTo(CarbonImmutable::parse('2026-11-20', 'UTC'));
    $newBooking = walletBooking($this);
    $newReceipt = walletReceipt($newBooking);
    $this->ledger->online($newBooking, [$newReceipt->id]);
    $this->travelTo(CarbonImmutable::parse('2026-12-05', 'UTC'));
    walletStripePayoutEvidence($wallet, now(), [$newReceipt->id]);
    $this->ledger->markPaid($october, $this->owner->id, 'Delayed October transfer', null);
    expect($this->ledger->balances($wallet)['available_minor'])->toBe(9000)
        ->and($this->ledger->requestMonthEnd($wallet))->toBeNull();
    $this->travelTo(CarbonImmutable::parse('2027-01-01', 'UTC'));
    expect($this->ledger->requestMonthEnd($wallet)->amount_minor)->toBe(9000);
});
it('isolates currencies and denies other businesses and platform bank edits', function () {
    $w = $this->ledger->wallet($this->business->id, 'QAR');
    $usd = $this->ledger->wallet($this->business->id, 'USD');
    expect($w->id)->not->toBe($usd->id);
    $other = User::factory()->create(['status' => 'active']);
    $other->assignRole('provider_admin');
    $this->actingAs($other)->getJson('/api/admin/business-wallets/'.$w->id.'/entries')->assertForbidden();
    $this->getJson('/api/admin/business-wallets/'.$w->id.'/report?month=2026-11')->assertForbidden();
    $admin = User::factory()->create(['status' => 'active']);
    $admin->assignRole('super_admin');
    $this->actingAs($admin)->putJson('/api/admin/business-wallets/'.$w->id.'/bank', [])->assertForbidden();
});

it('searches the full wallet with booking context and combined filters', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-29 10:00:00', 'UTC'));
    $b = walletBooking($this);
    $p = walletReceipt($b);
    $this->ledger->online($b, [$p->id]);
    $w = BusinessWallet::firstOrFail();
    for ($i = 0; $i < 55; $i++) {
        $this->ledger->entry($w, 'display-search:'.$i, 'offline_fee', -1, now(), ['description' => 'Unrelated fee '.$i, 'channel' => 'admin']);
    }
    $base = '/api/admin/business-wallets/'.$w->id.'/entries';
    $this->actingAs($this->owner)->getJson($base)->assertOk()->assertJsonPath('data.entries.total', 57)->assertJsonPath('data.entries.last_page', 2);
    $result = $this->getJson($base.'?'.http_build_query(['search' => $b->booking_id, 'channel' => 'marketplace', 'type' => 'online_payment', 'state' => 'held', 'from' => '2026-11-29', 'to' => '2026-11-29']))->assertOk()->assertJsonPath('data.entries.total', 1)->json('data.entries.data.0');
    expect($result['booking']['id'])->toBe($b->id)->and($result['booking']['listing']['name'])->toBe('QA listing')
        ->and($result['booking']['venue']['name'])->toBe('QA venue')->and($result['can_view_booking'])->toBeTrue()
        ->and($result['booking'])->not->toHaveKey('financial_context');
    $this->getJson($base.'?booking_id='.$b->id)->assertOk()->assertJsonPath('data.entries.total', 2);
    $this->getJson($base.'?search=QA%20listing')->assertOk()->assertJsonPath('data.entries.total', 2);
    foreach (['Payment #'.$p->id, sprintf('PAY-%06d',$p->id)] as $term) {
        $this->getJson($base.'?statement=1&search='.urlencode($term))->assertOk()
            ->assertJsonPath('data.entries.total',1)->assertJsonPath('data.entries.data.0.payment_id',$p->id);
    }
    $this->getJson($base.'?search=%25')->assertOk()->assertJsonPath('data.entries.total', 0);
    $this->getJson($base.'?booking_id=999999')->assertOk()->assertJsonPath('data.entries.total', 0);
    $this->getJson($base.'?from=2026-12-01&to=2026-11-01')->assertUnprocessable();
    $this->getJson($base.'?search='.str_repeat('a', 101))->assertUnprocessable();
});

it('keeps wallet search scoped and permits read-only original booking history after transfer', function () {
    $b = walletBooking($this);
    $p = walletReceipt($b);
    $this->ledger->online($b, [$p->id]);
    $w = BusinessWallet::firstOrFail();
    $foreign = Business::create(['name' => 'Other business', 'username' => 'other-'.uniqid(), 'status' => 'active']);
    $otherWallet = $this->ledger->wallet($foreign->id, 'QAR');
    $this->ledger->entry($otherWallet, 'foreign-search', 'offline_fee', -100, now(), ['description' => 'Private search match']);
    $base = '/api/admin/business-wallets/'.$w->id.'/entries';
    $this->actingAs($this->owner)->getJson($base.'?search=Private')->assertOk()->assertJsonPath('data.entries.total', 0);
    $this->getJson('/api/admin/business-wallets/'.$otherWallet->id.'/entries?booking_id='.$b->id)->assertForbidden();
    $this->venue->forceFill(['business_id' => $foreign->id, 'owner_user_id' => null])->saveQuietly();
    $this->getJson($base)->assertOk()->assertJsonPath('data.entries.data.0.can_view_booking', true);
    $this->getJson('/api/admin/bookings/'.$b->id.'/crm')->assertOk()->assertJsonPath('data.booking.history_readonly', true);
});

it('reports wallet fees without inflating customer sales in payments and analytics', function () {
    $this->actingAs($this->owner);
    request()->merge(['offline_fee_accepted' => true]);
    $b = walletBooking($this, ['origin' => 'manual_admin']);
    $b->forceFill(['financial_context'=>array_merge($b->financial_context,['offline_fee_assessed'=>true,'offline_fee_minor'=>400,'offline_fee_rate'=>4])])->saveQuietly();
    $this->ledger->offline($b);
    $report = $this->getJson('/api/admin/payments/dashboard?report_version=2')->assertOk()->json('data');
    $analytics = $this->getJson('/api/admin/payments/analytics')->assertOk()->json('data');
    expect($report['summary'])->toBe($analytics['summary']);
    $q = collect($report['summary'])->firstWhere('currency', 'QAR');
    expect($q['total_sales'])->toEqual(0)->and($q['platform_fees'])->toEqual(4)->and($q['provider_received'])->toEqual(-4);
    $row = $report['payments']['data'][0];
    expect($row['wallet_charge'])->toBeTrue()->and($row['venue_id'])->toBe((string) $this->venue->id)->and($row['booking_ref'])->toBe($b->booking_id);
});

it('creates staff bookings without fee acceptance or debt', function () {
    $customer=User::factory()->create(['status'=>'active']);
    $customer->assignRole('customer');
    DB::table('business_customer')->insert(['user_id'=>$customer->id,'owner_user_id'=>$this->owner->id]);
    $this->actingAs($this->owner)->withHeaders(['from' => 'admin-web']);
    $body = ['listing_id' => $this->listing->id, 'location_id' => $this->venue->id, 'customer_id' => $customer->id, 'booking_date' => now()->addDay()->toDateString(), 'start_time' => '17:00', 'end_time' => '18:00', 'players' => 1, 'total' => 100, 'payment_method' => 'payment_skipped'];
    $this->postJson('/api/admin/bookings/dashboard', $body)->assertCreated();
    expect(BusinessWalletEntry::where('type', 'offline_fee')->count())->toBe(0);
});

it('stores encrypted bank details for owners only and logs only masked details', function () {
    Country::create(['name' => 'United States', 'iso2' => 'US', 'iso3' => 'USA', 'phone_code' => '1', 'region' => 'Americas', 'subregion' => 'Northern America', 'status' => 1]);
    $w = $this->ledger->wallet($this->business->id, 'QAR');
    $bank = ['country' => 'US', 'bank_name' => 'QA bank', 'holder' => 'QA Business', 'account' => '123456789', 'routing' => '021000021'];
    $this->actingAs($this->owner)->putJson('/api/admin/business-wallets/'.$w->id.'/bank', ['bank' => $bank, 'confirmed' => true, 'auto_payout' => true])->assertOk();
    expect($w->fresh()->bank_details['account'])->toBe('123456789')->and(DB::table('business_wallets')->value('bank_details'))->not->toContain('123456789');
    $payload = $this->getJson('/api/admin/business-wallets')->assertOk()->getContent();
    expect($payload)->not->toContain('123456789')->not->toContain('021000021');
    expect(json_decode($payload,true)['data']['wallets'][0]['recipient'])->toEqual(['holder'=>'QA Business','bank_name'=>'QA bank']);
    $co = User::factory()->create(['status' => 'active']);
    $co->assignRole('provider_admin');
    BusinessMembership::create(['business_id' => $this->business->id, 'user_id' => $co->id, 'role' => 'owner', 'scope' => 'all', 'status' => 'active']);
    $this->actingAs($co)->putJson('/api/admin/business-wallets/'.$w->id.'/bank', ['bank' => $bank, 'confirmed' => true, 'auto_payout' => false])->assertOk();
    $bad = $bank;
    $bad['routing'] = '000000000';
    $this->putJson('/api/admin/business-wallets/'.$w->id.'/bank', ['bank' => $bad, 'confirmed' => true, 'auto_payout' => true])->assertUnprocessable();
    expect($w->fresh()->auto_payout)->toBeFalse();
});

it('rejects malformed bank fields without a server error or a partial bank change', function ($field) {
    Country::create(['name' => 'Australia', 'iso2' => 'AU', 'iso3' => 'AUS', 'phone_code' => '61', 'region' => 'Oceania', 'subregion' => 'Australia and New Zealand', 'status' => 1]);
    $wallet = $this->ledger->wallet($this->business->id, 'AUD');
    $bank = ['country' => 'AU', 'bank_name' => 'QA Bank', 'holder' => 'QA Business', 'account' => '12345678', 'routing' => '062000'];
    $this->actingAs($this->owner);
    foreach (['/api/admin/business-wallets/'.$wallet->id.'/bank', '/api/admin/business-wallet-banks/'.$this->business->id] as $url) {
        $this->putJson($url, ['bank' => array_replace($bank, [$field => ['invalid']]), 'confirmed' => true, 'auto_payout' => true])
            ->assertUnprocessable();
    }
    expect($wallet->fresh()->bank_details)->toBeNull()->and($this->business->fresh()->wallet_bank_profile)->toBeNull();
})->with(['country', 'iban', 'swift']);

it('allows a business manager to read its wallet but never change bank details or pay out', function () {
    $manager = User::factory()->create(['status' => 'active']);
    Role::findOrCreate('facility_admin', 'web');
    $manager->assignRole('facility_admin');
    BusinessMembership::create(['business_id' => $this->business->id, 'user_id' => $manager->id, 'role' => 'facility_admin', 'scope' => 'all', 'status' => 'active']);
    $wallet = $this->ledger->wallet($this->business->id, 'AUD');
    $this->actingAs($manager)->getJson('/api/admin/business-wallets/'.$wallet->id.'/entries')->assertForbidden();
    $manager->update(['custom_permissions'=>['grant'=>['view_wallet']]]);
    $this->actingAs($manager->fresh())->getJson('/api/admin/business-wallets/'.$wallet->id.'/entries')->assertOk();
    $this->getJson('/api/admin/business-wallets/'.$wallet->id.'/report?month=2026-11&format=csv')->assertForbidden();
    $this->putJson('/api/admin/business-wallets/'.$wallet->id.'/bank', [])->assertForbidden();
    $this->putJson('/api/admin/business-wallet-banks/'.$this->business->id, [])->assertForbidden();
    $payout = $wallet->payouts()->create(['cycle' => '2026-11', 'amount_minor' => 100, 'bank_snapshot' => []]);
    $this->postJson('/api/admin/business-payouts/'.$payout->id.'/paid', [])->assertForbidden();
    $this->postJson('/api/admin/business-payouts/'.$payout->id.'/cancel', ['notes' => 'QA cancellation'])->assertForbidden();
});

it('reconciles partial external refunds and chargeback recoveries without duplicate losses or processor costs', function () {
    $b = walletBooking($this);
    $p = walletReceipt($b);
    $this->ledger->online($b, [$p->id]);
    $w = BusinessWallet::first();
    $processor = app(BusinessWalletProcessor::class);
    $charge = ['id' => $p->charge_id, 'amount' => 10000, 'currency' => 'qar', 'amount_refunded' => 2000];
    $processor->reconcile($charge);
    $processor->reconcile($charge);
    expect($this->ledger->balances($w)['balance_minor'])->toBe(7200);
    $dispute = ['id' => 'dp_qa', 'amount' => 3000, 'status' => 'under_review'];
    $processor->reconcile($charge, $dispute);
    expect($this->ledger->balances($w)['balance_minor'])->toBe(4500);
    $dispute['status'] = 'won';
    $processor->reconcile($charge, $dispute);
    $processor->reconcile($charge, $dispute);
    expect($this->ledger->balances($w)['balance_minor'])->toBe(7200);
    $this->actingAs($this->owner);
    $report = $this->getJson('/api/admin/payments/dashboard?report_version=2')->assertOk()->json('data');
    $q = collect($report['summary'])->firstWhere('currency', 'QAR');
    expect($q['total_sales'])->toEqual(80)->and($q['platform_fees'])->toEqual(8)->and($q['provider_received'])->toEqual(72)->and($q['refunded'])->toEqual(20);
    expect($p->fresh()->amount)->toEqual(100);
});

it('applies a processor reversal that arrived before the delayed payment credit', function () {
    $b = walletBooking($this);
    $p = walletReceipt($b);
    $processor = app(BusinessWalletProcessor::class);
    $processor->reconcile(['id' => $p->charge_id, 'amount' => 10000, 'currency' => 'qar', 'amount_refunded' => 5000]);
    $this->ledger->online($b, [$p->id]);
    expect($this->ledger->balances(BusinessWallet::first())['balance_minor'])->toBe(4500);
});

class WalletRefundGatewayFixture extends StripeRefundGateway
{
    public array $chargeData = [];

    public int $calls = 0;

    public function charge(?string $chargeId, ?string $intentId, ?string $account = null): array
    {
        return $this->chargeData;
    }

    public function create(array $charge, string $reason, string $key, ?string $account): array
    {
        $this->calls++;

        return ['id' => 're_wallet_'.$this->calls, 'charge' => $charge['id'], 'amount' => $charge['amount'], 'currency' => $charge['currency'], 'status' => 'succeeded', 'metadata' => ['bookboll_refund_key' => $key], 'created' => time()];
    }
}
it('executes reviewed refunds through the API with the requested wallet fee policy', function ($type, $by) {
    config(['business_wallet.settlement_currency'=>true, 'business_wallet.processing_fees'=>true]);
    $b = walletBooking($this);
    $context = array_merge($b->financial_context,['wallet_version'=>2,'processing_fee_policy'=>\App\Services\StripeProcessingFees::POLICY,
        'net_fee_minor'=>1000,'currency'=>'QAR','payment_recorded_at'=>now()->subHour()->toDateTimeString()]);
    if ($type==='deposit') $context['deposit_minor']=2500;
    $b->forceFill(['financial_context'=>$context])->saveQuietly();
    $p = walletReceipt($b, $type === 'deposit' ? 25 : 100, $type);
    $p->forceFill(['financial_context'=>$context,'processing_cost'=>['status'=>'confirmed','currency'=>'QAR','payer'=>'provider',
        'payment_recorded_at'=>$context['payment_recorded_at'],'charge_amount_minor'=>$type==='deposit'?2500:10000,
        'settlement_amount_minor'=>$type==='deposit'?1000:4000,
        'settlement_currency'=>'AUD','settlement_payment_minor'=>$type==='deposit'?1000:4000,'settlement_bookboll_fee_minor'=>400,
        'settlement_fee_minor'=>0,'amount_minor'=>0,'balance_transaction_id'=>'txn_wallet_test','exchange_rate'=>0.4]])->saveQuietly();
    app(\App\Services\SettlementWalletLedger::class)->sync($p->fresh());
    $gateway = new WalletRefundGatewayFixture;
    $gateway->chargeData = ['id' => $p->charge_id, 'paid' => true, 'captured' => true, 'disputed' => false, 'currency' => 'qar', 'amount' => $type === 'deposit' ? 2500 : 10000, 'amount_refunded' => 0, 'refunds' => ['data' => []]];
    app()->instance(StripeRefundGateway::class, $gateway);
    $admin = User::factory()->create(['status' => 'active']);
    $admin->assignRole('super_admin');
    $this->actingAs($admin);
    $url = '/api/admin/payments/'.$p->id;
    $preview = $this->getJson($url.'/refund-preview')->assertOk()->json('data');
    expect($preview['wallet_fee_policy'])->toBeTrue()->and($preview['retained_wallet_fee'])->toEqual(10);
    $this->postJson($url.'/refund', ['fingerprint' => $preview['fingerprint'], 'reason' => 'requested_by_customer', 'requested_for' => $by])->assertOk()->assertJsonPath('data.requested_for', $by)->assertJsonPath('data.status', 'succeeded');
    expect($this->ledger->balances($this->ledger->wallet($this->business->id,'AUD'))['balance_minor'])->toBe($by==='provider'?-400:0)
        ->and(\App\Models\CustomerBookingCredit::count())->toBe(1)->and($gateway->calls)->toBe(0);
    $this->postJson($url.'/refund', ['fingerprint' => $preview['fingerprint'], 'reason' => 'requested_by_customer', 'requested_for' => $by])->assertOk();
    expect($gateway->calls)->toBe(0);
    $q = collect($this->getJson('/api/admin/payments/analytics?report_version=2')->assertOk()->json('data.summary'))->firstWhere('currency', 'QAR');
    $this->assertNotNull($q, $type.' '.$by.' payment summary');
    expect($q['platform_fees'])->toEqual($by==='provider'?10:0)->and($q['provider_received'])->toEqual($by==='provider'?-10:0);
})->with([['full', 'provider'], ['full', 'bookboll'], ['deposit', 'provider'], ['deposit', 'bookboll']]);

it('protects payout review, private receipts and duplicate submissions', function () {
    Storage::fake('local');
    $this->travelTo(CarbonImmutable::parse('2026-11-10', 'UTC'));
    $b = walletBooking($this);
    $p = walletReceipt($b);
    $this->ledger->online($b, [$p->id]);
    $w = BusinessWallet::first();
    $w->update(['bank_details' => ['country' => 'US', 'account' => '123456789', 'holder' => 'QA owner']]);
    $this->travelTo(CarbonImmutable::parse('2026-12-01 03:00', 'UTC'));
    walletStripePayoutEvidence($w, '2026-11-25 12:00:00 UTC');
    $payout = $this->ledger->requestMonthEnd($w);
    $url = '/api/admin/business-payouts/'.$payout->id;
    $this->actingAs($this->owner)->getJson($url)->assertForbidden();
    $admin = User::factory()->create(['status' => 'active']);
    $admin->assignRole('super_admin');
    $this->actingAs($admin);
    $review = $this->getJson($url)->assertOk()->json('data');
    $w->update(['bank_details' => ['country' => 'US', 'account' => '999999999']]);
    expect($review['bank']['account'])->toBe('123456789');
    $this->postJson($url.'/paid', ['fingerprint' => str_repeat('0', 64), 'confirmed' => true])->assertConflict();
    $this->post($url.'/paid', ['fingerprint' => $review['fingerprint'], 'confirmed' => '1', 'notes' => 'QA manual transfer confirmed', 'receipt' => UploadedFile::fake()->create('transfer.pdf', 10, 'application/pdf')], ['Accept' => 'application/json'])->assertOk();
    $this->actingAs($this->owner)->get($url.'/receipt')->assertOk();
    expect($this->ledger->balances($w)['available_minor'])->toBe(0);
    $other = User::factory()->create(['status' => 'active']);
    $other->assignRole('provider_admin');
    $this->actingAs($other)->get($url.'/receipt')->assertForbidden();
    $this->actingAs($admin)->postJson($url.'/paid', ['fingerprint' => $review['fingerprint'], 'confirmed' => true])->assertConflict();
});

it('records Stripe payment time while requiring separate payout confirmation', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-20 12:00:00', 'UTC'));
    $b = walletBooking($this);
    $p = walletReceipt($b);
    $p->update(['status' => 'pending', 'paid_at' => null]);
    $service = app(StripeService::class);
    $method = new ReflectionMethod($service, 'settleBookingsForCharge');
    $paid = CarbonImmutable::parse('2026-11-10 09:00:00', 'UTC');
    $method->invoke($service, [$b->id], $this->owner->id, 'full', $p->charge_id, 'pi_qa_delayed', $paid);
    $credit = BusinessWalletEntry::where('type', 'online_payment')->firstOrFail();
    expect($credit->available_at->utc()->format('Y-m-d H:i:s'))->toBe('2026-11-10 09:00:00');
});
it('verifies signed Stripe reversal webhooks and reconciles current processor state on replay', function () {
    config(['services.stripe.webhook_secret' => 'whsec_local_wallet_only']);
    $b = walletBooking($this);
    $p = walletReceipt($b);
    $this->ledger->online($b, [$p->id]);
    $gateway = new WalletRefundGatewayFixture;
    $gateway->chargeData = ['id' => $p->charge_id, 'amount' => 10000, 'currency' => 'qar', 'amount_refunded' => 2000, 'refunds' => ['data' => []]];
    app()->instance(StripeRefundGateway::class, $gateway);
    $body = json_encode(['id' => 'evt_wallet_partial', 'object' => 'event', 'type' => 'charge.refunded', 'livemode' => false, 'data' => ['object' => ['id' => $p->charge_id, 'object' => 'charge', 'amount_refunded' => 1000]]]);
    $time = time();
    $signature = 't='.$time.',v1='.hash_hmac('sha256', $time.'.'.$body, 'whsec_local_wallet_only');
    $this->call('POST', '/stripe/bookboll-webhook', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => 't='.$time.',v1=invalid'], $body)->assertStatus(400);
    for ($i = 0; $i < 2; $i++) {
        $this->call('POST', '/stripe/bookboll-webhook', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => $signature], $body)->assertOk();
    }
    expect($this->ledger->balances(BusinessWallet::first())['balance_minor'])->toBe(7200)->and(BusinessWalletEntry::where('type', 'processor_reversal')->count())->toBe(1);
});
it('credits hosted court payments to the shared business wallet', function () {
    $b = walletBooking($this);
    $p = walletReceipt($b);
    $p->update(['status' => 'pending']);
    $service = app(CustomerGameService::class);
    $method = new ReflectionMethod($service, 'settleHostBooking');
    $method->invoke($service, $b, $p->charge_id, 'pi_qa_host');
    expect($this->ledger->balances(BusinessWallet::firstOrFail())['balance_minor'])->toBe(9000)->and(WalletTransaction::count())->toBe(0);
});

it('keeps a provider venue external when its hosted court is paid fully online', function () {
    $this->listing->update(['online_payment' => true, 'payment_options' => ['online_payment_enabled' => true]]);
    $response = app(CustomerGameService::class)->quote($this->owner, [
        'listing_id' => $this->listing->id, 'game_date' => now()->addDays(3)->toDateString(),
        'start_time' => '10:00', 'end_time' => '11:00', 'max_players' => 4,
        'price_per_person' => 20, 'payment_mode' => 'full_online', 'payment_method' => 'online',
    ]);
    $charge = $response->getData(true)['data']['charge'];
    expect($charge['bookbollOwned'])->toBeFalse()->and($charge['fullOnline'])->toBeTrue()
        ->and($charge['courtNow'])->toEqual($charge['courtTotal'])->and($charge['dueArrival'])->toEqual(0);
});

it('excludes funds that mature after the local month-end cutoff',function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-17 01:00:00','Asia/Qatar'));
    $b = walletBooking($this);
    $p = walletReceipt($b);
    $this->ledger->online($b,[$p->id]);
    $w = BusinessWallet::first();
    $w->update(['bank_details' => ['country' => 'QA', 'account' => 'QA only']]);
    $this->travelTo(CarbonImmutable::parse('2026-12-01 02:00:00','Asia/Qatar'));
    walletStripePayoutEvidence($w, now());
    expect($this->ledger->balances($w)['available_minor'])->toBe(9000)->and($this->ledger->requestMonthEnd($w))->toBeNull();
});

it('excludes future local credits from the monthly payout and applies current debts', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-20 10:00:00', 'Asia/Qatar'));
    $w=$this->ledger->wallet($this->business->id,'AUD');
    $w->update(['timezone'=>'Australia/Sydney']);
    $this->ledger->entry($w,'balance-owed','offline_fee',-4395,now());
    $this->ledger->entry($w,'future-credit','opening',140663,CarbonImmutable::parse('2026-12-31 23:59:59',$w->timezone));
    expect($this->ledger->balances($w)['month_end_minor'])->toBe(0)
        ->and($this->ledger->balances($w)['available_minor'])->toBe(-4395);
    $this->travelTo(CarbonImmutable::parse('2026-12-31 23:59:59',$w->timezone));
    expect($this->ledger->balances($w)['month_end_minor'])->toBe(136268);
    $w->payouts()->create(['cycle'=>'2026-11','amount_minor'=>2000,'bank_snapshot'=>[]]);
    expect($this->ledger->balances($w)['month_end_minor'])->toBe(134268);
    $this->ledger->entry($w,'posted-debit','offline_fee',-140000,now());
    expect($this->ledger->balances($w)['month_end_minor'])->toBe(0);
});

it('links payment adjustments only inside the permitted wallet and filters their statement', function () {
    $p=walletReceipt(walletBooking($this));
    $wallet=$this->ledger->wallet($this->business->id,'AUD');
    $original=$wallet->entries()->create(['available_at'=>now(),'event_key'=>'nav-original','payment_id'=>$p->id,'description'=>'Receipt','type'=>'online_payment','amount_minor'=>1000]);
    $adjustment=$wallet->entries()->create(['available_at'=>now(),'event_key'=>'nav-refund','payment_id'=>$p->id,'description'=>'Refund','type'=>'refund','amount_minor'=>-1000]);
    $other=Business::create(['name'=>'Other','username'=>'other-adjustment','owner_id'=>User::factory()->create()->id,'status'=>'active']);
    $otherWallet=$this->ledger->wallet($other->id,'AUD');
    $otherEntry=$otherWallet->entries()->create(['available_at'=>now(),'event_key'=>'nav-private','payment_id'=>$p->id,'description'=>'Other adjustment','type'=>'adjustment','amount_minor'=>-100]);
    $data=$this->actingAs($this->owner)->getJson('/api/admin/business-wallets/for-payment/'.$p->id)->assertOk()->json('data');
    expect($data['wallet']['entry'])->toBe($original->id)->and(array_column($data['adjustments'],'entry'))->toBe([$adjustment->id]);
    $this->getJson('/api/admin/business-wallets/'.$otherWallet->id.'/entries?statement=1&entry_id='.$otherEntry->id)->assertForbidden();
    $rows=$this->getJson('/api/admin/business-wallets/'.$wallet->id.'/entries?statement=1&entry_id='.$adjustment->id)->assertOk()->json('data.entries.data');
    expect($rows)->toHaveCount(1);
});

it('groups one Stripe checkout across bookings without merging refunds or another wallet', function () {
    $a=walletBooking($this);$b=walletBooking($this);$p=walletReceipt($a);$q=walletReceipt($b);$q->update(['charge_id'=>$p->charge_id]);
    $w=$this->ledger->wallet($this->business->id,'AUD');
    foreach([$p,$q] as $pay){foreach(['online_payment'=>4000,'platform_fee'=>-400,'processing_fee'=>-100] as $type=>$amount)$w->entries()->create(['booking_id'=>$pay->booking_id,'payment_id'=>$pay->id,'description'=>'QA grouped checkout','event_key'=>'group-'.$pay->id.'-'.$type,'type'=>$type,'amount_minor'=>$amount,'available_at'=>now()]);}
    $refund=$w->entries()->create(['booking_id'=>$a->id,'payment_id'=>$p->id,'description'=>'QA grouped refund','event_key'=>'group-refund','type'=>'refund','amount_minor'=>-3500,'available_at'=>now()]);
    $this->actingAs($this->owner);
    $rows=$this->getJson('/api/admin/business-wallets/'.$w->id.'/entries?statement=1')->assertOk()->json('data.entries.data');
    expect($rows)->toHaveCount(2);$credit=collect($rows)->firstWhere('kind','payment');
    expect($credit['amount_minor'])->toBe(7000)->and($credit['gross_minor'])->toBe(8000)->and($credit['platform_minor'])->toBe(-800)->and($credit['processing_minor'])->toBe(-200)->and($credit['related_bookings'])->toHaveCount(2)->and($credit['balance_after_minor'])->toBe(7000);
    expect($rows[0]['balance_after_minor'])->toBe(3500);
    $filtered=$this->getJson('/api/admin/business-wallets/'.$w->id.'/entries?statement=1&booking_id='.$b->id)->assertOk()->json('data.entries.data');
    expect($filtered)->toHaveCount(1)->and($filtered[0]['amount_minor'])->toBe(7000)->and($filtered[0]['related_bookings'])->toHaveCount(2);
    $q->update(['charge_id'=>'ch_separate_checkout']);
    expect($this->getJson('/api/admin/business-wallets/'.$w->id.'/entries?statement=1')->assertOk()->json('data.entries.total'))->toBe(3);
});

it('groups company statement checkout allocations while keeping its balances unchanged', function () {
    $p=walletReceipt(walletBooking($this));$q=walletReceipt(walletBooking($this));
    foreach([$p,$q] as $pay)$pay->forceFill(['charge_id'=>$p->charge_id,'financial_context'=>['operator'=>'provider','processing_fee_policy'=>App\Services\StripeProcessingFees::POLICY],'processing_cost'=>['status'=>'confirmed','payer'=>'provider','settlement_currency'=>'AUD','settlement_payment_minor'=>4000,'settlement_bookboll_fee_minor'=>400,'settlement_fee_minor'=>100,'balance_transaction_id'=>'txn_group']])->saveQuietly();
    $wallet=app(App\Services\BookbollWallet::class);$account=app(App\Services\BookbollTreasury::class)->account('recorded');$before=$wallet->balances($account);
    $rows=$wallet->statement($account)->where('type','receipt');
    expect($rows)->toHaveCount(1)->and($rows->first()['amount_minor'])->toBe(800)->and($rows->first()['related_bookings'])->toHaveCount(2)->and($rows->first()['payment_id'])->toBe($p->id)->and($wallet->balances($account))->toBe($before);
});

it('shows one refund per refund action across a checkout while preserving exact balances and booking links', function () {
    $p=walletReceipt(walletBooking($this));$q=walletReceipt(walletBooking($this));$q->update(['charge_id'=>$p->charge_id]);
    $w=$this->ledger->wallet($this->business->id,'AUD');
    foreach([$p,$q] as $pay){
        foreach(['online_payment'=>4000,'platform_fee'=>-400] as $type=>$amount)$w->entries()->create(['booking_id'=>$pay->booking_id,'payment_id'=>$pay->id,'description'=>'Receipt','event_key'=>'refund-group-'.$pay->id.'-'.$type,'type'=>$type,'amount_minor'=>$amount,'available_at'=>now()]);
        foreach(['refund'=>-4000,'fee_reversal'=>400] as $type=>$amount)$w->entries()->create(['booking_id'=>$pay->booking_id,'payment_id'=>$pay->id,'description'=>'Refund','event_key'=>'settlement-refund:900:'.$pay->id.':'.$type.':1','type'=>$type,'amount_minor'=>$amount,'available_at'=>now()]);
    }
    $rows=$this->actingAs($this->owner)->getJson('/api/admin/business-wallets/'.$w->id.'/entries?statement=1')->assertOk()->json('data.entries.data');
    expect($rows)->toHaveCount(2);
    $refund=collect($rows)->firstWhere('kind','refund');
    expect($refund['amount_minor'])->toBe(-7200)->and($refund['related_bookings'])->toHaveCount(2)->and(collect($rows)->sum('amount_minor'))->toBe(0);
    $filtered=$this->getJson('/api/admin/business-wallets/'.$w->id.'/entries?statement=1&booking_id='.$q->booking_id)->assertOk()->json('data.entries.data');
    expect(collect($filtered)->firstWhere('kind','refund')['amount_minor'])->toBe(-7200);
});

it('sorts the entire provider statement before pagination using record dates and keeps historical balances',function(){
    $w=$this->ledger->wallet($this->business->id,'AUD');$ids=[];
    foreach(range(1,27) as $n){
        $e=$w->entries()->create(['event_key'=>'sort-'.$n,'description'=>'Sorting fixture','type'=>'adjustment','amount_minor'=>$n*100,'available_at'=>now()->subDay(),'stripe_settlement_required'=>false]);
        $e->forceFill(['created_at'=>now()->subDays($n)])->save();$ids[]=$e->id;
    }
    $this->actingAs($this->owner);$path='/api/admin/business-wallets/'.$w->id.'/entries?statement=1';
    $rows=$this->getJson($path)->assertOk()->json('data.entries.data');
    expect(array_column($rows,'id'))->toBe(array_slice($ids,0,25));
    $firstBalance=$rows[0]['balance_after_minor'];
    $asc=$this->getJson($path.'&sort=date&direction=asc')->assertOk()->json('data.entries.data');
    expect($asc[0]['id'])->toBe($ids[26]);
    $byAmount=$this->getJson($path.'&sort=amount&direction=desc')->assertOk()->json('data.entries.data');
    expect($byAmount[0]['amount_minor'])->toBe(2700);
    $page2=$this->getJson($path.'&sort=amount&direction=desc&page=2')->assertOk()->json('data.entries.data');
    expect(array_column($page2,'id'))->toBe([$ids[1],$ids[0]])->and($page2[1]['balance_after_minor'])->toBe($firstBalance);
    $this->getJson($path.'&sort=invalid')->assertStatus(422);
});

it('summarises provider charges once and reconciles both monthly activity and cleared funds', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00:00', 'UTC'));
    $wallet = $this->ledger->wallet($this->business->id, 'AUD');
    $entries = ['online_payment'=>417354,'platform_fee'=>-41037,'processing_fee'=>-24910,
        'refund'=>-191626,'fee_reversal'=>16004,'offline_fee'=>-837,'processor_reversal'=>-3749,
        'dispute_fee'=>-5000,'stripe_fx_adjustment'=>-2,'retained_fee'=>-1518,
        'credit_refund_advance'=>7031,'advance_repayment'=>-7031];
    foreach ($entries as $type=>$amount) {
        $this->ledger->entry($wallet, 'example:'.$type, $type, $amount, now()->subDay());
    }
    $reports = app(\App\Services\ProviderWalletReport::class);
    $report = $reports->month($wallet,'2026-12');
    expect($report['summary'])->toBe([
        'Total paid by customers'=>417354,'Refunds and reversals'=>-195375,
        'Bookboll fees'=>-25033,'Payment processing'=>-24910,'Fees kept on refunds'=>-1518,
        'Dispute charges'=>-5000,'Payment gateway exchange adjustment'=>-2,'Other adjustments'=>-837,
    ])->and(array_sum($report['summary']))->toBe(164679)->and($report['total'])->toBe(164679);
    $overview = $reports->overview($wallet,['awaiting_payout_minor'=>5000,'available_minor'=>159679]);
    expect($overview['summary']['Reserved for payouts'])->toBe(-5000)
        ->and(array_sum($overview['summary']))->toBe(159679);
    $pdf = view('pdfs.provider-wallet',$report+['currency'=>'AUD','wallet'=>$wallet->id,'timezone'=>'Asia/Qatar'])->render();
    expect($pdf)->toContain('1,646.79','Payment gateway exchange adjustment','Fees kept on refunds')
        ->not->toContain('Offline sale fees','Fees returned','Wallet entries');
    expect($reports->month($wallet,'2025-01')['summary'])->toBe([]);
});

it('splits net credit purchases and partial refund charges without changing the recorded wallet total',function(){
    $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00:00','UTC'));
    $wallet = $this->ledger->wallet($this->business->id,'AUD');
    $b = walletBooking($this);
    $p = walletReceipt($b);
    $use = \App\Models\CustomerBookingCreditUse::create(['credit_id'=>1,'booking_id'=>$b->id,'payment_id'=>$p->id,
        'amount_minor'=>2000,'fee_minor'=>200,'settlement_minor'=>2000,'settlement_fee_minor'=>200,'state'=>'spent']);
    $meta = ['metadata'=>['credit_use_id'=>$use->id,'credit_payment_id'=>$p->id]];
    $this->ledger->entry($wallet,'credit-test','booking_credit_payment',1800,now(),$meta);
    $reports = app(\App\Services\ProviderWalletReport::class);
    $month = fn()=>$reports->month($wallet,'2026-12');
    expect($month()['summary'])->toBe(['Total paid by customers'=>2000,'Bookboll fees'=>-200]);
    $this->ledger->entry($wallet,'credit-back','booking_credit_return',-1800,now(),$meta);
    expect($month()['summary'])->toBe(['Total paid by customers'=>2000,'Refunds and reversals'=>-2000]);
    $refund = PaymentRefund::create(['source_payment_id'=>$p->id,'charge_id'=>$p->charge_id,'amount_minor'=>500,'currency'=>'AUD',
        'requested_by'=>$this->owner->id,'requested_for'=>'provider','status'=>'succeeded','policy_version'=>5,
        'payment_ids'=>[$p->id],'idempotency_key'=>'partial-summary','reason'=>'requested_by_customer','before'=>[],
        'credit_context'=>['retain_platform_fee'=>true,'rows'=>[['payment_id'=>$p->id,'aud_minor'=>500,'provider_debit_minor'=>520,'platform_fee_minor'=>50]]]]);
    $this->ledger->entry($wallet,'partial-refund:'.$refund->id,'refund',-520,now(),[
        'payment_id'=>$p->id,'metadata'=>['refund_id'=>$refund->id]]);
    $report = $month();
    expect($report['summary'])->toBe(['Total paid by customers'=>2000,'Refunds and reversals'=>-2500,'Bookboll fees'=>50,
        'Payment processing'=>-20,'Fees kept on refunds'=>-50])
        ->and(array_sum($report['summary']))->toBe($report['total']);
});
