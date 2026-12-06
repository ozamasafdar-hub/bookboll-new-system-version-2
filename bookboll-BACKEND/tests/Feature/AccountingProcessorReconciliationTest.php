<?php

use App\Services\Accounting\CapturePosting;
use App\Services\Accounting\DebtRecovery;
use App\Services\Accounting\DisputePosting;
use App\Services\Accounting\Journal;
use App\Services\Accounting\NettedSettlementPosting;
use App\Services\Accounting\ProcessorReconciliation;
use App\Services\Accounting\ProcessorStatementImport;
use App\Services\Accounting\RefundPosting;
use App\Services\Accounting\SettlementPosting;
use App\Services\StripeWalletGateway;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
    DB::purge('sqlite');
    (require database_path('migrations/2026_12_06_130000_create_accounting_shadow_journal.php'))->up();
    (require database_path('migrations/2026_12_06_140000_create_accounting_processor_reconciliation.php'))->up();
    $this->journal = new Journal;
    $this->scope = $this->journal->scope('testing', 'bookboll', 'acct_test');
    $this->processor = new ProcessorReconciliation($this->journal);
    $this->settlement = new NettedSettlementPosting($this->journal, $this->processor);
});
afterEach(fn () => DB::disconnect('sqlite'));

function processorTransaction(string $id, int $amount, int $fee = 0, string $type = 'charge', string $source = 'ch_1'): array
{
    return ['id' => $id, 'processor_account' => 'acct_test', 'source' => $source, 'type' => $type,
        'currency' => 'aud', 'amount' => $amount, 'fee' => $fee, 'net' => $amount - $fee,
        'created' => CarbonImmutable::parse('2026-12-01T00:00:00Z')->timestamp,
        'status' => 'available', 'available_on' => CarbonImmutable::parse('2026-12-02T00:00:00Z')->timestamp];
}
function processorCapture($t, int $n = 1, int $business = 42): array
{
    $transaction = processorTransaction('txn_'.$n, 10000, 300, 'charge', 'ch_'.$n);
    $receipt = ['id' => 'payment:'.$n, 'operator' => 'provider', 'business_id' => $business, 'fee_payer' => 'provider',
        'gross_minor' => 10000, 'company_minor' => 1000, 'processing_minor' => 300, 'original_currency' => 'QAR', 'original_gross_minor' => 25000];
    $capture = (new CapturePosting($t->journal))->post($t->scope, ['id' => $transaction['id'], 'charge_id' => 'ch_'.$n,
        'currency' => 'AUD', 'location' => 'stripe:acct_test', 'gross_minor' => 10000, 'fee_minor' => 300, 'net_minor' => 9700,
        'occurred_at' => '2026-12-01T00:00:00Z'], [$receipt]);
    $t->processor->register($t->scope, $transaction, [$capture]);
    $t->processor->available($t->scope, $transaction);

    return [$capture, $transaction, $receipt];
}
function processorPayout($t, string $id, array $members, int $net): array
{
    $departure = $t->settlement->depart($t->scope, ['id' => $id, 'processor_account' => 'acct_test', 'automatic' => true,
        'status' => 'paid', 'reconciliation_status' => 'completed', 'currency' => 'AUD', 'amount_minor' => $net,
        'balance_transaction_ids' => $members, 'created_at' => '2026-12-02T09:00:00Z']);
    $bank = ['stripe_payout_id' => $id, 'stripe_status' => 'paid', 'currency' => 'AUD', 'amount_minor' => $net,
        'matched' => true, 'statement_id' => 'wise:'.$id, 'wise_location' => 'wise:balance:1', 'received_at' => '2026-12-03T00:00:00Z'];

    return [$departure, $bank];
}

