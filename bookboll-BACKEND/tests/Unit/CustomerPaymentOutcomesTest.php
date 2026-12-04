<?php

use App\Support\CustomerPaymentOutcomes;

it('counts a split receipt once per outcome and excludes wallet charges and unresolved amounts', function () {
    $report = new CustomerPaymentOutcomes;
    $part = ['currency'=>'KWD','category'=>'provider_online','status'=>'refunded','amount'=>1.234,'refund_for'=>'customer'];
    $report->add([
        $part, ['category'=>'provider_booking_fee','amount'=>0.123] + $part,
        ['status'=>'paid','amount'=>8.643] + $part,
        ['wallet_charge'=>true] + $part, ['category'=>'unclassified'] + $part, ['status'=>'disputed'] + $part,
    ]);
    $report->add([['status'=>'paid','amount'=>0] + $part, $part]);
    $kwd = $report->result()['KWD'];
    expect($kwd['outcomes']['paid'])->toBe(['count'=>1,'amount'=>8.643])
        ->and($kwd['outcomes']['refunded'])->toBe(['count'=>2,'amount'=>2.591])
        ->and($kwd['refund_origins']['customer'])->toBe($kwd['outcomes']['refunded']);
});
