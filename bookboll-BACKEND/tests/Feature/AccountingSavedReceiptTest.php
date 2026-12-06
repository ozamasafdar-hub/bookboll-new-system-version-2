<?php

use App\Models\Payment;
use App\Services\Accounting\CapturePosting;
use App\Services\Accounting\Journal;
use App\Services\Accounting\SavedReceiptImport;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
    DB::purge('sqlite');
    (require database_path('migrations/2026_12_06_130000_create_accounting_shadow_journal.php'))->up();
    $this->journal = new Journal;
    $this->scope = $this->journal->scope('testing', 'bookboll', 'acct_test');
    $this->import = new SavedReceiptImport(new CapturePosting($this->journal));
    $this->payment = new Payment;
    $this->payment->forceFill(['id' => 42, 'charge_id' => 'ch_saved', 'amount' => '100.00', 'currency' => 'QAR', 'method' => 'online', 'type' => 'full',
        'source_type' => 'membership', 'paid_at' => '2026-12-01 12:00:00', 'created_at' => '2026-12-01 12:00:00',
        'financial_context' => ['operator' => 'provider', 'business_id' => 55, 'channel' => 'provider_site', 'processing_fee_policy' => 'actual-full-online-v1'],
        'processing_cost' => ['status' => 'confirmed', 'payer' => 'provider', 'balance_transaction_id' => 'txn_saved', 'settlement_currency' => 'AUD',
            'settlement_amount_minor' => 4000, 'charge_amount_minor' => 10000, 'stripe_fee_minor' => 200, 'stripe_net_minor' => 3800,
            'settlement_payment_minor' => 4000, 'settlement_bookboll_fee_minor' => 400, 'settlement_fee_minor' => 200]]);
});
afterEach(function () {
    DB::disconnect('sqlite');
});

it('imports actual Payment snapshots without changing the legacy model or treating refreshing time as new money', function () {
    $before = $this->payment->getAttributes();
    $event = $this->import->receipts($this->scope, 'ch_saved', 'acct_test', collect([$this->payment]));
    expect($this->payment->getAttributes())->toBe($before);
    $this->payment->processing_cost = $this->payment->processing_cost + ['verified_at' => '2026-12-06T12:00:00Z'];
    expect($this->import->receipts($this->scope, 'ch_saved', 'acct_test', collect([$this->payment])))->toBe($event);
    $source = json_decode(DB::table('accounting_events')->where('id', $event)->value('source'), true);
    expect($source['receipts'][0]['module'])->toBe('membership')->and($source['receipts'][0]['business_id'])->toBe(55)
        ->and($source['receipts'][0]['original_gross_minor'])->toBe(10000);
});

it('refuses to infer missing ownership from current venue assignment or repair incomplete history', function () {
    $this->payment->financial_context = ['channel' => 'marketplace'];
    expect(fn () => $this->import->receipts($this->scope, 'ch_saved', 'acct_test', collect([$this->payment])))->toThrow(DomainException::class, 'Saved owner');
    expect(DB::table('accounting_events')->count())->toBe(0);
});

it('refuses inconsistent shared charge evidence instead of double counting partial source rows', function () {
    $other = clone $this->payment;
    $other->id = 43;
    $other->processing_cost = array_merge($other->processing_cost, ['stripe_fee_minor' => 250]);
    expect(fn () => $this->import->receipts($this->scope, 'ch_saved', 'acct_test', collect([$this->payment, $other])))->toThrow(DomainException::class, 'inconsistent');
    expect(DB::table('accounting_events')->count())->toBe(0);
});
