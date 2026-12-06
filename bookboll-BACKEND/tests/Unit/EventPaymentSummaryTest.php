<?php

use App\Support\EventPaymentSummary;

function eventReceipt(int $id, string $status, string $currency = 'QAR', string $mode = 'full_online'): array
{
    return ['id' => $id, 'source_type' => 'event_join', 'status' => $status, 'currency' => $currency,
        'amount' => $mode === 'deposit' ? '30.00' : '100.00', 'financial_context' => [
            'hosted_game_id' => 8, 'platform_fee_minor' => $mode === 'deposit' ? 3000 : 2000,
            'host_credit_minor' => $mode === 'deposit' ? 0 : 8000, 'arrival_due_minor' => $mode === 'deposit' ? 7000 : 0,
        ]];
}

it('counts confirmed receipts once and keeps arrival payments outside online cash', function () {
    $full = eventReceipt(1, 'paid');
    $deposit = eventReceipt(2, 'paid', 'QAR', 'deposit');
    $rows = EventPaymentSummary::fromPayments([$full, $deposit, $full, eventReceipt(3, 'pending'), eventReceipt(4, 'cancelled')]);
    expect($rows)->toHaveCount(1);
    expect($rows[0])->toMatchArray(['paid_spots' => 2, 'pending_payments' => 1, 'online_collected_minor' => 13000,
        'online_net_minor' => 13000, 'platform_fee_minor' => 5000, 'host_credit_minor' => 8000, 'arrival_due_minor' => 7000]);
    expect($rows[0]['platform_fee_minor'] + $rows[0]['host_credit_minor'])->toBe($rows[0]['online_net_minor']);
});

it('shows refunded cash historically without counting reversed host credit or fees', function () {
    $rows = EventPaymentSummary::fromPayments([eventReceipt(1, 'refunded'), eventReceipt(2, 'paid')]);
    expect($rows[0])->toMatchArray(['paid_spots' => 1, 'refunded_spots' => 1, 'online_collected' => 200.0,
        'online_refunded' => 100.0, 'online_net' => 100.0, 'platform_fee' => 20.0, 'host_credit' => 80.0]);
});

it('removes disputed portions from retained fees and host credit without calling them refunds', function () {
    $payment = eventReceipt(1, 'paid');
    $payment['processor_adjustment'] = ['loss_minor'=>5000,'fee_loss_minor'=>1000,'provider_loss_minor'=>4000,'state'=>'disputed'];
    $row = EventPaymentSummary::fromPayments([$payment])[0];
    expect($row)->toMatchArray(['online_collected_minor'=>10000,'online_disputed_minor'=>5000,'online_refunded_minor'=>0,
        'online_net_minor'=>5000,'platform_fee_minor'=>1000,'host_credit_minor'=>4000]);
});

it('never merges currencies, events or historical hosting fees into joiner receipts', function () {
    $qar = eventReceipt(1, 'paid');
    $aud = eventReceipt(2, 'paid', 'AUD');
    $other = eventReceipt(3, 'paid');
    $other['financial_context']['hosted_game_id'] = 9;
    $legacy = eventReceipt(4, 'paid');
    $legacy['source_type'] = 'customer_game';
    expect(EventPaymentSummary::fromPayments([$qar, $aud, $other, $legacy]))->toHaveCount(3);
});

it('uses actual currency minor units for receipt amounts', function () {
    $jpy = eventReceipt(1, 'paid', 'JPY');
    $jpy['amount'] = '1000';
    $jpy['financial_context']['platform_fee_minor'] = 200;
    $jpy['financial_context']['host_credit_minor'] = 800;
    $bhd = eventReceipt(2, 'paid', 'BHD');
    $bhd['amount'] = '1.235';
    $bhd['financial_context']['platform_fee_minor'] = 247;
    $bhd['financial_context']['host_credit_minor'] = 988;
    $rows = EventPaymentSummary::fromPayments([$jpy, $bhd]);
    expect($rows[0])->toMatchArray(['online_collected_minor' => 1000, 'host_credit' => 800.0]);
    expect($rows[1])->toMatchArray(['online_collected_minor' => 1235, 'host_credit' => 0.988]);
});
