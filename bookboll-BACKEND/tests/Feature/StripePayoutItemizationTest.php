<?php

use App\Services\StripePayoutItemization;

function payoutItemizationFixture(): array
{
    return [
        ['id' => 'po_test', 'amount' => 8500, 'currency' => 'aud', 'balance_transaction' => 'txn_payout'],
        [
            ['id' => 'txn_payout', 'type' => 'payout', 'source' => 'po_test', 'currency' => 'aud', 'amount' => -8500, 'fee' => 0, 'net' => -8500],
            ['id' => 'txn_charge', 'type' => 'charge', 'source' => 'ch_test', 'currency' => 'aud', 'amount' => 10000, 'fee' => 500, 'net' => 9500],
            ['id' => 'txn_refund', 'type' => 'refund', 'source' => 're_test', 'currency' => 'aud', 'amount' => -1000, 'fee' => 0, 'net' => -1000],
        ],
    ];
}

it('separates the actual payout withdrawal from its charge and refund funding items', function () {
    [$payout, $items] = payoutItemizationFixture();
    expect(array_sum(array_column($items, 'net')))->toBe(0);
    $funding = StripePayoutItemization::fundingItems($payout, $items);
    expect(array_column($funding, 'id'))->toBe(['txn_charge', 'txn_refund'])
        ->and(array_sum(array_column($funding, 'net')))->toBe($payout['amount'])
        ->and(StripePayoutItemization::fundingItems($payout, array_slice($items, 1)))->toBe($funding);
});

it('rejects a wrong or duplicated payout withdrawal instead of hiding it', function () {
    [$payout, $items] = payoutItemizationFixture();
    expect(fn () => StripePayoutItemization::fundingItems(array_replace($payout, ['balance_transaction' => 'txn_other']), $items))->toThrow(DomainException::class);
    expect(fn () => StripePayoutItemization::fundingItems($payout, [...$items, $items[0]]))->toThrow(DomainException::class);
    $items[0]['source'] = 'po_other';
    expect(fn () => StripePayoutItemization::fundingItems($payout, $items))->toThrow(DomainException::class);
});

it('keeps payout-specific costs, other currencies and missing pages under review', function () {
    [$payout, $items] = payoutItemizationFixture();
    expect(fn () => StripePayoutItemization::fundingItems($payout, array_slice($items, 0, 2)))->toThrow(DomainException::class);
    $items[0]['fee'] = 50;
    $items[0]['net'] = -8550;
    expect(fn () => StripePayoutItemization::fundingItems($payout, $items))->toThrow(DomainException::class, 'costs');
    [$payout, $items] = payoutItemizationFixture();
    $items[1]['currency'] = 'qar';
    expect(fn () => StripePayoutItemization::fundingItems($payout, $items))->toThrow(DomainException::class);
});

it('does not silently discard a historical manual payout included in a later automatic batch', function () {
    [$payout, $items] = payoutItemizationFixture();
    $items[] = ['id' => 'txn_prior_manual', 'type' => 'payout', 'source' => 'po_prior_manual', 'currency' => 'aud',
        'amount' => -1000, 'fee' => 0, 'net' => -1000];
    expect(fn () => StripePayoutItemization::fundingItems($payout, $items))->toThrow(DomainException::class, 'own bank reconciliation');
});
