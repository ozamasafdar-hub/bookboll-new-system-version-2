<?php

use App\Services\Accounting\Journal;
use App\Services\Accounting\PayoutPolicy;
use App\Services\Accounting\PayoutPosting;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
    DB::purge('sqlite');
    (require database_path('migrations/2026_12_06_130000_create_accounting_shadow_journal.php'))->up();
    $this->journal = new Journal;
    $this->scope = $this->journal->scope('testing', 'bookboll', 'acct_test');
    $this->payout = new PayoutPosting($this->journal);
    $base = ['currency' => 'AUD', 'location' => 'wise:balance:1'];
    $this->journal->post($this->scope, ['movement_id' => 'verified-opening', 'purpose' => 'opening', 'allocation_id' => 'pool',
        'actor' => 'test:approved-migration', 'reason' => 'Independent fixture: 800 provider + 400 company', 'occurred_at' => '2026-11-30T00:00:00Z', 'source' => []], [
            ['account' => 'A_WISE', 'owner' => 'treasury', 'side' => 'debit', 'amount_minor' => 120000] + $base,
            ['account' => 'L_PROVIDER_AVAILABLE', 'owner' => 'provider:42', 'side' => 'credit', 'amount_minor' => 80000] + $base,
            ['account' => 'L_COMPANY_DEFERRED', 'owner' => 'company', 'side' => 'credit', 'amount_minor' => 40000] + $base,
        ]);
    $this->request = ['id' => 'provider:2026-11:42', 'kind' => 'provider', 'owner' => 'provider:42', 'currency' => 'AUD', 'amount_minor' => 60000, 'fee_minor' => 1000,
        'recipient_snapshot' => ['id' => 'bank:1'], 'quote_id' => 'quote:1', 'cycle' => '2026-11', 'initiation' => 'month_end',
        'wise_location' => 'wise:balance:1', 'actor' => 'system:month-end', 'occurred_at' => '2026-12-01T00:00:00Z'];
});
afterEach(function () {
    DB::disconnect('sqlite');
});

function payoutFunding(array $request): array
{
    return ['transfer_id' => 'wise:transfer:'.$request['id'], 'bank_debit_id' => 'wise:debit:'.$request['id'],
        'debit_minor' => $request['amount_minor'], 'fee_minor' => $request['fee_minor'], 'fingerprint' => PayoutPolicy::fingerprint($request),
        'approval_actor' => 'superadmin:1', 'funding_confirmed' => true, 'occurred_at' => '2026-12-01T01:00:00Z'];
}

it('reserves monthly provider money once and does not give it to a company withdrawal', function () {
    $id = $this->payout->reserve($this->scope, $this->request);
    expect($this->payout->reserve($this->scope, $this->request))->toBe($id)
        ->and($this->journal->balance($this->scope, 'L_PROVIDER_AVAILABLE', 'provider:42', 'AUD'))->toBe(-20000);
    $company = array_merge($this->request, ['id' => 'company:1', 'kind' => 'company', 'owner' => 'company', 'initiation' => 'manual', 'amount_minor' => 40001]);
    expect(fn () => $this->payout->reserve($this->scope, $company))->toThrow(DomainException::class, 'owned');
    $company['amount_minor'] = 40000;
    $this->payout->reserve($this->scope, $company);
    expect($this->journal->balance($this->scope, 'A_WISE_RESERVE', 'treasury', 'AUD'))->toBe(40000);
});

it('keeps uncertain funding reserved and rejects changed approved facts', function () {
    $this->payout->reserve($this->scope, $this->request);
    expect(fn () => $this->payout->cancelUnfunded($this->scope, $this->request['id'], ['status' => 'timeout']))->toThrow(DomainException::class, 'retain');
    expect(fn () => $this->payout->funded($this->scope, $this->request['id'], array_merge(payoutFunding($this->request), ['debit_minor' => 60001])))->toThrow(DomainException::class, 'approved');
    expect($this->journal->balance($this->scope, 'L_PROVIDER_PAYOUT', 'provider:42', 'AUD'))->toBe(-60000)
        ->and($this->journal->balance($this->scope, 'A_WISE', 'treasury', 'AUD'))->toBe(120000);
});

