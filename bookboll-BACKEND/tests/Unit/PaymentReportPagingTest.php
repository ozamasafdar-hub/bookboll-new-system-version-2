<?php

use App\Support\PaymentReportGroups;
use App\Support\PaymentReportPage;

it('pages a full receipt history without retaining a second set of allocations and receipt details', function () {
    $rows = [];
    for ($receipt = 1; $receipt <= 6000; $receipt++) {
        foreach (['fee' => 4, 'share' => 96] as $part => $amount) {
            $rows[] = [
                'id' => "$receipt-$part", 'source_payment_id' => $receipt, 'payment_id' => "test-$receipt",
                'currency' => 'QAR', 'method' => 'cash', 'category' => $part, 'status' => 'paid',
                'payment_date' => '2026-12-01', 'amount' => $amount,
            ];
        }
    }

    $groups = new PaymentReportGroups($rows, true);
    foreach ($rows as &$row) $row = $groups->decorate($row);
    unset($row);
    $page = new PaymentReportPage(25, 25, 'date', 'desc');
    memory_reset_peak_usage();
    $base = memory_get_usage();
    $count = 0;
    foreach ($groups->statementEntries($rows, true) as $entry) {
        $page->add($entry);
        $count++;
    }

    $extraMemory = memory_get_peak_usage() - $base;
    expect($count)->toBe(6000)
        ->and($page->rows())->toHaveCount(25)
        ->and($page->rows()[0]['source_payment_id'])->toBe(5975)
        ->and($page->rows()[0]['amount'])->toBe(100.0)
        ->and($page->rows()[0]['allocations'])->toHaveCount(2)
        ->and($extraMemory)->toBeLessThan(16 * 1024 * 1024);
});
