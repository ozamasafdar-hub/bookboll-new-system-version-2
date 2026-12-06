<?php

use App\Services\Accounting\CapturePosting;
use App\Services\Accounting\DisputePosting;
use App\Services\Accounting\Journal;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
    DB::purge('sqlite');
    (require database_path('migrations/2026_12_06_130000_create_accounting_shadow_journal.php'))->up();
    $this->journal = new Journal;
    $this->scope = $this->journal->scope('testing', 'bookboll', 'acct_test');
    $this->dispute = new DisputePosting($this->journal);
    $this->movement = ['id' => 'txn_capture', 'charge_id' => 'ch_capture', 'currency' => 'AUD', 'location' => 'stripe:acct_test',
        'gross_minor' => 4000, 'fee_minor' => 200, 'net_minor' => 3800, 'occurred_at' => '2026-12-01T00:00:00Z'];
    $this->receipt = ['id' => 'payment:1', 'operator' => 'provider', 'business_id' => 42, 'fee_payer' => 'provider',
        'gross_minor' => 4000, 'company_minor' => 400, 'processing_minor' => 200, 'original_currency' => 'QAR', 'original_gross_minor' => 10000];
    $this->debit = ['id' => 'dp_1', 'charge_id' => 'ch_capture', 'currency' => 'AUD', 'original_minor' => 10000, 'principal_minor' => 4000,
        'balance_transaction_id' => 'txn_dp', 'occurred_at' => '2026-12-02T00:00:00Z'];
    $this->returned = ['status' => 'won', 'currency' => 'AUD', 'amount_minor' => 4000, 'balance_transaction_id' => 'txn_return', 'occurred_at' => '2026-12-03T00:00:00Z'];
});
afterEach(function () {
    DB::disconnect('sqlite');
});

function disputeCapture($t): int
{
    return (new CapturePosting($t->journal))->post($t->scope, $t->movement, [$t->receipt]);
}

it('keeps disputed principal provisional until loss, without double reversal on repeated notifications', function () {
    $id = $this->dispute->withdraw($this->scope, disputeCapture($this), 'payment:1', $this->debit);
    expect($this->journal->balance($this->scope, 'L_PROVIDER_DISPUTE', 'provider:42', 'AUD'))->toBe(-3600)
        ->and($this->journal->balance($this->scope, 'D_PROVIDER', 'provider:42', 'AUD'))->toBe(200)
        ->and(DB::table('accounting_debts')->count())->toBe(0);
    expect($this->dispute->withdraw($this->scope, (int) json_decode(DB::table('accounting_events')->where('id', $id)->value('source'), true)['capture_event_id'], 'payment:1', $this->debit))->toBe($id);
    $lost = ['status' => 'lost', 'external_reference' => 'dp_1', 'occurred_at' => '2026-12-03T00:00:00Z'];
    $end = $this->dispute->lose($this->scope, 'dp_1', $lost);
    expect($this->dispute->lose($this->scope, 'dp_1', $lost))->toBe($end)
        ->and($this->journal->balance($this->scope, 'A_DISPUTE', 'treasury', 'AUD'))->toBe(0)
        ->and($this->journal->balance($this->scope, 'L_COMPANY_DEFERRED', 'company', 'AUD'))->toBe(0)
        ->and((int) DB::table('accounting_debts')->sum('amount_minor'))->toBe(200);
});

it('requires actual returned cash and restores provider principal without erasing original processing costs', function () {
    $this->dispute->withdraw($this->scope, disputeCapture($this), 'payment:1', $this->debit);
    expect(fn () => $this->dispute->returnPrincipal($this->scope, 'dp_1', ['status' => 'won']))->toThrow(DomainException::class, 'alone');
    $id = $this->dispute->returnPrincipal($this->scope, 'dp_1', $this->returned);
    expect($this->dispute->returnPrincipal($this->scope, 'dp_1', $this->returned))->toBe($id)
        ->and($this->journal->balance($this->scope, 'D_PROVIDER', 'provider:42', 'AUD'))->toBe(0)
        ->and($this->journal->balance($this->scope, 'L_PROVIDER_PENDING', 'provider:42', 'AUD'))->toBe(-3400)
        ->and($this->journal->balance($this->scope, 'L_PROVIDER_AVAILABLE', 'provider:42', 'AUD'))->toBe(0);
});

it('charges and returns dispute-specific fees to the saved payer separately from principal', function (string $payer) {
    $this->receipt['fee_payer'] = $payer;
    $this->dispute->withdraw($this->scope, disputeCapture($this), 'payment:1', $this->debit);
    $fee = ['amount_minor' => 2500, 'currency' => 'AUD', 'balance_transaction_id' => 'txn_fee', 'occurred_at' => '2026-12-02T00:00:00Z'];
    $feeId = $this->dispute->fee($this->scope, 'dp_1', $fee);
    $this->dispute->returnPrincipal($this->scope, 'dp_1', $this->returned);
    expect($this->journal->balance($this->scope, $payer === 'provider' ? 'D_PROVIDER' : 'E_DISPUTE', $payer === 'provider' ? 'provider:42' : 'company', 'AUD'))->toBe(2500);
    $return = ['amount_minor' => -2500, 'currency' => 'AUD', 'balance_transaction_id' => 'txn_fee_return', 'original_fee_event_id' => $feeId, 'occurred_at' => '2026-12-04T00:00:00Z'];
    $returned = $this->dispute->fee($this->scope, 'dp_1', $return);
    expect($this->dispute->fee($this->scope, 'dp_1', $return))->toBe($returned)
        ->and($this->journal->balance($this->scope, $payer === 'provider' ? 'D_PROVIDER' : 'E_DISPUTE', $payer === 'provider' ? 'provider:42' : 'company', 'AUD'))->toBe(0);
    if ($payer === 'provider') {
        expect((int) DB::table('accounting_debt_reductions')->sum('amount_minor'))->toBe(2500);
    }
    expect(fn () => $this->dispute->fee($this->scope, 'dp_1', array_merge($return, ['balance_transaction_id' => 'txn_duplicate_return'])))->toThrow(DomainException::class, 'exceeds');
})->with(['provider', 'bookboll']);

it('allocates both withdrawal and return FX to the fee payer', function () {
    $this->debit['principal_minor'] = 4100;
    $this->dispute->withdraw($this->scope, disputeCapture($this), 'payment:1', $this->debit);
    $this->dispute->returnPrincipal($this->scope, 'dp_1', $this->returned);
    expect($this->journal->balance($this->scope, 'L_PROVIDER_PENDING', 'provider:42', 'AUD'))->toBe(-3300)
        ->and($this->journal->balance($this->scope, 'D_PROVIDER', 'provider:42', 'AUD'))->toBe(0);
});

it('retains a realized provider FX gain after final loss rather than stranding it in the dispute hold', function () {
    $this->debit['principal_minor'] = 3700;
    $this->dispute->withdraw($this->scope, disputeCapture($this), 'payment:1', $this->debit);
    $this->dispute->lose($this->scope,'dp_1',['status' => 'lost', 'external_reference' => 'dp_1', 'occurred_at' => '2026-12-03T00:00:00Z']);
    expect($this->journal->balance($this->scope,'L_PROVIDER_DISPUTE','provider:42','AUD'))->toBe(0)
        ->and($this->journal->balance($this->scope,'L_PROVIDER_PENDING','provider:42','AUD'))->toBe(-100);
});
