<?php

use App\Services\Accounting\CapturePosting;
use App\Services\Accounting\ExactAmount;
use App\Services\Accounting\Journal;
use App\Services\Accounting\PayoutPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
    DB::purge('sqlite');
    (require database_path('migrations/2026_12_06_130000_create_accounting_shadow_journal.php'))->up();
    $this->journal = new Journal;
    $this->scope = $this->journal->scope('testing', 'bookboll', 'acct_test');
    $this->capture = new CapturePosting($this->journal);
    $this->movement = ['id' => 'txn_1', 'charge_id' => 'ch_1', 'currency' => 'AUD', 'location' => 'stripe:acct_test',
        'gross_minor' => 10000, 'fee_minor' => 300, 'net_minor' => 9700, 'occurred_at' => '2026-12-01T00:00:00Z'];
    $this->receipt = ['id' => 'payment:1', 'operator' => 'provider', 'business_id' => 42, 'fee_payer' => 'provider',
        'gross_minor' => 10000, 'company_minor' => 1000, 'processing_minor' => 300, 'module' => 'booking', 'channel' => 'marketplace',
        'original_currency' => 'AUD', 'original_gross_minor' => 10000];
    $this->request = ['id' => 'payout:1', 'kind' => 'provider', 'owner' => 'provider:42', 'currency' => 'AUD', 'amount_minor' => 100000,
        'fee_minor' => 1000, 'recipient_snapshot' => ['id' => 'bank:1', 'last4' => '1234'], 'quote_id' => 'quote:1', 'cycle' => '2026-11', 'initiation' => 'month_end'];
    $this->now = CarbonImmutable::parse('2026-12-01T00:00:00Z');
    $this->facts = ['suspended' => false, 'approved' => true, 'approved_fingerprint' => PayoutPolicy::fingerprint($this->request),
        'unknown_external_outcome' => false, 'verified_at' => '2026-11-30T23:50:00Z', 'reconciled_at' => '2026-11-30T01:00:00Z',
        'unexplained_difference_minor' => 0, 'owner_capacity_minor' => 100000, 'cash_capacity_minor' => 100000,
        'provider_cycle_debit_minor' => 0, 'pool_rolling_day_debit_minor' => 0];
});
afterEach(function () {
    DB::disconnect('sqlite');
});

it('rejects duplicate charges receipts and cross-account evidence even with a new movement identity', function () {
    $this->capture->post($this->scope, $this->movement, [$this->receipt]);
    expect(fn () => $this->capture->post($this->scope, array_merge($this->movement, ['id' => 'txn_second']), [$this->receipt]))->toThrow(DomainException::class, 'Charge already');
    expect(fn () => $this->capture->post($this->scope, array_merge($this->movement, ['id' => 'txn_second', 'charge_id' => 'ch_second']), [$this->receipt]))->toThrow(DomainException::class, 'Receipt already');
    expect(fn () => $this->capture->post($this->scope, array_merge($this->movement, ['location' => 'stripe:acct_other']), [$this->receipt]))->toThrow(DomainException::class, 'processor account');
    expect(acctBalance($this, 'A_STRIPE_PENDING', 'treasury'))->toBe(9700);
});

it('applies the provider minimum to beneficiary principal after the Wise fee', function () {
    $r = array_merge($this->request, ['amount_minor' => 5000, 'fee_minor' => 100]);
    $facts = array_merge($this->facts, ['approved_fingerprint' => PayoutPolicy::fingerprint($r)]);
    expect((new PayoutPolicy)->reasons($r, $facts, $this->now))->toContain('below_rollover_minimum');
    $r['amount_minor'] = 5100;
    $facts['approved_fingerprint'] = PayoutPolicy::fingerprint($r);
    expect((new PayoutPolicy)->reasons($r, $facts, $this->now))->toBe([]);
});

function acctBalance($t, string $account, string $owner): int
{
    return array_sum(array_column(array_filter($t->journal->balances($t->scope), fn ($b) => $b['account'] === $account && $b['owner'] === $owner), 'balance_minor'));
}

it('preserves saved allocation across module and checkout surface', function (string $module, string $channel) {
    $r = array_merge($this->receipt, ['module' => $module, 'channel' => $channel]);
    $this->capture->post($this->scope, $this->movement, [$r]);
    expect(acctBalance($this, 'A_STRIPE_PENDING', 'treasury'))->toBe(9700)
        ->and(acctBalance($this, 'L_PROVIDER_PENDING', 'provider:42'))->toBe(-8700)
        ->and(acctBalance($this, 'L_COMPANY_DEFERRED', 'company'))->toBe(-1000);
})->with([
    ['booking', 'marketplace'], ['booking', 'provider_site'], ['membership', 'marketplace'], ['membership', 'provider_site'],
    ['membership_renewal', 'stripe_invoice'], ['class_subscription', 'payment_link'], ['hosted_event', 'marketplace'], ['booking_remaining', 'provider_site'],
]);

it('assigns deposit processing to company and owned-venue money wholly to company', function () {
    $this->capture->post($this->scope, $this->movement, [array_merge($this->receipt, ['fee_payer' => 'bookboll'])]);
    expect(acctBalance($this, 'L_PROVIDER_PENDING', 'provider:42'))->toBe(-9000)->and(acctBalance($this, 'E_PROCESSING', 'company'))->toBe(300);
    $other = $this->journal->scope('testing', 'bookboll', 'acct_test', 'shadow-owned');
    $this->capture->post($other, $this->movement, [array_merge($this->receipt, ['operator' => 'bookboll', 'fee_payer' => 'bookboll'])]);
    $balance = $this->journal->balances($other);
    expect(array_filter($balance, fn ($b) => str_starts_with($b['owner'], 'provider:')))->toBe([])
        ->and(array_values(array_filter($balance, fn ($b) => $b['account'] === 'L_COMPANY_DEFERRED'))[0]['balance_minor'])->toBe(-10000);
});

