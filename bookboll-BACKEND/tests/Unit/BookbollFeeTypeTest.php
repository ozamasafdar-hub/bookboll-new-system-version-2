<?php

use App\Support\{BookbollFeeType, PaymentReportAnalytics, PaymentReportFilter};

function feeTypeRow(array $changes = []): array {
    return $changes + ['row_kind'=>'allocation','category'=>'provider_booking_fee','allocation_type'=>'online_booking_fee',
        'recipient_kind'=>'bookboll','status'=>'paid','amount'=>10,'currency'=>'CAD','source'=>'venue',
        'payment_date'=>'2026-12-10','channel'=>'marketplace','method'=>'online','operator'=>'provider'];
}

it('unifies deposits and owned venues without counting provider shares or unverified receipts as fees', function () {
    foreach (['deposit_fee','online_booking_fee','owned_platform_fee'] as $allocation) {
        $row=feeTypeRow(['allocation_type'=>$allocation,'category'=>$allocation==='owned_platform_fee'?'owned_platform_fee':'provider_booking_fee']);
        expect(BookbollFeeType::kind($row))->toBe('booking_platform_fee')
            ->and(PaymentReportFilter::matches($row,['fee_kind'=>'booking_platform_fee']))->toBeTrue();
    }
    expect(BookbollFeeType::kind(feeTypeRow(['category'=>'provider_online'])))->toBeNull()
        ->and(BookbollFeeType::kind(feeTypeRow(['row_kind'=>'receipt'])))->toBeNull()
        ->and(BookbollFeeType::kind(feeTypeRow(['category'=>'unclassified'])))->toBeNull();
});

it('uses the same five categories for memberships events offline collections and retained fees', function () {
    expect(BookbollFeeType::kind(feeTypeRow(['category'=>'provider_membership_fee'])))->toBe('membership_platform_fee')
        ->and(BookbollFeeType::kind(feeTypeRow(['category'=>'owned_platform_fee','source'=>'subscription'])))->toBe('membership_platform_fee')
        ->and(BookbollFeeType::kind(feeTypeRow(['category'=>'event_fee'])))->toBe('event_fee');
    foreach (['offline_fee','offline_membership_fee'] as $type) {
        expect(BookbollFeeType::kind(feeTypeRow(['allocation_type'=>$type])))->toBe('offline_system_fee');
    }
    expect(BookbollFeeType::kind(feeTypeRow(['allocation_type'=>'retained_refund_fee'])))->toBe('retained_refund_fee');
});

it('reports retained commissions once as earned while preserving the refunded payment and original amounts', function () {
    $rows=[feeTypeRow(['amount'=>10,'allocation_type'=>'deposit_fee']),
        feeTypeRow(['amount'=>5,'status'=>'refunded','retained_platform_fee'=>true,'refund_status'=>'succeeded']),
        feeTypeRow(['amount'=>8,'status'=>'refunded','refund_status'=>'succeeded','refund_for'=>'customer']),
        feeTypeRow(['amount'=>2,'allocation_type'=>'offline_membership_fee','fee_posting'=>'assessed'])];
    $analytics=new PaymentReportAnalytics($rows,[]);
    foreach($rows as $row) $analytics->add($row);
    $groups=array_column($analytics->result()['fee_types'],null,'key');
    expect($groups['booking_platform_fee']['summary'][0]['earned_fees'])->toEqual(10)
        ->and($groups['booking_platform_fee']['summary'][0]['refunded'])->toEqual(8)
        ->and($groups['retained_refund_fee']['summary'][0]['earned_fees'])->toEqual(5)
        ->and($groups['retained_refund_fee']['summary'][0]['refunded'])->toEqual(0)
        ->and($groups['offline_system_fee']['summary'][0]['earned_fees'])->toEqual(2)
        ->and($rows[1]['status'])->toBe('refunded');
});


it('keeps retained fees in net earnings without inflating customer sales or refunds', function () {
    $totals=new \App\Support\PaymentReportTotals;
    $totals->add(feeTypeRow(['amount'=>10,'status'=>'refunded','retained_platform_fee'=>true,'refund_status'=>'succeeded']));
    $totals->add(feeTypeRow(['amount'=>90,'status'=>'refunded','category'=>'provider_online','recipient_kind'=>'provider']));
    $summary=$totals->result()[0];
    expect($summary['collected_sales'])->toEqual(0)->and($summary['customer_refunded'])->toEqual(100)
        ->and($summary['bookboll_received'])->toEqual(10)->and($summary['provider_received'])->toEqual(-10)
        ->and($summary['retained_refund_fees'])->toEqual(10);
});
