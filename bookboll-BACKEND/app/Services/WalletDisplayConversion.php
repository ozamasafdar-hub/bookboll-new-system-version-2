<?php

namespace App\Services;

use App\Models\CustomerBookingCreditUse;
use App\Models\CustomerCreditBankRefund;
use App\Models\Payment;
use App\Support\Money;
use Illuminate\Support\Collection;

/** Read-only currency evidence for wallet displays; never changes ledger amounts. */
class WalletDisplayConversion
{
    public function forEntries(Collection $entries): array
    {
        if ($entries->isEmpty()) return [];
        $uses = CustomerBookingCreditUse::with('payment:id,currency')->whereIn('id', $entries->pluck('metadata.credit_use_id')->filter())->get()->keyBy('id');
        $refunds = CustomerCreditBankRefund::whereIn('id', $entries->pluck('metadata.credit_bank_refund_id')->filter())->get()->keyBy('id');
        $payments = Payment::whereIn('id', $entries->pluck('payment_id')->filter())->get(['id', 'currency', 'processing_cost'])->keyBy('id');
        return $entries->mapWithKeys(function ($entry) use ($uses, $refunds, $payments) {
            $meta = $entry->metadata ?? [];
            // Transfers, handovers and FX adjustments are wallet movements, not a checkout.
            if ($entry->payout_id || $entry->transfer_id || !empty($meta['handover_lot_id']) || in_array($entry->type, ['booking_credit_fx', 'booking_credit_fx_return', 'stripe_fx_adjustment'], true)) return [$entry->id => null];
            if ($id = $meta['credit_use_id'] ?? null) {
                $use = $uses->get($id);
                return [$entry->id => $this->quote($use?->payment?->currency, $use?->native_amount_minor, $use?->settlement_minor)];
            }
            if ($id = $meta['credit_bank_refund_id'] ?? null) {
                $refund = $refunds->get($id);
                return [$entry->id => $this->quote($refund?->currency, $refund?->amount_minor, $refund?->backing_minor)];
            }
            if (!empty($meta['conversion'])) {
                return [$entry->id => $this->quote($meta['original_currency'] ?? null, $meta['original_amount_minor'] ?? null, $meta['conversion']['amount_minor'] ?? null)];
            }
            $payment = $payments->get($entry->payment_id);
            $cost = $payment?->processing_cost ?? [];
            if (($cost['status'] ?? '') !== 'confirmed' || ($cost['settlement_currency'] ?? '') !== 'AUD' || empty($cost['balance_transaction_id'])) return [$entry->id => null];
            if (!empty($cost['currency']) && $cost['currency'] !== $payment->currency) return [$entry->id => null];
            $allocated = ($cost['payment_amount_minor'] ?? 0) > 0 && ($cost['settlement_payment_minor'] ?? 0) > 0;
            return [$entry->id => $this->quote($payment->currency,
                $allocated ? $cost['payment_amount_minor'] : ($cost['charge_amount_minor'] ?? null),
                $allocated ? $cost['settlement_payment_minor'] : ($cost['settlement_amount_minor'] ?? null))];
        })->all();
    }

    public function quote(?string $currency, ?int $originalMinor, ?int $audMinor): ?array
    {
        if (!preg_match('/^[A-Z]{3}$/D', $currency ?? '') || $originalMinor <= 0 || $audMinor <= 0) return null;
        return ['currency' => $currency, 'factor' => Money::factor($currency), 'originalMinor' => $originalMinor, 'audMinor' => $audMinor];
    }
}
