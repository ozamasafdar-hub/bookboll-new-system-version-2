<?php

namespace App\Services\Accounting;

use App\Models\Payment;
use App\Support\Money;
use DomainException;
use Illuminate\Support\Collection;

/** Read-only legacy source adapter. It writes only to the separate shadow journal. */
final class SavedReceiptImport
{
    public function __construct(private CapturePosting $capture) {}

    public function charge(int $scope, string $charge, string $processorAccount): int
    {
        $payments = Payment::where('charge_id', $charge)->where('method', 'online')
            ->whereIn('type', ['full', 'remaining', 'deposit', 'commission'])->orderBy('id')->get();

        return $this->receipts($scope, $charge, $processorAccount, $payments);
    }

    public function receipts(int $scope, string $charge, string $processorAccount, Collection $payments): int
    {
        if ($payments->isEmpty()) {
            throw new DomainException('Charge has no saved receipt allocations.');
        }
        $cost = $payments->first()->processing_cost ?? [];
        foreach (['balance_transaction_id', 'settlement_currency', 'settlement_amount_minor', 'charge_amount_minor', 'stripe_fee_minor', 'stripe_net_minor'] as $key) {
            if (! isset($cost[$key])) {
                throw new DomainException('Awaiting complete original Stripe settlement evidence.');
            }
        }
        $receipts = [];
        $original = 0;
        $originalCurrency = $payments->first()->currency;
        foreach ($payments as $p) {
            $c = $p->processing_cost ?? [];
            $context = $p->financial_context ?? [];
            if (($c['status'] ?? '') !== 'confirmed' || $p->charge_id !== $charge || $p->currency !== $originalCurrency) {
                throw new DomainException('Charge receipt set is incomplete or uses mixed original currencies.');
            }
            foreach (['balance_transaction_id', 'settlement_currency', 'settlement_amount_minor', 'charge_amount_minor', 'stripe_fee_minor', 'stripe_net_minor'] as $key) {
                if (($c[$key] ?? null) !== $cost[$key]) {
                    throw new DomainException('Charge receipts contain inconsistent Stripe evidence.');
                }
            }
            foreach (['settlement_payment_minor', 'settlement_bookboll_fee_minor', 'settlement_fee_minor'] as $key) {
                if (! is_int($c[$key] ?? null)) {
                    throw new DomainException('Saved receipt lacks an exact settlement allocation.');
                }
            }
            $amount = ExactAmount::decimal((string) $p->amount, Money::exponent($p->currency));
            $original += $amount;
            $receipts[] = [
                'id' => 'payment:'.$p->id, 'operator' => $context['operator'] ?? null, 'business_id' => $context['business_id'] ?? null,
                ...(($context['operator'] ?? '') === 'event_host' ? ['host_customer_id'=>$context['host_customer_id'] ?? null] : []),
                'fee_payer' => $c['payer'] ?? null, 'gross_minor' => $c['settlement_payment_minor'],
                'company_minor' => $c['settlement_bookboll_fee_minor'], 'processing_minor' => $c['settlement_fee_minor'],
                'original_currency' => $p->currency, 'original_gross_minor' => $amount,
                'module' => $p->source_type ?: ($p->subscription_id ? 'class_subscription' : 'booking'),
                'channel' => $context['channel'] ?? null, 'receipt_type' => $p->type,
                'saved_policy' => $context['processing_fee_policy'] ?? null,
            ];
        }
        if ($original !== $cost['charge_amount_minor']) {
            throw new DomainException('Original receipts do not reconcile to the Stripe charge.');
        }
        $at = $payments->map(fn ($p) => $p->paid_at ?? $p->created_at)->filter()->sort()->first();
        if (! $at) {
            throw new DomainException('Original captured payment date is missing.');
        }

        return $this->capture->post($scope, [
            'id' => $cost['balance_transaction_id'], 'charge_id' => $charge, 'currency' => $cost['settlement_currency'],
            'location' => 'stripe:'.$processorAccount, 'gross_minor' => $cost['settlement_amount_minor'],
            'fee_minor' => $cost['stripe_fee_minor'], 'net_minor' => $cost['stripe_net_minor'],
            'occurred_at' => $at->toIso8601String(),
        ], $receipts);
    }
}