it('reconciles a mixed refund batch and releases only the unaffected saved shares', function () {
    [$capture] = processorCapture($this);
    processorCapture($this, 2, 43);
    $refund = new RefundPosting($this->journal);
    $refund->authorize($this->scope, ['id' => 're_1', 'capture_event_id' => $capture, 'receipt_id' => 'payment:1',
        'original_minor' => 25000, 'company_minor' => 1000, 'actor' => 'superadmin:1', 'reason' => 'Full refund', 'occurred_at' => '2026-12-01T01:00:00Z']);
    $settled = $refund->settle($this->scope, 're_1', ['status' => 'succeeded', 'currency' => 'AUD', 'charge_id' => 'ch_1',
        'original_minor' => 25000, 'principal_minor' => 10000, 'fee_minor' => 0, 'balance_transaction_id' => 'txn_refund',
        'cash_account' => 'A_STRIPE_AVAILABLE', 'occurred_at' => '2026-12-01T02:00:00Z']);
    $txn = processorTransaction('txn_refund', -10000, 0, 'refund', 're_1');
    $this->processor->register($this->scope, $txn, [$settled]);
    expect($this->processor->available($this->scope, $txn))->toBeNull();
    [$dep, $bank] = processorPayout($this, 'po_1', ['txn_1', 'txn_2', 'txn_refund'], 9400);
    expect($this->journal->balance($this->scope, 'L_PROVIDER_AVAILABLE', 'provider:43', 'AUD'))->toBe(0);
    $arrival = $this->settlement->arrive($this->scope, $dep, $bank);
    expect($this->settlement->arrive($this->scope, $dep, $bank))->toBe($arrival)
        ->and($this->journal->balance($this->scope, 'A_WISE', 'treasury', 'AUD'))->toBe(9400)
        ->and($this->journal->balance($this->scope, 'A_STRIPE_AVAILABLE', 'treasury', 'AUD'))->toBe(0)
        ->and($this->journal->balance($this->scope, 'L_PROVIDER_AVAILABLE', 'provider:42', 'AUD'))->toBe(0)
        ->and($this->journal->balance($this->scope, 'L_PROVIDER_AVAILABLE', 'provider:43', 'AUD'))->toBe(-8700)
        ->and($this->journal->balance($this->scope, 'D_PROVIDER', 'provider:42', 'AUD'))->toBe(300);
});

it('requires the separate dispute fee component before accepting one combined processor debit', function () {
    [$capture] = processorCapture($this);
    $dispute = new DisputePosting($this->journal);
    $held = $dispute->withdraw($this->scope, $capture, 'payment:1', ['id' => 'dp_1', 'balance_transaction_id' => 'txn_dispute',
        'charge_id' => 'ch_1', 'currency' => 'AUD', 'original_minor' => 25000, 'principal_minor' => 10000, 'occurred_at' => '2026-12-01T01:00:00Z']);
    $transaction = processorTransaction('txn_dispute', -10000, 2500, 'adjustment', 'dp_1');
    expect(fn () => $this->processor->register($this->scope, $transaction, [$held]))->toThrow(DomainException::class, 'components');
    $fee = $dispute->fee($this->scope, 'dp_1', ['balance_transaction_id' => 'txn_dispute', 'currency' => 'AUD',
        'amount_minor' => 2500, 'occurred_at' => '2026-12-01T01:00:00Z']);
    $id = $this->processor->register($this->scope, $transaction, [$held, $fee]);
    expect($this->processor->register($this->scope, $transaction, [$fee, $held]))->toBe($id);
    $this->processor->available($this->scope, $transaction);
    expect($this->journal->balance($this->scope, 'A_STRIPE_AVAILABLE', 'treasury', 'AUD'))->toBe(-2800);
});

it('does not release an unbanked dispute return with the original payment batch', function () {
    [$capture] = processorCapture($this);
    processorCapture($this, 2, 43);
    $dispute = new DisputePosting($this->journal);
    $held = $dispute->withdraw($this->scope, $capture, 'payment:1', ['id' => 'dp_1', 'balance_transaction_id' => 'txn_dispute',
        'charge_id' => 'ch_1', 'currency' => 'AUD', 'original_minor' => 25000, 'principal_minor' => 10000, 'occurred_at' => '2026-12-01T01:00:00Z']);
    $debit = processorTransaction('txn_dispute', -10000, 0, 'adjustment', 'dp_1');
    $this->processor->register($this->scope, $debit, [$held]);
    $this->processor->available($this->scope, $debit);
    $returned = $dispute->returnPrincipal($this->scope, 'dp_1', ['status' => 'won', 'balance_transaction_id' => 'txn_return',
        'currency' => 'AUD', 'amount_minor' => 10000, 'occurred_at' => '2026-12-02T00:00:00Z']);
    $credit = processorTransaction('txn_return', 10000, 0, 'adjustment', 'dp_1');
    $this->processor->register($this->scope, $credit, [$returned]);
    $this->processor->available($this->scope, $credit);
    [$dep, $bank] = processorPayout($this, 'po_1', ['txn_1', 'txn_2', 'txn_dispute'], 9400);
    $first = $this->settlement->arrive($this->scope, $dep, $bank);
    expect($this->journal->balance($this->scope, 'L_PROVIDER_AVAILABLE', 'provider:42', 'AUD'))->toBe(0);
    [$dep2, $bank2] = processorPayout($this, 'po_2', ['txn_return'], 10000);
    $returnedRelease = $this->settlement->arrive($this->scope, $dep2, $bank2);
    expect($this->journal->balance($this->scope, 'L_PROVIDER_AVAILABLE', 'provider:42', 'AUD'))->toBe(-8700)
        ->and($this->settlement->arrive($this->scope, $dep, $bank))->toBe($first);
    $debt = new DebtRecovery($this->journal);
    foreach (['QAR' => 1000, 'AUD' => 100] as $currency => $amount) {
        $debt->assess($this->scope, ['id' => 'debt:'.$currency, 'owner' => 'provider:42', 'currency' => $currency,
            'amount_minor' => $amount, 'due_at' => '2020-01-01T00:00:00Z', 'actor' => 'system:source', 'reason' => 'Existing finalized debt']);
    }
    $collected = $debt->collect($this->scope, ['release_event_id' => $returnedRelease['release_event_ids'][0]]);
    expect(array_column($collected, 'settlement_minor'))->toBe([100])
        ->and($this->journal->balance($this->scope, 'D_PROVIDER', 'provider:42', 'QAR'))->toBe(1000);
});

