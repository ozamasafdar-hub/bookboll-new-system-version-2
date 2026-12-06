<?php

use App\Services\Accounting\CapturePosting;
use App\Services\Accounting\DebtRecovery;
use App\Services\Accounting\Journal;
use App\Services\Accounting\RefundPosting;
use App\Services\Accounting\SettlementPosting;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
    DB::purge('sqlite');
    (require database_path('migrations/2026_12_06_130000_create_accounting_shadow_journal.php'))->up();
    $this->travelTo(CarbonImmutable::parse('2026-12-06T12:00:00Z'));
    $this->journal = new Journal;
    $this->scope = $this->journal->scope('testing', 'bookboll', 'acct_test');
    $this->settlement = new SettlementPosting($this->journal);
    $this->debt = new DebtRecovery($this->journal);
    $this->movement = ['id' => 'txn_1', 'charge_id' => 'ch_1', 'currency' => 'AUD', 'location' => 'stripe:acct_test',
        'gross_minor' => 4000, 'fee_minor' => 200, 'net_minor' => 3800, 'occurred_at' => '2026-12-01T00:00:00Z'];
    $this->receipt = ['id' => 'payment:1', 'operator' => 'provider', 'business_id' => 42, 'fee_payer' => 'provider',
        'gross_minor' => 4000, 'company_minor' => 400, 'processing_minor' => 200, 'original_currency' => 'QAR', 'original_gross_minor' => 10000];
    $this->capture = (new CapturePosting($this->journal))->post($this->scope, $this->movement, [$this->receipt]);
    $this->payout = ['id' => 'po_1', 'automatic' => true, 'status' => 'paid', 'reconciliation_status' => 'completed',
        'currency' => 'AUD', 'amount_minor' => 3800, 'balance_transaction_ids' => ['txn_1'], 'created_at' => '2026-12-02T09:00:00Z'];
    $this->bank = ['stripe_payout_id' => 'po_1', 'stripe_status' => 'paid', 'currency' => 'AUD', 'amount_minor' => 3800,
        'matched' => true, 'statement_id' => 'wise:statement:1', 'wise_location' => 'wise:balance:1', 'received_at' => '2026-12-03T00:00:00Z'];
});
afterEach(function () {
    DB::disconnect('sqlite');
});

it('holds adjusted payout batches until their complete debit and credit reconciliation exists', function () {
    $refund = new RefundPosting($this->journal);
    $refund->authorize($this->scope, ['id' => 're_batch', 'capture_event_id' => $this->capture, 'receipt_id' => 'payment:1', 'original_minor' => 10000, 'company_minor' => 400,
        'actor' => 'superadmin:1', 'reason' => 'Full refund', 'occurred_at' => '2026-12-01T01:00:00Z']);
    $refund->settle($this->scope, 're_batch', ['status' => 'succeeded', 'currency' => 'AUD', 'charge_id' => 'ch_1', 'original_minor' => 10000, 'principal_minor' => 4000,
        'fee_minor' => 0, 'balance_transaction_id' => 'txn_batch_refund', 'cash_account' => 'A_STRIPE_AVAILABLE', 'occurred_at' => '2026-12-01T02:00:00Z']);
    $this->settlement->available($this->scope, $this->capture, ['id' => 'txn_1', 'status' => 'available', 'currency' => 'AUD', 'available_on' => '2026-12-02T00:00:00Z']);
    expect(fn () => $this->settlement->depart($this->scope, $this->payout, [$this->capture]))->toThrow(DomainException::class, 'netted-batch');
    expect(accountingSum($this, 'L_PROVIDER_AVAILABLE', 'provider:42'))->toBe(0);
});

function accountingClear($t): array
{
    $t->settlement->available($t->scope, $t->capture, ['id' => 'txn_1', 'status' => 'available', 'currency' => 'AUD', 'available_on' => '2026-12-02T00:00:00Z']);
    $departure = $t->settlement->depart($t->scope, $t->payout, [$t->capture]);

    return $t->settlement->arrive($t->scope, $departure, $t->bank);
}
function accountingDebt($t, string $id, int $amount, string $currency = 'QAR', string $owner = 'provider:42', bool $provisional = false): int
{
    return $t->debt->assess($t->scope, ['id' => $id, 'amount_minor' => $amount, 'currency' => $currency, 'owner' => $owner,
        'due_at' => '2026-11-30T00:00:00Z', 'actor' => 'system:source-fee', 'reason' => 'Saved offline system fee', 'provisional' => $provisional]);
}
function accountingSum($t, string $account, string $owner): int
{
    return array_sum(array_column(array_filter($t->journal->balances($t->scope), fn ($b) => $b['account'] === $account && $b['owner'] === $owner), 'balance_minor'));
}

