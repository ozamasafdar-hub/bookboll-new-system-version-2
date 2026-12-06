<?php

use App\Support\PaymentReportTotals;
use App\Support\ProcessingCostReport;
use App\Support\ProcessorReversalRows;

function overviewRow(array $changes): array
{
    return $changes + ['id'=>1, 'row_kind'=>'allocation', 'status'=>'paid', 'currency'=>'QAR', 'amount'=>90,
        'category'=>'provider_online', 'method'=>'online', 'operator'=>'provider', 'recipient_kind'=>'provider', 'channel'=>'site'];
}

it('keeps event host booking credit out of company and provider revenue', function () {
    $totals = new PaymentReportTotals;
    $totals->add(overviewRow(['amount'=>20,'category'=>'event_fee','operator'=>'event_host','recipient_kind'=>'bookboll','source'=>'event']));
    $totals->add(overviewRow(['amount'=>80,'category'=>'event_host_credit','operator'=>'event_host','recipient_kind'=>'customer','source'=>'event']));
    $row = $totals->result()[0];
    expect((float)$row['event_sales'])->toBe(100.0)->and((float)$row['bookboll_received'])->toBe(20.0)
        ->and((float)$row['provider_received'])->toBe(0.0)->and((float)$row['event_host_credits'])->toBe(80.0)
        ->and((float)$row['sales_net_revenue'])->toBe(0.0);
});

it('reconciles collected sales, all fees and net sales independently per currency and fee payer', function () {
    $totals = new PaymentReportTotals;
    $rows = [
        ['row_kind'=>'receipt', 'amount'=>100],
        ['category'=>'provider_booking_fee', 'amount'=>10, 'recipient_kind'=>'bookboll'],
        ['processing_cost'=>['payer'=>'provider','status'=>'confirmed','amount_minor'=>235]],
        ['category'=>'provider_manual', 'method'=>'cash', 'amount'=>50],
        ['wallet_charge'=>true, 'category'=>'provider_booking_fee', 'recipient_kind'=>'bookboll', 'amount'=>2, 'method'=>'cash'],
        ['category'=>'provider_membership_fee','recipient_kind'=>'bookboll','amount'=>4,'method'=>'cash'],
        ['category'=>'provider_manual','amount'=>96,'method'=>'cash'],
        ['amount'=>20, 'status'=>'pending'],
        ['amount'=>100, 'status'=>'refunded','processing_cost'=>['payer'=>'bookboll','status'=>'confirmed','amount_minor'=>105]],
        ['amount'=>200,'category'=>'unclassified'],
        ['currency'=>'AUD','amount'=>0,'status'=>'refunded','processing_cost'=>['payer'=>'provider','status'=>'confirmed','amount_minor'=>99]],
    ];
    foreach ($rows as $row) $totals->add(overviewRow($row));
    $values = array_column($totals->result(), null, 'currency');
    $qar = $values['QAR'];
    expect((float)$qar['collected_sales'])->toBe(250.0)
        ->and((float)$qar['platform_fees'])->toBe(16.0)
        ->and((float)$qar['bank_charges'])->toBe(3.40)
        ->and((float)$qar['sales_net_revenue'])->toBe(230.60)
        ->and((float)$qar['provider_sales_net_revenue'])->toBe(231.65)
        ->and((float)$values['AUD']['provider_sales_net_revenue'])->toBe(-0.99)
        ->and($totals->reviewCount)->toBe(1);
});

it('distinguishes missing, partial and zero Stripe fee evidence without duplicating a sibling fee', function () {
    $rows = [
        overviewRow(['id'=>'2:fee','source_payment_id'=>2,'recipient_kind'=>'bookboll','amount'=>10]),
        overviewRow(['id'=>'2:share','source_payment_id'=>2]),
        overviewRow(['id'=>3]),
    ];
    $zero = ['id'=>2, 'processing_cost'=>['status'=>'confirmed','payer'=>'provider','amount_minor'=>0,'currency'=>'QAR']];
    $collect = function (array $rows, array $receipts) {
        $totals = new PaymentReportTotals;
        foreach (ProcessingCostReport::apply($rows, $receipts) as $row) $totals->add($row);
        return $totals->result()[0];
    };
    $none = $collect($rows, []);
    $partial = $collect($rows, [$zero]);
    $known = $collect(array_slice($rows,0,2), [$zero]);
    $settlementOnly = $zero;
    $settlementOnly['processing_cost']['currency'] = 'AUD';
    $settlementOnly['processing_cost']['amount_minor'] = 110;
    $foreignCost = $collect(array_slice($rows,0,2), [$settlementOnly]);
    expect($foreignCost['bank_charges'])->toBeNull()->and($foreignCost['bank_charges_incomplete'])->toBeTrue();
    expect($none['bank_charges'])->toBeNull()->and($none['bank_charges_incomplete'])->toBeTrue()
        ->and((float)$partial['bank_charges'])->toBe(0.0)->and($partial['provider_bank_charges_incomplete'])->toBeTrue()
        ->and((float)$known['bank_charges'])->toBe(0.0)->and($known['bank_charges_incomplete'])->toBeFalse();
});

