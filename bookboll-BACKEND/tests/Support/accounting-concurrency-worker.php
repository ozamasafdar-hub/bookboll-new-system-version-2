<?php

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

use App\Services\Accounting\Journal;
use App\Services\Accounting\PayoutPosting;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

if (! $app->environment('testing') || DB::connection()->getDriverName() !== 'mysql' || DB::connection()->getDatabaseName() !== 'bookboll_test') {
    exit(90);
}
$scope = (int) ($argv[1] ?? 0);
$id = $argv[2] ?? '';
$journal = new Journal;
try {
    $event = $journal->locked($scope, function () use ($scope, $id, $journal) {
        // Keep the first transaction open long enough for the other worker to contend.
        usleep(250000);

        return (new PayoutPosting($journal))->reserve($scope, [
            'id' => $id, 'kind' => 'provider', 'owner' => 'provider:42', 'currency' => 'AUD', 'amount_minor' => 6000, 'fee_minor' => 100,
            'recipient_snapshot' => ['id' => 'fixture-bank'], 'quote_id' => 'fixture-quote', 'cycle' => '2026-11', 'initiation' => 'month_end',
            'wise_location' => 'wise:fixture', 'actor' => 'system:month-end', 'occurred_at' => '2026-12-01T00:00:00Z',
        ]);
    });
    echo json_encode(['result' => 'reserved', 'event_id' => $event]);
} catch (DomainException $e) {
    if (! str_contains($e->getMessage(), 'Insufficient')) {
        throw $e;
    }
    echo json_encode(['result' => 'insufficient']);
}
