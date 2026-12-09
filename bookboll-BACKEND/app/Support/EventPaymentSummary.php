<?php

namespace App\Support;

/** Read-only receipt totals. Never derive collected cash from seats or prices. */
final class EventPaymentSummary
{
    public static function fromPayments(iterable $payments): array
    {
        $groups = [];
        $seen = [];
        foreach ($payments as $payment) {
            $p = is_array($payment) ? $payment : $payment->toArray();
            if (($p['source_type'] ?? '') !== 'event_join') continue;
            if (isset($p['id']) && isset($seen[$p['id']])) continue;
            if (isset($p['id'])) $seen[$p['id']] = true;
            $context = $p['financial_context'] ?? [];
            if (! is_array($context)) continue;
            $gameId = (string) ($context['hosted_game_id'] ?? '');
            $currency = strtoupper((string) ($p['currency'] ?? ''));
            if ($gameId === '' || $currency === '') continue;
            $key = $gameId.'|'.$currency;
            $groups[$key] ??= ['game_id' => $gameId, 'currency' => $currency,
                'paid_spots' => 0, 'pending_payments' => 0, 'refunded_spots' => 0,
                'online_collected_minor' => 0, 'online_refunded_minor' => 0, 'online_disputed_minor'=>0,
                'refund_pending_minor' => 0, 'refund_pending_spots' => 0,
                'platform_fee_minor' => 0, 'host_credit_minor' => 0, 'arrival_due_minor' => 0];
            $status = (string) ($p['status'] ?? '');
            if (in_array($status, ['pending', 'unpaid'], true)) {
                $groups[$key]['pending_payments']++;
                continue;
            }
            if (! in_array($status, ['paid', 'refunded'], true)) continue;
            $amount = max(0, Money::toMinor($p['amount'] ?? 0, $currency));
            $groups[$key]['online_collected_minor'] += $amount;
            if ($status === 'refunded' || ($p['payment_refund']['status'] ?? '') === 'succeeded') {
                $groups[$key]['online_refunded_minor'] += $amount;
                $groups[$key]['refunded_spots']++;
                continue;
            }
            if ((! empty($p['event_cancelled']) && empty($context['event_join_forfeited_at'])) || in_array($p['payment_refund']['status'] ?? '', ['submitting','unknown','pending','requires_action'], true)) {
                $groups[$key]['refund_pending_minor'] += $amount;
                $groups[$key]['refund_pending_spots']++;
                continue;
            }
            $groups[$key]['paid_spots']++;
            if (!empty($context['event_join_forfeited_at'])) {
                $groups[$key]['platform_fee_minor']+=max(0,$amount-(int)($p['processor_adjustment']['loss_minor']??0));
                continue;
            }
            $adjustment = $p['processor_adjustment'] ?? [];
            $loss = min($amount, max(0, (int)($adjustment['loss_minor'] ?? 0)));
            if ($loss) {
                $groups[$key][($adjustment['state'] ?? '') === 'refunded' ? 'online_refunded_minor' : 'online_disputed_minor'] += $loss;
                // A missing split cannot be treated as spendable host credit or retained fees.
                if (!isset($adjustment['fee_loss_minor'], $adjustment['provider_loss_minor'])) continue;
            }
            // These are the immutable allocation at checkout, not today's rate.
            foreach (['platform_fee_minor', 'host_credit_minor', 'arrival_due_minor'] as $field) {
                $reversal = $loss ? (int)($adjustment[$field === 'platform_fee_minor' ? 'fee_loss_minor' : ($field === 'host_credit_minor' ? 'provider_loss_minor' : 'arrival_loss_minor')] ?? 0) : 0;
                $groups[$key][$field] += max(0, (int) ($context[$field] ?? 0) - $reversal);
            }
        }
        foreach ($groups as &$group) {
            $group['online_net_minor'] = $group['online_collected_minor'] - $group['online_refunded_minor'] - $group['online_disputed_minor'];
            foreach (['online_collected', 'online_refunded', 'online_disputed', 'online_net', 'refund_pending', 'platform_fee', 'host_credit', 'arrival_due'] as $field) {
                $group[$field] = Money::toMajor($group[$field.'_minor'], $group['currency']);
            }
        }

        return array_values($groups);
    }
}
