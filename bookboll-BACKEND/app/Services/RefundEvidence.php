<?php

namespace App\Services;

use DomainException;

/** Match the entire charge before allowing any individual posting. */
final class RefundEvidence
{
    public static function matchAll(array $charge, string $id, ?string $intent, string $currency, int $amount, array $requests): array
    {
        if (($charge['id'] ?? null) !== $id || !$intent || ($charge['payment_intent'] ?? null) !== $intent
            || empty($charge['paid']) || empty($charge['captured']) || !empty($charge['disputed'])
            || ($charge['amount'] ?? null) !== $amount || strtoupper($charge['currency'] ?? '') !== $currency
            || (config('preview.enabled') && ($charge['livemode'] ?? true))) {
            throw new DomainException('Check the original charge, payer and dispute status.');
        }
        $history = $charge['refunds'] ?? [];
        if (!is_array($history['data'] ?? null) || ($history['has_more'] ?? true) !== false) {
            throw new DomainException('Stripe refund history is incomplete.');
        }

        $seen = $matches = [];
        $paid = 0;
        foreach ($history['data'] as $item) {
            $ref = $item['id'] ?? '';
            $key = $item['metadata']['bookboll_refund_key'] ?? '';
            if (!$ref || isset($seen[$ref])) throw new DomainException('Missing or duplicate Stripe refund ID.');
            $seen[$ref] = true;
            $candidates = array_filter($requests, fn($r) => ($key && $r->idempotency_key === $key) || $r->stripe_refund_id === $ref);
            if (count($candidates) !== 1) throw new DomainException('A Stripe return has no unique local request.');
            $index = array_key_first($candidates);
            $request = $requests[$index];
            $status = $item['status'] ?? '';
            $bounced = $request instanceof \App\Models\CustomerCreditBankRefund && $request->status==='succeeded'
                && in_array($status,['failed','canceled'],true);
            if (isset($matches[$index]) || ($request->stripe_refund_id && $request->stripe_refund_id !== $ref)
                || ($key && $key !== $request->idempotency_key) || ($item['charge'] ?? null) !== $id
                || ($item['payment_intent'] ?? null) !== $intent || $request->charge_id !== $id
                || strtoupper($item['currency'] ?? '') !== $currency || $request->currency !== $currency
                || ($item['amount'] ?? null) !== (int)$request->amount_minor || $request->amount_minor <= 0
                || !in_array($status, ['pending','requires_action','succeeded','failed','canceled'], true)
                || (!$bounced && in_array($request->status, ['succeeded','failed','canceled'], true) && $status !== $request->status)) {
                throw new DomainException('A refund differs from its original request. Review the amount, currency and status.');
            }
            if ($status === 'succeeded') $paid += $item['amount'];
            $matches[$index] = $item;
        }
        if (count($matches) !== count($requests) || ($charge['amount_refunded'] ?? null) !== $paid || $paid > $amount) {
            throw new DomainException('Stripe totals or refund history are incomplete. Check again after settlement.');
        }
        return $matches;
    }
}