it('records unidentified external refund cash and holds the affected batch', function () {
    processorCapture($this);
    $transaction = processorTransaction('txn_unknown_refund', -2000, 0, 'refund', 're_unknown');
    $id = $this->processor->unallocated($this->scope, $transaction);
    expect($this->processor->unallocated($this->scope, $transaction))->toBe($id);
    $this->processor->available($this->scope, $transaction);
    expect($this->journal->balance($this->scope, 'A_PROCESSOR_UNALLOCATED', 'unallocated', 'AUD'))->toBe(2000)
        ->and($this->journal->balance($this->scope, 'A_STRIPE_AVAILABLE', 'treasury', 'AUD'))->toBe(7700);
    expect(fn () => processorPayout($this, 'po_1', ['txn_1', 'txn_unknown_refund'], 7700))->toThrow(DomainException::class, 'unallocated');
    expect(fn () => DB::table('accounting_processor_movements')->where('id', $id)->update(['net_minor' => 0]))->toThrow(QueryException::class);
});

it('rejects changed evidence, wrong accounts, duplicate members and missing batch amounts', function () {
    [$capture, $txn] = processorCapture($this);
    expect(fn () => $this->processor->register($this->scope, array_replace($txn, ['amount' => 11000, 'net' => 10700]), [$capture]))->toThrow(DomainException::class, 'changed');
    expect(fn () => $this->processor->register($this->scope, array_replace($txn, ['processor_account' => 'acct_other']), [$capture]))->toThrow(DomainException::class);
    expect(fn () => processorPayout($this, 'po_1', ['txn_1', 'txn_1'], 19400))->toThrow(DomainException::class, 'Duplicate');
    expect(fn () => processorPayout($this, 'po_1', ['txn_1'], 9600))->toThrow(DomainException::class, 'reconcile');
    [$dep, $bank] = processorPayout($this, 'po_1', ['txn_1'], 9700);
    expect(fn () => processorPayout($this, 'po_2', ['txn_1'], 9700))->toThrow(DomainException::class, 'another payout');
    expect(fn () => $this->settlement->arrive($this->scope, $dep, array_replace($bank, ['matched' => false])))->toThrow(DomainException::class);
    $this->settlement->arrive($this->scope, $dep, $bank);
    expect(fn () => $this->settlement->arrive($this->scope, $dep, array_replace($bank, ['statement_id' => 'wise:other'])))->toThrow(DomainException::class, 'different bank');
});

it('cannot capture external cash again after initially recording it as unallocated', function () {
    $txn = processorTransaction('txn_1', 10000, 300);
    $this->processor->unallocated($this->scope, $txn);
    expect(fn () => processorCapture($this))->toThrow(DomainException::class, 'reclassification');
    expect($this->journal->balance($this->scope, 'A_STRIPE_PENDING', 'treasury', 'AUD'))->toBe(9700)
        ->and(DB::table('accounting_events')->where('purpose', 'capture_and_processing')->count())->toBe(0);
});

it('never papers over an incomplete known cash allocation with a second suspense posting', function () {
    [$capture, $txn] = processorCapture($this);
    $other = array_replace($txn, ['id' => 'txn_other']);
    expect(fn () => $this->processor->register($this->scope, $other, [$capture]))->toThrow(DomainException::class, 'exact');
    expect($this->processor->unallocated($this->scope, $txn))->toBe($this->processor->movement($this->scope, 'txn_1')->id);
});

