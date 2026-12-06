<?php

use App\Services\Accounting\CapturePosting;
use App\Services\Accounting\DebtRecovery;
use App\Services\Accounting\Journal;
use App\Services\Accounting\RefundPosting;
use App\Services\Accounting\SettlementPosting;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
    DB::purge('sqlite');
    (require database_path('migrations/2026_12_06_130000_create_accounting_shadow_journal.php'))->up();
    $this->travelTo(CarbonImmutable::parse('2026-12-06T00:00:00Z'));
    $this->journal = new Journal;
    $this->scope = $this->journal->scope('testing', 'bookboll', 'acct_test');
    $this->refund = new RefundPosting($this->journal);
    $this->movement = ['id' => 'txn_receipt', 'charge_id' => 'ch_receipt', 'currency' => 'AUD', 'location' => 'stripe:acct_test',
        'gross_minor' => 4000, 'fee_minor' => 200, 'net_minor' => 3800, 'occurred_at' => '2026-12-01T00:00:00Z'];
    $this->receipt = ['id' => 'payment:1', 'operator' => 'provider', 'business_id' => 42, 'fee_payer' => 'provider', 'gross_minor' => 4000,
        'company_minor' => 400, 'processing_minor' => 200, 'original_currency' => 'QAR', 'original_gross_minor' => 10000];
});
afterEach(function () {
    DB::disconnect('sqlite');
});

function refundCapture($t): int
{
    return (new CapturePosting($t->journal))->post($t->scope, $t->movement, [$t->receipt]);
}
function refundRequest(int $capture): array
{
    return ['id' => 're_test', 'capture_event_id' => $capture, 'receipt_id' => 'payment:1', 'original_minor' => 10000, 'company_minor' => 400,
        'actor' => 'superadmin:1', 'reason' => 'Existing full refund entitlement', 'occurred_at' => '2026-12-06T00:00:00Z'];
}
function refundProof(int $principal = 4000): array
{
    return ['status' => 'succeeded', 'currency' => 'AUD', 'charge_id' => 'ch_receipt', 'original_minor' => 10000, 'principal_minor' => $principal,
        'fee_minor' => 0, 'balance_transaction_id' => 'txn_refund', 'cash_account' => 'A_STRIPE_AVAILABLE', 'occurred_at' => '2026-12-06T01:00:00Z'];
}

it('keeps original processing fees and records full provider refund shortfall as debt', function () {
    $capture = refundCapture($this);
    $request = refundRequest($capture);
    $auth = $this->refund->authorize($this->scope, $request);
    expect($this->refund->authorize($this->scope, $request))->toBe($auth);
    expect($this->journal->balance($this->scope, 'D_PROVIDER', 'provider:42', 'AUD'))->toBe(200)
        ->and($this->journal->balance($this->scope, 'L_REFUND', 'customer', 'AUD'))->toBe(-4000)
        ->and(DB::table('accounting_debts')->count())->toBe(0);
    $settled = $this->refund->settle($this->scope, 're_test', refundProof());
    expect($this->refund->settle($this->scope, 're_test', refundProof()))->toBe($settled);
    expect($this->journal->balance($this->scope, 'L_REFUND', 'customer', 'AUD'))->toBe(0)
        ->and((int) DB::table('accounting_debts')->value('amount_minor'))->toBe(200);
});

it('allocates refund FX and actual extra processing fee to the original payer', function (string $payer) {
    $this->receipt['fee_payer'] = $payer;
    $capture = refundCapture($this);
    $this->refund->authorize($this->scope, refundRequest($capture));
    $this->refund->settle($this->scope, 're_test', array_merge(refundProof(4100), ['fee_minor' => 25]));
    if ($payer === 'provider') {
        expect($this->journal->balance($this->scope, 'D_PROVIDER', 'provider:42', 'AUD'))->toBe(325)
            ->and($this->journal->balance($this->scope, 'E_PROCESSING', 'company', 'AUD'))->toBe(0);
    } else {
        expect($this->journal->balance($this->scope, 'D_PROVIDER', 'provider:42', 'AUD'))->toBe(0)
            ->and($this->journal->balance($this->scope, 'E_PROCESSING', 'company', 'AUD'))->toBe(225)
            ->and($this->journal->balance($this->scope, 'E_FX', 'company', 'AUD'))->toBe(100);
    }
})->with(['provider', 'bookboll']);

it('applies provider FX gain against linked refund debt before creating a pending entitlement', function () {
    $capture = refundCapture($this);
    $this->refund->authorize($this->scope, refundRequest($capture));
    $this->refund->settle($this->scope, 're_test', refundProof(3700));
    expect($this->journal->balance($this->scope, 'D_PROVIDER', 'provider:42', 'AUD'))->toBe(0)
        ->and($this->journal->balance($this->scope, 'L_PROVIDER_PENDING', 'provider:42', 'AUD'))->toBe(-100)
        ->and($this->journal->balance($this->scope, 'L_PROVIDER_AVAILABLE', 'provider:42', 'AUD'))->toBe(0);
});