it('accounts for funding sent and returned principal once with the recipient bearing the fee', function () {
    $r = $this->request;
    $this->payout->reserve($this->scope, $r);
    $proof = payoutFunding($r);
    $id = $this->payout->funded($this->scope, $r['id'], $proof);
    expect($this->payout->funded($this->scope, $r['id'], $proof))->toBe($id)
        ->and($this->journal->balance($this->scope, 'A_WISE', 'treasury', 'AUD'))->toBe(60000)
        ->and($this->journal->balance($this->scope, 'A_OUTBOUND', 'treasury', 'AUD'))->toBe(59000);
    $sent = ['status' => 'outgoing_payment_sent', 'transfer_id' => $proof['transfer_id'], 'occurred_at' => '2026-12-01T02:00:00Z'];
    $this->payout->sent($this->scope, $r['id'], $sent);
    expect($this->journal->balance($this->scope, 'L_PROVIDER_PAYOUT', 'provider:42', 'AUD'))->toBe(0);
    $return = ['bank_credit_id' => 'wise:return:1', 'transfer_id' => $proof['transfer_id'], 'currency' => 'AUD', 'returned_minor' => 59000,
        'bank_confirmed' => true, 'occurred_at' => '2026-12-02T00:00:00Z'];
    $returned = $this->payout->returned($this->scope, $r['id'], $return);
    expect($this->payout->returned($this->scope, $r['id'], $return))->toBe($returned)
        ->and($this->journal->balance($this->scope, 'L_PROVIDER_AVAILABLE', 'provider:42', 'AUD'))->toBe(-79000)
        ->and($this->journal->balance($this->scope, 'A_WISE', 'treasury', 'AUD'))->toBe(119000);
});

it('supports several actual partial return credits without releasing missing money', function () {
    $r = $this->request;
    $this->payout->reserve($this->scope, $r);
    $funding = payoutFunding($r);
    $this->payout->funded($this->scope, $r['id'], $funding);
    $proof = ['bank_credit_id' => 'wise:return:1', 'transfer_id' => $funding['transfer_id'], 'currency' => 'AUD', 'returned_minor' => 10000,
        'bank_confirmed' => true, 'occurred_at' => '2026-12-02T00:00:00Z'];
    $this->payout->returned($this->scope, $r['id'], $proof);
    $this->payout->returned($this->scope, $r['id'], array_merge($proof, ['bank_credit_id' => 'wise:return:2', 'returned_minor' => 49000]));
    expect($this->journal->balance($this->scope, 'A_OUTBOUND', 'treasury', 'AUD'))->toBe(0)
        ->and($this->journal->balance($this->scope, 'L_PROVIDER_AVAILABLE', 'provider:42', 'AUD'))->toBe(-79000);
    expect(fn () => $this->payout->returned($this->scope, $r['id'], array_merge($proof, ['bank_credit_id' => 'wise:return:3', 'returned_minor' => 1])))->toThrow(DomainException::class, 'exceeds');
});

it('keeps a manual company external payment out of bank cash and restores only returned cash', function () {
    $r = array_merge($this->request, ['id' => 'company:1', 'kind' => 'company', 'owner' => 'company', 'initiation' => 'manual', 'amount_minor' => 30000]);
    $this->payout->reserve($this->scope, $r);
    $proof = payoutFunding($r);
    $this->payout->funded($this->scope, $r['id'], $proof);
    $this->payout->sent($this->scope, $r['id'], ['status' => 'outgoing_payment_sent', 'transfer_id' => $proof['transfer_id'], 'occurred_at' => '2026-12-01T02:00:00Z']);
    expect($this->journal->balance($this->scope, 'S_COMPANY_DISBURSEMENT', 'company', 'AUD'))->toBe(30000)
        ->and($this->journal->balance($this->scope, 'A_COMPANY_BANK', 'company', 'AUD'))->toBe(0);
    $this->payout->returned($this->scope, $r['id'], ['bank_credit_id' => 'wise:return:company', 'transfer_id' => $proof['transfer_id'], 'currency' => 'AUD',
        'returned_minor' => 29000, 'bank_confirmed' => true, 'occurred_at' => '2026-12-02T00:00:00Z']);
    expect($this->journal->balance($this->scope, 'S_COMPANY_DISBURSEMENT', 'company', 'AUD'))->toBe(1000)
        ->and($this->journal->balance($this->scope, 'L_PROVIDER_AVAILABLE', 'provider:42', 'AUD'))->toBe(-80000);
});

it('does not reserve money already funded to Wise a second time', function () {
    $r = $this->request;
    $this->payout->reserve($this->scope, $r);
    $this->payout->funded($this->scope, $r['id'], payoutFunding($r));
    $company = array_merge($r,['id' => 'company:1', 'kind' => 'company', 'owner' => 'company', 'initiation' => 'manual', 'amount_minor' => 40000]);
    $this->payout->reserve($this->scope,$company);
    expect($this->journal->balance($this->scope,'A_WISE','treasury','AUD'))->toBe(20000)
        ->and($this->journal->balance($this->scope,'A_WISE_RESERVE','treasury','AUD'))->toBe(40000);
});
