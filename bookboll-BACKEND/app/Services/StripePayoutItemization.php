<?php

namespace App\Services;

use DomainException;

/** Stripe may include the payout's own negative BT in its automatic-payout itemization. */
final class StripePayoutItemization
{
    public static function fundingItems(array $payout, iterable $transactions): array
    {
        if (! is_int($payout['amount'] ?? null) || $payout['amount'] <= 0 || empty($payout['id']) || empty($payout['currency'])) {
            throw new DomainException('Exact payout identity, currency and amount required.');
        }
        $items = [];
        $ids = [];
        $withdrawal = false;
        $net = 0;
        foreach ($transactions as $item) {
            $id = $item['id'] ?? '';
            if (! is_string($id) || $id === '' || isset($ids[$id])) {
                throw new DomainException('Duplicate or missing payout item identity.');
            }
            $ids[$id] = true;
            foreach (['amount', 'fee', 'net'] as $key) {
                if (! is_int($item[$key] ?? null)) {
                    throw new DomainException('Exact payout item minor units required.');
                }
            }
            if (($item['currency'] ?? '') !== $payout['currency'] || $item['net'] !== $item['amount'] - $item['fee']) {
                throw new DomainException('Payout item currency or gross/fee/net mismatch.');
            }
            $source = is_array($item['source'] ?? null) ? ($item['source']['id'] ?? null) : ($item['source'] ?? null);
            $item['source'] = $source;
            if (($item['type'] ?? '') === 'payout') {
                $expected = is_array($payout['balance_transaction'] ?? null) ? ($payout['balance_transaction']['id'] ?? null) : ($payout['balance_transaction'] ?? null);
                if ($source !== $payout['id']) {
                    throw new DomainException('Historical or different payout requires its own bank reconciliation.');
                }
                if ($withdrawal || $id !== $expected
                    || $item['amount'] !== -$payout['amount'] || $item['fee'] !== 0 || $item['net'] !== -$payout['amount']) {
                    throw new DomainException('Payout withdrawal does not match; separate payout costs require review.');
                }
                $withdrawal = true;

                continue; // It is the cash departure, not a receipt or an owner allocation.
            }
            if ($source === $payout['id'] || $id === ($payout['balance_transaction'] ?? null)) {
                throw new DomainException('Unexpected payout-linked adjustment requires review.');
            }
            $net += $item['net'];
            if (! is_int($net)) {
                throw new DomainException('Payout item total overflow.');
            }
            $items[] = $item;
        }
        if (! $items || $net !== $payout['amount']) {
            throw new DomainException('The complete Stripe funding itemization does not balance to the payout.');
        }

        return $items;
    }
}