it('keeps ambiguous failures reserved and exactly restores a proven no-effect failure', function () {
    $capture = refundCapture($this);
    $this->refund->authorize($this->scope, refundRequest($capture));
    expect(fn () => $this->refund->failBeforeCash($this->scope, 're_test', ['status' => 'timeout']))->toThrow(DomainException::class, 'timeout');
    $proof = ['status' => 'failed', 'no_cash_movement' => true, 'external_reference' => 're_test', 'occurred_at' => '2026-12-06T01:00:00Z'];
    $first = $this->refund->failBeforeCash($this->scope, 're_test', $proof);
    expect($this->refund->failBeforeCash($this->scope, 're_test', $proof))->toBe($first)
        ->and($this->journal->balance($this->scope, 'L_PROVIDER_PENDING', 'provider:42', 'AUD'))->toBe(-3400)
        ->and($this->journal->balance($this->scope, 'L_REFUND', 'customer', 'AUD'))->toBe(0)
        ->and($this->journal->balance($this->scope, 'D_PROVIDER', 'provider:42', 'AUD'))->toBe(0);
});

it('requires reviewed partial allocations and rejects double compensation', function () {
    $capture = refundCapture($this);
    $request = array_merge(refundRequest($capture), ['original_minor' => 5000, 'company_minor' => 0]);
    expect(fn () => $this->refund->authorize($this->scope, $request))->toThrow(DomainException::class, 'reviewed');
    $request['allocation_review'] = 'superadmin:1 / refundable items A and B, retained service fee';
    $this->refund->authorize($this->scope, $request);
    expect($this->journal->balance($this->scope, 'L_COMPANY_DEFERRED', 'company', 'AUD'))->toBe(-400);
    expect(fn () => $this->refund->authorize($this->scope, array_merge($request, ['id' => 're_other', 'original_minor' => 6000])))->toThrow(DomainException::class, 'remaining principal');
});

it('preserves a collected unrelated system fee and creates only the new refund debt', function () {
    $capture = refundCapture($this);
    $settlement = new SettlementPosting($this->journal);
    $debt = new DebtRecovery($this->journal);
    $debt->assess($this->scope, ['id' => 'offline:1', 'owner' => 'provider:42', 'currency' => 'QAR', 'amount_minor' => 1000,
        'due_at' => '2026-11-30T00:00:00Z', 'actor' => 'system:offline', 'reason' => 'Valid system fee']);
    $settlement->available($this->scope, $capture, ['id' => 'txn_receipt', 'status' => 'available', 'currency' => 'AUD', 'available_on' => '2026-12-02T00:00:00Z']);
    $departure = $settlement->depart($this->scope, ['id' => 'po_1', 'automatic' => true, 'status' => 'paid', 'reconciliation_status' => 'completed',
        'currency' => 'AUD', 'amount_minor' => 3800, 'balance_transaction_ids' => ['txn_receipt'], 'created_at' => '2026-12-02T09:00:00Z'], [$capture]);
    $release = $settlement->arrive($this->scope, $departure, ['stripe_payout_id' => 'po_1', 'stripe_status' => 'paid', 'currency' => 'AUD', 'amount_minor' => 3800,
        'matched' => true, 'statement_id' => 'wise:1', 'wise_location' => 'wise:balance:1', 'received_at' => '2026-12-03T00:00:00Z']);
    $debt->collect($this->scope, ['release_event_id' => $release['release_event_ids'][0]]);
    $this->refund->authorize($this->scope, refundRequest($capture));
    $this->refund->settle($this->scope, 're_test', refundProof());
    expect((int) DB::table('accounting_debt_collections')->sum('settlement_minor'))->toBe(400)
        ->and($this->journal->balance($this->scope, 'D_PROVIDER', 'provider:42', 'AUD'))->toBe(600)
        ->and($this->journal->balance($this->scope, 'D_PROVIDER', 'provider:42', 'QAR'))->toBe(0)
        ->and($this->journal->balance($this->scope, 'L_COMPANY_DEFERRED', 'company', 'QAR'))->toBe(-1000);
});

it('does not spend a reserved provider payout during refund authorization', function () {
    $capture = refundCapture($this);
    $this->journal->post($this->scope, ['movement_id' => 'existing-payout', 'purpose' => 'reserve', 'allocation_id' => 'provider:42',
        'actor' => 'superadmin:1', 'reason' => 'Previously reserved payout', 'occurred_at' => '2026-12-02T00:00:00Z', 'source' => []], [
            ['account' => 'L_PROVIDER_PENDING', 'owner' => 'provider:42', 'currency' => 'AUD', 'location' => 'stripe:acct_test', 'lot' => 'payment:1', 'side' => 'debit', 'amount_minor' => 3400],
            ['account' => 'L_PROVIDER_PAYOUT', 'owner' => 'provider:42', 'currency' => 'AUD', 'location' => 'wise:balance:1', 'lot' => 'payment:1', 'side' => 'credit', 'amount_minor' => 3400],
        ]);
    $this->refund->authorize($this->scope,refundRequest($capture));
    expect($this->journal->balance($this->scope,'L_PROVIDER_PAYOUT','provider:42','AUD'))->toBe(-3400)
        ->and($this->journal->balance($this->scope,'D_PROVIDER','provider:42','AUD'))->toBe(3600);
});
