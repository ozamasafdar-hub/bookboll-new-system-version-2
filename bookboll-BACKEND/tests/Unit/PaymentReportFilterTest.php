<?php

use App\Support\PaymentReportFilter;

it('keeps filtered and unfiltered report matching identical, including zero limits', function () {
    $rows = [
        ['amount' => 0, 'payment_date' => '2026-12-01', 'category' => 'unclassified', 'recipient_kind' => 'provider', 'status' => 'paid', 'method' => 'paid_cash', 'business_id' => 25, 'listing_id' => 7, 'customer_name' => 'Alice'],
        ['amount' => 100, 'payment_date' => '2026-12-05', 'category' => 'owned_unallocated', 'recipient_kind' => 'bookboll', 'status' => 'paid', 'method' => 'online', 'business_id' => 25, 'operator' => 'bookboll', 'program_id' => 8, 'customer_name' => 'Bob'],
        ['amount' => -20, 'payment_date' => '2026-11-30', 'category' => 'fee', 'recipient_kind' => 'provider', 'status' => 'refunded', 'method' => 'online', 'business_id' => 30, 'listing_id' => 9, 'customer_name' => 'Alice'],
    ];
    $cases = [
        [], ['scope' => 'all', 'search' => '  ', 'status' => [], 'method' => '', 'business_id' => null],
        ['amount_min' => 0], ['amount_max' => 0], ['amount_min' => '0', 'amount_max' => '0'],
        ['scope' => 'review'], ['scope' => 'fee_split'], ['scope' => 'bookboll'], ['scope' => 'provider'],
        ['status' => 'paid,refunded'], ['status' => ['refunded']], ['method' => 'cash'],
        ['business_id' => 'bookboll'], ['business_id' => 25], ['listing_id' => 7, 'program_id' => 8],
        ['from_date' => '2026-12-01'], ['to_date' => '2026-12-01'], ['search' => 'alice'],
    ];
    foreach ($cases as $filters) {
        $match = PaymentReportFilter::matcher($filters);
        foreach ($rows as $row) expect($match($row))->toBe(PaymentReportFilter::matches($row, $filters));
    }
    expect(array_values(array_filter($rows, PaymentReportFilter::matcher(['amount_max' => 0]))))->toHaveCount(2)
        ->and(array_values(array_filter($rows, PaymentReportFilter::matcher(['listing_id' => 7, 'program_id' => 8]))))->toHaveCount(2);
});
