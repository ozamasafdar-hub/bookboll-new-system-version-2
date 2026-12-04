<?php

namespace App\Support;

/** Count a customer payment once per outcome, after the register has grouped its allocations. */
final class CustomerPaymentOutcomes
{
    private array $currencies = [];

    public function add(array $allocations): void
    {
        $portions = [];
        $refunds = [];
        foreach ($allocations as $row) {
            if (!empty($row['wallet_charge']) || !empty($row['financial_context']['wallet_charge'])
                || in_array($row['category'], ['unclassified', 'cancelled_uncollected'], true)) continue;
            $status = $row['status'];
            if (!in_array($status, ['paid', 'pending', 'refunded'], true)) continue;
            $currency = $row['currency'];
            $amount = Money::toMinor($row['amount'], $currency);
            $portions[$currency][$status] = ($portions[$currency][$status] ?? 0) + $amount;
            if ($status === 'refunded') {
                $origin = $row['refund_for'] ?? 'unrecorded';
                $refunds[$currency][$origin] = ($refunds[$currency][$origin] ?? 0) + $amount;
            }
        }
        foreach ($portions as $currency => $statuses) {
            $this->currencies[$currency] ??= ['outcomes'=>[], 'refund_origins'=>[]];
            // A fully reversed allocation may retain a zero-value paid sibling.
            $hasValue = array_sum($statuses) > 0;
            foreach ($statuses as $status => $minor) {
                if ($minor || !$hasValue) $this->record($currency, 'outcomes', $status, $minor);
            }
            foreach ($refunds[$currency] ?? [] as $origin => $minor) {
                if ($minor || !$hasValue) $this->record($currency, 'refund_origins', $origin, $minor);
            }
        }
    }

    private function record(string $currency, string $group, string $key, int $minor): void
    {
        $this->currencies[$currency][$group][$key] ??= ['count'=>0, 'minor'=>0];
        $this->currencies[$currency][$group][$key]['count']++;
        $this->currencies[$currency][$group][$key]['minor'] += $minor;
    }

    public function result(): array
    {
        $result = [];
        foreach ($this->currencies as $currency => $groups) {
            foreach ($groups as $group => $items) {
                $result[$currency][$group] = array_map(fn ($item) => [
                    'count'=>$item['count'], 'amount'=>Money::toMajor($item['minor'], $currency),
                ], $items);
            }
        }
        return $result;
    }
}
