<?php

use App\Support\PaymentReportTotals;
use App\Support\ProcessingCostReport;
use App\Support\ProcessorReversalRows;

function overviewRow(array $changes): array
{
    return $changes + ['id'=>1, 'row_kind'=>'allocation', 'status'=>'paid', 'currency'=>'QAR', 'amount'=>90,
        'category'=>'provider_online', 'method'=>'online', 'operator'=>'provider', 'recipient_kind'=>'provider', 'channel'=>'site'];
}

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
