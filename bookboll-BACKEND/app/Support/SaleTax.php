<?php

namespace App\Support;

/** Read-only tax from the original checkout. All amounts are in checkout minor units. */
final class SaleTax
{
    public static function slice(?array $snapshot, string $currency, int $amount, int $offset = 0): ?array
    {
        $gross = (int)($snapshot['total_minor'] ?? 0);
        if ($gross <= 0 || $amount < 0 || $offset < 0 || $offset + $amount > $gross) return null;
        $components = [];
        foreach ($snapshot['lines'] ?? [$snapshot] as $line) {
            foreach ($line['components'] ?? [] as $c) {
                if (($line['discount_basis'] ?? '') === 'before' && $line['basis_minor'] > $line['price_minor']) $c['before_discount'] = true;
                $c['registration_number'] = $line['registration_number'] ?? null;
                self::merge($components, $c);
            }
        }
        $tax = array_sum(array_column($components, 'amount_minor'));
        if (!$components || $tax < 0 || $tax > $gross || $tax + ($snapshot['net_minor'] ?? -1) !== $gross) return null;

        // Use consecutive boundaries so a deposit and balance (or credit and
        // card) always add back to the original, even for a single cent of tax.
        $start = self::share($offset, $tax, $gross);
        $end = self::share($offset + $amount, $tax, $gross);
        $allocated = $end - $start;
        foreach ($components as &$c) {
            $weight = $c['amount_minor'];
            $before = self::share($start, $weight, $tax);
            $after = self::share($end, $weight, $tax);
            $c['amount_minor'] = $after - $before;
            $start -= $before;
            $end -= $after;
            $tax -= $weight;
        }
        return ['currency'=>$currency, 'factor'=>Money::factor($currency), 'total_minor'=>$amount,
            'net_minor'=>$amount-$allocated, 'tax_minor'=>$allocated, 'returned_minor'=>0,
            'components'=>array_values($components)];
    }

    private static function share(int $amount, int $weight, int $total): int
    {
        return $total ? intdiv($amount * $weight + intdiv($total, 2), $total) : 0;
    }

    private static function merge(array &$components, array $part): void
    {
        $key = json_encode([$part['name'], $part['rate_bps'], $part['registration_number'], $part['before_discount'] ?? false]);
        if (!isset($components[$key])) $components[$key] = $part;
        else $components[$key]['amount_minor'] += $part['amount_minor'];
    }

    public static function payment(object $payment, ?array $context = null, ?bool $reversalRow = null): ?array
    {
        $context ??= $payment->financial_context ?? [];
        $snapshot = $context['tax'] ?? ($payment->booking_id ? ($payment->booking?->financial_context['tax'] ?? null) : null);
        if (!$snapshot || !$payment->currency || !empty($context['wallet_charge'])) return null;
        $amount = Money::toMinor($payment->amount, $payment->currency);
        $offset = $context['tax_offset_minor'] ?? (($payment->type === 'remaining' || !empty($context['booking_credit_tender_id']))
            ? $snapshot['total_minor'] - $amount : 0);
        $result = self::slice($snapshot, $payment->currency, $amount, $offset);
        if (!$result) return null;
        $adjustment = $context['partial_refund'] ?? $payment->processor_adjustment ?? [];
        // An approved in-app refund reverses the selected receipt once.
        // A later card delivery can have zero additional processor loss.
        if (($payment->paymentRefund->status ?? null) === 'succeeded') {
            $result['returned_minor'] = $result['tax_minor'];
        } elseif (($adjustment['state'] ?? '') === 'refunded' && empty($adjustment['dispute_id'])) {
            $loss = min($amount, max(0, (int)($adjustment['loss_minor'] ?? 0)));
            $returned = self::slice($snapshot, $payment->currency, $loss, $offset);
            $result['returned_minor'] = $returned['tax_minor'];
            // ProcessorReversalRows separates the returned amount from the balance.
            // Keep whole-receipt displays intact and give each allocation only its slice.
            if ($reversalRow !== null && $payment->status === 'paid' && (isset($context['partial_refund']) || ($adjustment['provider_loss_minor'] ?? 0) > 0)) {
                if (!$reversalRow) return self::slice($snapshot, $payment->currency, $amount - $loss, $offset + $loss);
                $returned['returned_minor'] = $returned['tax_minor'];
                return $returned;
            }
        } elseif ($payment->status === 'refunded' && empty($adjustment['dispute_id'])) {
            $result['returned_minor'] = $result['tax_minor'];
        }
        return $result;
    }

    public static function receipts(iterable $payments): ?array
    {
        $summary = null;
        $gross = $tax = $returned = 0;
        $components = $seen = [];
        foreach ($payments as $payment) {
            if (isset($seen[$payment->id]) || !in_array($payment->type, BookingPaymentSync::CUSTOMER_TYPES, true)) continue;
            $seen[$payment->id] = true;
            $currency ??= $payment->currency;
            if (!$currency || $currency !== $payment->currency) return null;
            $gross += Money::toMinor($payment->amount, $currency);
            if (!$part = self::payment($payment)) continue;
            $summary = $part;
            $tax += $part['tax_minor'];
            $returned += $part['returned_minor'];
            foreach ($part['components'] as $component) self::merge($components, $component);
        }
        if (!$summary) return null;
        return ['total_minor'=>$gross, 'net_minor'=>$gross-$tax, 'tax_minor'=>$tax, 'returned_minor'=>$returned,
            'components'=>array_values($components)] + $summary;
    }
}