it('posts shared-charge cash only once while keeping separate owners', function () {
    $a = array_merge($this->receipt, ['gross_minor' => 4000, 'company_minor' => 400, 'processing_minor' => 120]);
    $b = array_merge($this->receipt, ['id' => 'payment:2', 'business_id' => 43, 'gross_minor' => 6000, 'company_minor' => 600, 'processing_minor' => 180]);
    $this->capture->post($this->scope, $this->movement, [$a, $b]);
    $this->capture->post($this->scope, $this->movement, [$b, $a]);
    expect(acctBalance($this, 'A_STRIPE_PENDING', 'treasury'))->toBe(9700)
        ->and(acctBalance($this, 'L_PROVIDER_PENDING', 'provider:42'))->toBe(-3480)
        ->and(acctBalance($this, 'L_PROVIDER_PENDING', 'provider:43'))->toBe(-5220);
    expect(fn () => $this->capture->post($this->scope, $this->movement, [$a]))->toThrow(DomainException::class, 'complete charge');
});

it('retains a real provider fee shortfall as debt instead of clamping away the loss', function () {
    $m = array_merge($this->movement, ['gross_minor' => 100, 'fee_minor' => 150, 'net_minor' => -50]);
    $r = array_merge($this->receipt, ['gross_minor' => 100, 'company_minor' => 10, 'processing_minor' => 150]);
    $this->capture->post($this->scope, $m, [$r]);
    expect(acctBalance($this, 'A_STRIPE_PENDING', 'treasury'))->toBe(-50)
        ->and(acctBalance($this, 'L_PROVIDER_PENDING', 'provider:42'))->toBe(0)
        ->and(acctBalance($this, 'D_PROVIDER', 'provider:42'))->toBe(60);
});

it('converts debt portions at the actual gross settlement ratio with cumulative rounding', function () {
    expect(ExactAmount::portion(0, 1000, 4000, 10000))->toBe(400);
    // Three one-unit collections must equal one three-unit collection.
    expect(ExactAmount::portion(0, 1, 100, 3) + ExactAmount::portion(1, 1, 100, 3) + ExactAmount::portion(2, 1, 100, 3))->toBe(100);
    // Zero/three-decimal currency exponents are already represented by the actual minor-unit amounts.
    expect(ExactAmount::portion(0, 1000, 4125, 10000))->toBe(413)
        ->and(ExactAmount::ratio(9000000000, 9000000000, 9000000000))->toBe(9000000000);
    expect(fn () => ExactAmount::portion(2, 2, 100, 3))->toThrow(DomainException::class);
});

it('approves only fresh reconciled approved requests within owner cash and shared limits', function () {
    $policy = new PayoutPolicy;
    expect($policy->reasons($this->request, $this->facts, $this->now))->toBe([]);
    $blocked = array_merge($this->facts, ['owner_capacity_minor' => 99999, 'cash_capacity_minor' => 99999,
        'provider_cycle_debit_minor' => 1, 'pool_rolling_day_debit_minor' => 400001, 'suspended' => true]);
    expect($policy->reasons($this->request, $blocked, $this->now))->toContain('owner_capacity_minor_insufficient', 'cash_capacity_minor_insufficient', 'provider_cycle_limit', 'pool_rolling_day_limit', 'payouts_suspended');
});

it('invalidates changed beneficiary quotes amounts or currency and retains unknown reservations', function () {
    $policy = new PayoutPolicy;
    foreach (['recipient_snapshot' => ['id' => 'bank:2'], 'quote_id' => 'quote:2', 'amount_minor' => 99999, 'currency' => 'QAR'] as $key => $value) {
        expect($policy->reasons(array_merge($this->request, [$key => $value]), $this->facts, $this->now))->toContain('approval_required');
    }
    expect($policy->reasons($this->request, array_merge($this->facts, ['unknown_external_outcome' => true]), $this->now))->toContain('external_outcome_unknown');
    expect($policy->reasons($this->request, array_merge($this->facts, ['verified_at' => '2026-11-30T23:44:59Z']), $this->now))->toContain('verified_at_stale');
});

it('permits exact reviewed limit exceptions but never overrides missing cash or approval', function () {
    $facts = array_merge($this->facts, ['provider_cycle_debit_minor' => 999999, 'pool_rolling_day_debit_minor' => 999999,
        'limit_exception_fingerprint' => PayoutPolicy::fingerprint($this->request), 'limit_exception_actor' => 'superadmin:1', 'limit_exception_reason' => 'Reviewed whole request']);
    expect((new PayoutPolicy)->reasons($this->request, $facts, $this->now))->toBe([]);
    expect((new PayoutPolicy)->reasons($this->request, array_merge($facts, ['cash_capacity_minor' => 0]), $this->now))->toContain('cash_capacity_minor_insufficient');
});

it('requires company manual initiation and respects saved timezone at month end', function () {
    $r = array_merge($this->request,['kind' => 'company', 'owner' => 'company', 'initiation' => 'month_end']);
    expect((new PayoutPolicy)->reasons($r,$this->facts,$this->now))->toContain('company_requires_manual_request');
    expect((new PayoutPolicy)->closedMonth(CarbonImmutable::parse('2026-11-30T21:00:00Z'),'Asia/Qatar'))
        ->toBe(['cycle' => '2026-11', 'eligible_before' => '2026-11-30T21:00:00+00:00']);
});