it('preserves exact source and fee components even when a changed gross has the same net', function () {
    $transaction = processorTransaction('txn_new', 10000, 300, 'charge', 'ch_new');
    $receipt = ['id' => 'payment:new', 'operator' => 'bookboll', 'fee_payer' => 'bookboll', 'gross_minor' => 10000,
        'company_minor' => 10000, 'processing_minor' => 300, 'original_currency' => 'AUD', 'original_gross_minor' => 10000];
    $capture = (new CapturePosting($this->journal))->post($this->scope, ['id' => 'txn_new', 'charge_id' => 'ch_new', 'currency' => 'AUD',
        'location' => 'stripe:acct_test', 'gross_minor' => 10000, 'fee_minor' => 300, 'net_minor' => 9700, 'occurred_at' => '2026-12-01T00:00:00Z'], [$receipt]);
    expect(fn () => $this->processor->register($this->scope, array_replace($transaction, ['amount' => 10100, 'fee' => 400]), [$capture]))->toThrow(DomainException::class, 'components');
    expect(fn () => $this->processor->register($this->scope, array_replace($transaction, ['source' => 'ch_other']), [$capture]))->toThrow(DomainException::class, 'source');
    expect(fn () => $this->processor->unallocated($this->scope, $transaction))->toThrow(DomainException::class, 'not posted again');
});

it('durably queues unknown external costs without inventing an owner or losing actual cash', function () {
    $import = new ProcessorStatementImport($this->journal, $this->processor);
    $transaction = array_replace(processorTransaction('txn_fee', 0, 100, 'stripe_fee'), ['source' => null]);
    $result = $import->transaction($this->scope, $transaction);
    expect($result['status'])->toBe('allocation_review')
        ->and($this->journal->balance($this->scope, 'A_STRIPE_AVAILABLE', 'treasury', 'AUD'))->toBe(-100)
        ->and($import->transaction($this->scope, $transaction))->toBe($result);
    expect(DB::table('accounting_evidence')->where('source_id', 'processor-case:txn_fee')->count())->toBe(1);
});

it('cannot move the same capture to available twice through the old and new adapters', function () {
    [$capture, $transaction] = processorCapture($this);
    $before = $this->journal->balance($this->scope, 'A_STRIPE_AVAILABLE', 'treasury', 'AUD');
    (new SettlementPosting($this->journal))->available($this->scope, $capture, [
        'id' => $transaction['id'], 'status' => 'available', 'currency' => 'AUD', 'available_on' => '2026-12-02T00:00:00Z']);
    expect($this->journal->balance($this->scope, 'A_STRIPE_AVAILABLE', 'treasury', 'AUD'))->toBe($before);
});

it('reconciles a complete gateway response through the command without claiming a bank arrival', function () {
    [, $transaction] = processorCapture($this);
    config(['accounting.shadow_enabled' => true]);
    $gateway = Mockery::mock(StripeWalletGateway::class);
    $gateway->shouldReceive('accountId')->once()->andReturn('acct_test');
    $gateway->shouldReceive('payout')->with('po_test')->once()->andReturn(['id' => 'po_test', 'automatic' => true,
        'status' => 'paid', 'reconciliation_status' => 'completed', 'amount' => 9700, 'currency' => 'aud',
        'balance_transaction' => 'txn_payout', 'created' => 1796169600]);
    $gateway->shouldReceive('transactions')->with('po_test')->once()->andReturn([
        $transaction, processorTransaction('txn_payout', -9700, 0, 'payout', 'po_test'),
    ]);
    app()->instance(StripeWalletGateway::class, $gateway);
    $this->artisan('accounting:reconcile-processor', ['--processor-account' => 'acct_test', '--environment' => 'testing', '--payout' => 'po_test'])->assertExitCode(0);
    expect($this->journal->balance($this->scope, 'A_WISE', 'treasury', 'AUD'))->toBe(0)
        ->and($this->journal->balance($this->scope, 'L_PROVIDER_AVAILABLE', 'provider:42', 'AUD'))->toBe(0)
        ->and($this->journal->balance($this->scope, 'A_STRIPE_TRANSIT', 'treasury', 'AUD'))->toBe(9700);
});

it('refuses a connected-account mismatch before reading or recording payouts', function () {
    config(['accounting.shadow_enabled' => true]);
    $gateway = Mockery::mock(StripeWalletGateway::class);
    $gateway->shouldReceive('accountId')->once()->andReturn('acct_other');
    $gateway->shouldNotReceive('payout');
    app()->instance(StripeWalletGateway::class, $gateway);
    $this->artisan('accounting:reconcile-processor', ['--processor-account' => 'acct_test', '--environment' => 'testing', '--payout' => 'po_test'])->assertExitCode(1);
    expect(DB::table('accounting_events')->count())->toBe(0);
});
