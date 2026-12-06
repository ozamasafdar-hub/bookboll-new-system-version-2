<?php

use App\Services\Accounting\Journal;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

beforeEach(function () {
    if (DB::connection()->getDriverName() !== 'mysql' || DB::connection()->getDatabaseName() !== 'bookboll_test') {
        $this->markTestSkipped('Real row-lock verification requires the disposable bookboll_test MariaDB database.');
    }
    $this->journal = new Journal;
    $this->scope = $this->journal->scope('testing', 'bookboll', 'acct_fixture', 'shadow-concurrency-'.bin2hex(random_bytes(10)));
    $base = ['currency' => 'AUD', 'location' => 'wise:fixture', 'amount_minor' => 8000];
    $this->journal->post($this->scope, ['movement_id' => 'fixture-opening', 'purpose' => 'opening', 'allocation_id' => 'pool',
        'actor' => 'fixture:concurrency', 'reason' => 'Disposable test opening only', 'occurred_at' => '2026-11-30T00:00:00Z', 'source' => []], [
            ['account' => 'A_WISE', 'owner' => 'treasury', 'side' => 'debit'] + $base,
            ['account' => 'L_PROVIDER_AVAILABLE', 'owner' => 'provider:42', 'side' => 'credit'] + $base,
        ]);
});

function concurrentAccountingReservations(int $scope, array $ids): array
{
    $processes = array_map(fn ($id) => new Process([PHP_BINARY, base_path('tests/Support/accounting-concurrency-worker.php'), (string) $scope, $id], base_path(), timeout: 15), $ids);
    foreach ($processes as $process) {
        $process->start();
    }
    $results = [];
    foreach ($processes as $process) {
        $process->wait();
        expect($process->getExitCode())->toBe(0, $process->getErrorOutput().$process->getOutput());
        $results[] = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    }

    return $results;
}

it('serializes competing payouts before either can spend the same provider funds', function () {
    $results = concurrentAccountingReservations($this->scope, ['monthly:1', 'monthly:2']);
    $statuses = array_column($results, 'result');
    sort($statuses);
    expect($statuses)->toBe(['insufficient', 'reserved'])
        ->and($this->journal->balance($this->scope, 'L_PROVIDER_AVAILABLE', 'provider:42', 'AUD'))->toBe(-2000)
        ->and($this->journal->balance($this->scope, 'L_PROVIDER_PAYOUT', 'provider:42', 'AUD'))->toBe(-6000);
});

it('collapses simultaneous delivery of one payout into one immutable reservation', function () {
    $results = concurrentAccountingReservations($this->scope, ['monthly:1', 'monthly:1']);
    expect(array_column($results, 'result'))->toBe(['reserved', 'reserved'])
        ->and($results[0]['event_id'])->toBe($results[1]['event_id'])
        ->and($this->journal->balance($this->scope, 'L_PROVIDER_PAYOUT', 'provider:42', 'AUD'))->toBe(-6000)
        ->and(DB::table('accounting_events')->where('scope_id', $this->scope)->where('purpose','payout_reserved')->count())->toBe(1);
});