it('keeps a partially reversed membership with missing split evidence out of earnings', function () {
    $totals = new PaymentReportTotals;
    foreach (ProcessorReversalRows::expand(overviewRow(['processor_adjustment'=>['loss_minor'=>1000]])) as $row) $totals->add($row);
    expect($totals->reviewCount)->toBe(1)->and($totals->result())->toBe([]);
});

it('reconciles sales, platform and system fees, and cancellation costs without counting wallet charges as sales', function () {
    $totals = new PaymentReportTotals;
    foreach ([
        ['source'=>'venue','amount'=>90],
        ['source'=>'venue','amount'=>10,'category'=>'provider_booking_fee','recipient_kind'=>'bookboll'],
        ['source'=>'subscription','amount'=>96,'category'=>'provider_manual','method'=>'cash'],
        ['source'=>'subscription','amount'=>4,'category'=>'provider_membership_fee','recipient_kind'=>'bookboll','allocation_type'=>'offline_membership_fee'],
        ['source'=>'event','amount'=>20,'category'=>'event_fee','recipient_kind'=>'bookboll'],
        ['source'=>'unknown','amount'=>5],
        ['source'=>'venue','amount'=>2,'category'=>'provider_booking_fee','recipient_kind'=>'bookboll','wallet_charge'=>true,'type'=>'offline_fee'],
        ['source'=>'venue','amount'=>3,'category'=>'provider_booking_fee','recipient_kind'=>'bookboll','wallet_charge'=>true,'type'=>'retained_refund_fee'],
        ['source'=>'venue','amount'=>0,'processing_cost'=>['payer'=>'provider','status'=>'confirmed','amount_minor'=>150]],
        ['source'=>'venue','amount'=>100,'status'=>'refunded','processing_cost'=>['payer'=>'provider','status'=>'confirmed','amount_minor'=>250]],
        ['source'=>'subscription','amount'=>100,'status'=>'refunded','processing_cost'=>['payer'=>'bookboll','status'=>'confirmed','amount_minor'=>75]],
        ['source'=>'venue','amount'=>50,'status'=>'pending'],
        ['source'=>'venue','amount'=>200,'status'=>'cancelled'],
    ] as $row) $totals->add(overviewRow($row));
    $r = $totals->result()[0];
    expect((float)$r['booking_sales'])->toBe(100.0)
        ->and((float)$r['membership_sales'])->toBe(100.0)
        ->and((float)$r['event_sales'])->toBe(20.0)
        ->and((float)$r['other_sales'])->toBe(5.0)
        ->and((float)$r['collected_sales'])->toBe(225.0)
        ->and((float)$r['commission_fees'])->toBe(33.0)
        ->and((float)$r['system_fees'])->toBe(6.0)
        ->and((float)$r['platform_fees'])->toBe(39.0)
        ->and((float)$r['gateway_fees'])->toBe(1.50)
        ->and((float)$r['cancellation_charges'])->toBe(3.25)
        ->and((float)$r['bank_charges'])->toBe(4.75)
        ->and((float)$r['provider_gateway_fees'])->toBe(1.50)
        ->and((float)$r['provider_cancellation_charges'])->toBe(2.50)
        ->and((float)$r['provider_sales_net_revenue'])->toBe(182.0);
});

it('classifies the processor fee by the whole receipt when reversals leave a zero paid allocation', function () {
    $collect = function ($remaining) {
        $rows = [
            overviewRow(['id'=>'4:remaining','source_payment_id'=>4,'amount'=>$remaining]),
            overviewRow(['id'=>'4:refund','source_payment_id'=>4,'amount'=>100-$remaining,'status'=>'refunded']),
        ];
        $totals = new PaymentReportTotals;
        foreach (ProcessingCostReport::apply($rows, [['id'=>4,'processing_cost'=>[
            'status'=>'confirmed','payer'=>'provider','amount_minor'=>235,'currency'=>'QAR',
        ]]]) as $row) $totals->add($row);
        return $totals->result()[0];
    };
    $full = $collect(0);
    $partial = $collect(40);
    expect((float)$full['cancellation_charges'])->toBe(2.35)->and((float)$full['gateway_fees'])->toBe(0.0)
        ->and((float)$partial['gateway_fees'])->toBe(2.35)->and((float)$partial['cancellation_charges'])->toBe(0.0);
});
