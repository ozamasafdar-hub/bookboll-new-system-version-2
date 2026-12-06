<?php

use App\Services\Accounting\Journal;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    // Only the isolated journal schema is needed. No application balances or
    // external payment accounts are touched by these persistence tests.
    config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
        'database.connections.sqlite.foreign_key_constraints' => true]);
    DB::purge('sqlite');
    (require database_path('migrations/2026_12_06_130000_create_accounting_shadow_journal.php'))->up();
    Http::preventStrayRequests();
    $this->journal = new Journal;
    $this->scope = $this->journal->scope('testing', 'bookboll', 'acct_test');
    $this->event = ['movement_id' => 'txn_test', 'purpose' => 'capture', 'allocation_id' => 'charge',
        'actor' => 'test:superadmin', 'reason' => 'Verified captured payment', 'occurred_at' => '2026-12-06T00:00:00Z', 'source' => ['charge' => 'ch_test']];
    $this->lines = [
        ['account' => 'A_STRIPE_PENDING', 'owner' => 'treasury', 'currency' => 'AUD', 'location' => 'stripe:acct_test', 'side' => 'debit', 'amount_minor' => 10000],
        ['account' => 'L_PROVIDER_PENDING', 'owner' => 'provider:42', 'currency' => 'AUD', 'location' => 'stripe:acct_test', 'side' => 'credit', 'amount_minor' => 9000],
        ['account' => 'L_COMPANY_DEFERRED', 'owner' => 'company', 'currency' => 'AUD', 'location' => 'stripe:acct_test', 'side' => 'credit', 'amount_minor' => 1000],
    ];
});

afterEach(function () {
    DB::disconnect('sqlite');
});

it('posts once across replay and different delivery actors, rejecting changed economic facts', function () {
    $id = $this->journal->post($this->scope, $this->event, $this->lines);
    $retry = array_merge($this->event, ['actor' => 'worker:retry', 'reason' => 'Different webhook for the same movement']);
    expect($this->journal->post($this->scope, $retry, array_reverse($this->lines)))->toBe($id);
    $changed = $this->lines;
    $changed[1]['amount_minor']--;
    $changed[2]['amount_minor']++;
    expect(fn () => $this->journal->post($this->scope, $retry, $changed))->toThrow(DomainException::class, 'Conflicting');
    expect(DB::table('accounting_events')->count())->toBe(1)->and(DB::table('accounting_lines')->count())->toBe(3);
});

it('requires independent currency balance and integer minor units', function () {
    $lines = $this->lines;
    $lines[0]['currency'] = 'QAR';
    expect(fn () => $this->journal->post($this->scope, $this->event, $lines))->toThrow(DomainException::class, 'every currency');
    $lines = $this->lines;
    $lines[0]['amount_minor'] = 10000.0;
    expect(fn () => $this->journal->post($this->scope, $this->event, $lines))->toThrow(DomainException::class, 'integer');
    expect(DB::table('accounting_events')->count())->toBe(0);
});

it('requires provider identity and keeps environment accounts isolated', function () {
    $bad = $this->lines;
    $bad[1]['owner'] = 'company';
    expect(fn () => $this->journal->post($this->scope, $this->event, $bad))->toThrow(DomainException::class, 'saved business');
    $other = $this->journal->scope('live-observation', 'bookboll', 'acct_other');
    $this->journal->post($this->scope, $this->event, $this->lines);
    $this->journal->post($other, $this->event, $this->lines);
    expect(DB::table('accounting_events')->count())->toBe(2);
    expect(fn () => $this->journal->scope('testing', 'bookboll', 'acct_test', 'authoritative'))->toThrow(DomainException::class);
});

it('rolls back all lines together and never leaves a half posted event', function () {
    try {
        $this->journal->locked($this->scope, function () {
            $this->journal->post($this->scope, $this->event, $this->lines);
            throw new RuntimeException('Simulated crash before commit');
        });
    } catch (RuntimeException $e) {
    }
    expect(DB::table('accounting_events')->count())->toBe(0)->and(DB::table('accounting_lines')->count())->toBe(0);
});

it('enforces append only protection at the database and permits linked exact compensation', function () {
    $id = $this->journal->post($this->scope, $this->event, $this->lines);
    $evidence = $this->journal->evidence($this->scope, 'txn_test', ['status' => 'pending']);
    expect(fn () => DB::table('accounting_events')->where('id', $id)->update(['reason' => 'overwrite']))->toThrow(QueryException::class);
    expect(fn () => DB::table('accounting_lines')->where('event_id', $id)->delete())->toThrow(QueryException::class);
    expect(fn () => DB::table('accounting_evidence')->where('id', $evidence)->update(['payload' => '{}']))->toThrow(QueryException::class);
    $reverse = array_merge($this->event, ['movement_id' => 'correction_1', 'purpose' => 'compensation', 'reversal_of' => $id, 'reason' => 'Approved correction']);
    $lines = array_map(fn ($l) => array_merge($l, ['side' => $l['side'] === 'debit' ? 'credit' : 'debit']), $this->lines);
    $this->journal->post($this->scope, $reverse, $lines);
    expect(array_unique(array_column($this->journal->balances($this->scope), 'balance_minor')))->toBe([0]);
    expect(fn () => $this->journal->post($this->scope, array_merge($reverse, ['movement_id' => 'correction_2']), $lines))->toThrow(QueryException::class);
});

it('stores successive processor versions without overwriting or duplicating evidence', function () {
    $first = $this->journal->evidence($this->scope, 'txn_test', ['status' => 'pending']);
    expect($this->journal->evidence($this->scope, 'txn_test', ['status' => 'pending']))->toBe($first);
    $this->journal->evidence($this->scope, 'txn_test', ['status' => 'available']);
    expect(DB::table('accounting_evidence')->count())->toBe(2);
});

it('persists every approved arithmetic scenario and checks independent expected endings', function () {
    $examples = json_decode(file_get_contents(base_path('../docs/payments/accounting-posting-examples.json')), true, 512, JSON_THROW_ON_ERROR);
    foreach ($examples['scenarios'] as $scenario) {
        $scope = $this->journal->scope('testing', 'bookboll', 'acct_test', 'shadow-'.$scenario['id']);
        foreach ($scenario['events'] as $event) {
            $lines = array_map(fn ($l) => $l + [
                'owner' => $l['account'] === 'D_PROVIDER' || str_starts_with($l['account'], 'L_PROVIDER_') ? 'provider:42' : 'company',
                'location' => 'example:'.$scenario['id'],
            ], $event['lines']);
            $this->journal->post($scope, array_merge($this->event, ['movement_id' => $event['key'], 'source' => ['example' => $scenario['id']]]), $lines);
        }
        $actual = [];
        foreach ($this->journal->balances($scope) as $b) {
            $actual[$b['currency']][$b['account']] = ($actual[$b['currency']][$b['account']] ?? 0) + $b['balance_minor'];
        }
        foreach ($actual as &$accounts) {
            $accounts = array_filter($accounts, fn ($n) => $n !== 0);
            ksort($accounts);
        }
        unset($accounts);
        $actual = array_filter($actual);
        ksort($actual);
        $expected = $scenario['expected_end_balances'];
        foreach ($expected as &$accounts) {
            ksort($accounts);
        }
        unset($accounts);
        ksort($expected);
        expect($actual,$scenario['id'].' '.$scenario['title'])->toBe($expected);
    }
});