it('never releases on a Wednesday or Stripe availability alone, and releases on actual Thursday bank arrival', function () {
    expect(accountingSum($this, 'L_PROVIDER_AVAILABLE', 'provider:42'))->toBe(0);
    $this->settlement->available($this->scope, $this->capture, ['id' => 'txn_1', 'status' => 'available', 'currency' => 'AUD', 'available_on' => '2026-12-02T00:00:00Z']);
    expect(accountingSum($this, 'L_PROVIDER_AVAILABLE', 'provider:42'))->toBe(0);
    $departure = $this->settlement->depart($this->scope, $this->payout, [$this->capture]);
    expect(accountingSum($this, 'A_STRIPE_TRANSIT', 'treasury'))->toBe(3800)->and(accountingSum($this, 'L_PROVIDER_AVAILABLE', 'provider:42'))->toBe(0);
    expect(fn () => $this->settlement->arrive($this->scope, $departure, array_merge($this->bank, ['matched' => false])))->toThrow(DomainException::class);
    $result = $this->settlement->arrive($this->scope, $departure, $this->bank);
    expect($this->settlement->arrive($this->scope, $departure, $this->bank))->toBe($result);
    expect(accountingSum($this, 'L_PROVIDER_AVAILABLE', 'provider:42'))->toBe(-3400)
        ->and(accountingSum($this, 'A_WISE', 'treasury'))->toBe(3800)->and(accountingSum($this, 'A_STRIPE_TRANSIT', 'treasury'))->toBe(0);
});

it('rejects duplicate payout membership and missing or mismatched batch evidence', function () {
    $this->settlement->available($this->scope, $this->capture, ['id' => 'txn_1', 'status' => 'available', 'currency' => 'AUD', 'available_on' => '2026-12-02T00:00:00Z']);
    expect(fn () => $this->settlement->depart($this->scope, array_merge($this->payout, ['balance_transaction_ids' => ['txn_1', 'txn_missing']]), [$this->capture]))->toThrow(DomainException::class, 'missing');
    $departure = $this->settlement->depart($this->scope, $this->payout, [$this->capture]);
    expect(fn () => $this->settlement->depart($this->scope, array_merge($this->payout, ['id' => 'po_2']), [$this->capture]))->toThrow(DomainException::class, 'different payout');
    $this->settlement->arrive($this->scope, $departure, $this->bank);
    expect(fn () => $this->settlement->arrive($this->scope, $departure, array_merge($this->bank, ['statement_id' => 'wise:statement:2'])))->toThrow(DomainException::class, 'another Wise');
});

it('collects finalized debt once using the actual funding conversion with no second income or cash', function () {
    accountingDebt($this, 'offline:1', 1000);
    expect(accountingSum($this, 'A_WISE', 'treasury'))->toBe(0);
    expect(fn () => $this->debt->collect($this->scope, ['release_event_id' => $this->capture]))->toThrow(DomainException::class, 'bank-proven');
    $release = accountingClear($this)['release_event_ids'][0];
    $before = accountingSum($this, 'L_COMPANY_DEFERRED', 'company');
    $r = $this->debt->collect($this->scope, ['release_event_id' => $release]);
    expect($r[0]['original_minor'])->toBe(1000)->and($r[0]['settlement_minor'])->toBe(400);
    expect($this->debt->collect($this->scope, ['release_event_id' => $release]))->toBe([]);
    expect(accountingSum($this, 'L_COMPANY_DEFERRED', 'company'))->toBe($before)
        ->and(accountingSum($this, 'L_PROVIDER_AVAILABLE', 'provider:42'))->toBe(-3000)
        ->and(accountingSum($this, 'A_WISE', 'treasury'))->toBe(3800);
    // Refunds cannot delete or rewrite the completed unrelated fee collection.
    expect(fn () => DB::table('accounting_debt_collections')->delete())->toThrow(QueryException::class);
});

it('protects other providers and provisional disputes and recovers already fixed AUD debt without reconversion', function () {
    accountingDebt($this, 'other-provider', 9999, 'QAR', 'provider:43');
    accountingDebt($this, 'provisional', 9999, 'AUD', 'provider:42', true);
    $fixed = accountingDebt($this, 'fixed-refund', 100, 'AUD');
    $release = accountingClear($this)['release_event_ids'][0];
    expect($this->debt->collect($this->scope, ['release_event_id' => $release]))
        ->toBe([['debt_id' => $fixed, 'original_minor' => 100, 'settlement_minor' => 100]]);
    expect(accountingSum($this, 'L_PROVIDER_AVAILABLE', 'provider:42'))->toBe(-3300);
});

it('caps debt recovery at unreserved funds and preserves the uncollected original-currency remainder', function () {
    $first = accountingDebt($this, 'first', 1000);
    $second = accountingDebt($this, 'second', 10000);
    $release = accountingClear($this)['release_event_ids'][0];
    $this->journal->post($this->scope, ['movement_id' => 'payout:held', 'purpose' => 'payout_reserve', 'allocation_id' => 'provider:42',
        'actor' => 'superadmin:1', 'reason' => 'Reserved payout', 'occurred_at' => '2026-12-04T00:00:00Z', 'source' => []], [
            ['account' => 'L_PROVIDER_AVAILABLE', 'owner' => 'provider:42', 'currency' => 'AUD', 'location' => 'wise:balance:1', 'side' => 'debit', 'amount_minor' => 3000],
            ['account' => 'L_PROVIDER_PAYOUT', 'owner' => 'provider:42', 'currency' => 'AUD', 'location' => 'wise:balance:1', 'side' => 'credit', 'amount_minor' => 3000],
        ]);
    $r = $this->debt->collect($this->scope,['release_event_id' => $release]);
    expect($r)->toBe([['debt_id' => $first, 'original_minor' => 1000, 'settlement_minor' => 400]]);
    expect((int) DB::table('accounting_debt_collections')->where('debt_id',$second)->sum('original_minor'))->toBe(0)
        ->and(accountingSum($this,'L_PROVIDER_AVAILABLE','provider:42'))->toBe(0)
        ->and(accountingSum($this,'L_PROVIDER_PAYOUT','provider:42'))->toBe(-3000);
});
