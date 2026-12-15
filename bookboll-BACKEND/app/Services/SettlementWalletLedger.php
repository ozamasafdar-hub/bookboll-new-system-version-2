<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\BusinessWalletDebt;
use App\Models\BusinessWalletEntry;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/** Version 2 wallets contain Stripe settlement minor units, never booking-currency estimates. */
class SettlementWalletLedger
{
    public function __construct(private BusinessWalletLedger $ledger) {}

    public static function uses(Booking $b): bool
    {
        return ($b->financial_context['wallet_version'] ?? 0) === 2 && BusinessWalletLedger::uses($b);
    }

    public static function bookingFee(Payment $p): int
    {
        $amount = Money::toMinor($p->amount, $p->currency);
        if ($p->financial_context['collection_fee'] ?? false) return min($amount,max(0,(int)$p->financial_context['net_fee_minor']));
        // An event deposit can include host earnings. Only the frozen fee for
        // this tender belongs to Bookboll, even when the whole deposit was paid by card.
        if ($p->type === 'deposit' && (isset($p->financial_context['deposit_minor'])
            || ($p->source_type === EventJoinPaymentService::CHECKOUT_SOURCE && isset($p->financial_context['net_fee_minor'])))) {
            return min($amount, max(0, (int) $p->financial_context['net_fee_minor']));
        }
        if (in_array($p->type, ['deposit', 'commission'], true)) {
            return $amount;
        }
        if ($p->type === 'remaining' || ($p->financial_context['channel'] ?? '') === 'admin') {
            return 0;
        }

        return min($amount, max(0, (int) ($p->financial_context['net_fee_minor'] ?? $p->booking?->commission_fee_minor ?? 0)));
    }

    public function offline(Booking $b): void
    {
        $fee = (int) ($b->financial_context['offline_fee_minor'] ?? 0);
        if ($fee <= 0) {
            return;
        }
        DB::transaction(function () use ($b, $fee) {
            Business::whereKey($b->financial_context['business_id'])->lockForUpdate()->firstOrFail();
            $d = BusinessWalletDebt::firstOrCreate(['event_key' => 'offline:'.$b->id], [
                'business_id' => $b->financial_context['business_id'], 'booking_id' => $b->id,
                'type' => 'offline_fee', 'currency' => $b->currency, 'amount_minor' => $fee]);
            if ($d->wasRecentlyCreated) {
                $p = $this->chargeRecord($b, 'DEBT-'.$d->id, 'offline_fee', $fee, ['wallet_debt_id' => $d->id, 'conversion_pending' => true]);
                $d->update(['charge_record_id' => $p->id]);
            }
            $this->postKnownDebt($d);
        });
    }

    /** No credit until Stripe supplies a confirmed balance transaction. Safe before/after fulfilment. */
    public function sync(Payment $p, ?PaymentRefund $refund = null, ?string $refundState = null): void
    {
        if (! $p->booking || ! self::uses($p->booking) || ! StripeProcessingFees::eligible($p)) {
            return;
        }
        $c = $p->processing_cost;
        if (($c['status'] ?? '') !== 'confirmed' || ! isset($c['settlement_payment_minor'], $c['settlement_bookboll_fee_minor'])) {
            return;
        }
        $businessId = $p->financial_context['business_id'];
        DB::transaction(function () use ($p, $c, $businessId, $refund, $refundState) {
            Business::whereKey($businessId)->lockForUpdate()->firstOrFail();
            $full = in_array($p->type, ['full', 'remaining'], true)
                || ($p->type === 'deposit' && isset($p->financial_context['deposit_minor']) && $c['settlement_payment_minor'] > $c['settlement_bookboll_fee_minor']);
            $refund ??= $p->payment_refund_id ? PaymentRefund::find($p->payment_refund_id) : null;
            $state = $refundState ?? $refund?->status;
            $debts = $this->pendingDebts($businessId,$p,$c);
            if (! $full && ! ($refund && $refund->retainsBookbollFee()) && $debts->isEmpty()) {
                return;
            }
            $w = $this->ledger->wallet($businessId, $c['settlement_currency']);
            BusinessWallet::whereKey($w->id)->lockForUpdate()->firstOrFail();
            $gross = (int) $c['settlement_payment_minor'];
            $fee = (int) $c['settlement_bookboll_fee_minor'];
            $at = ($p->paid_at ?? $p->created_at)->copy();
            $meta = ['settlement_version' => 2, 'charge_id' => $p->charge_id, 'balance_transaction_id' => $c['balance_transaction_id'],
                'original_currency' => $p->currency, 'original_amount_minor' => Money::toMinor($p->amount, $p->currency),
                'original_fee_minor' => self::bookingFee($p), 'fee_minor' => $fee, 'processing_minor' => (int) $c['settlement_fee_minor'],
                'exchange_rate' => $c['exchange_rate'], 'release_policy' => 'stripe_automatic_payout'];
            $extra = ['booking_id' => $p->booking_id, 'payment_id' => $p->id, 'channel' => $p->financial_context['channel'], 'metadata' => $meta];
            if ($full) {
                $this->ledger->entry($w, 'receipt:'.$p->id, 'online_payment', $gross, $at, $extra + ['description' => 'Online payment · '.$p->booking->booking_id]);
                $this->ledger->entry($w, 'fee:'.$p->id, 'platform_fee', -$fee, $at, $extra + ['description' => 'Bookboll fee · '.$p->booking->booking_id]);
                if ($c['payer'] === 'provider' || $refund?->feePayer() === 'provider') $this->processing($w, $p, $at, $extra, $refund, $state);
            }
            if ($refund) {
                $this->refund($w, $p, $refund, $state, $full, $gross, $fee, $at, $extra);
            }
            if ($full && $p->processor_adjustment) {
                // A failed internal refund must not hide a later external loss.
                // Conversely, an active full refund already reserves this money.
                $internalActive = $refund && ! in_array($state, ['failed', 'canceled'], true);
                $this->processor($w, $p, $gross, $fee, $at, $extra, $internalActive);
            }
            $this->convertDebts($w,$p,$c,$debts);
        });
    }

    private function pendingDebts(int $businessId, Payment $p, array $c)
    {
        return BusinessWalletDebt::where('business_id',$businessId)->whereNull('wallet_entry_id')->whereNull('voided_at')
            ->where('currency',$p->currency)->where(function ($q) use ($c,$p) {
                $q->where('created_at','<',$c['payment_recorded_at'])->orWhere(fn($same)=>$same
                    ->where('created_at',$c['payment_recorded_at'])->where(fn($ids)=>$ids->whereNull('charge_record_id')->orWhere('charge_record_id','<',$p->id)));
            })->orderBy('id')->lockForUpdate()->get();
    }

    /** Caller holds the business and wallet locks. */
    public function convertDebts(BusinessWallet $w, Payment $p, array $c, $debts=null): void
    {
        foreach ($debts ?? $this->pendingDebts($w->business_id,$p,$c) as $debt) {
            // The conversion is fixed once to this actual settlement. It is
            // never repriced on cancellation, payment changes or future FX.
            $rate = $c['exchange_rate'] ?? ($c['settlement_amount_minor'] / $c['charge_amount_minor']);
            $converted = (int) round($debt->amount_minor * $rate);
            $this->postDebt($w, $debt, $converted, [
                'source_payment_id'=>$p->id, 'charge_id'=>$p->charge_id, 'balance_transaction_id'=>$c['balance_transaction_id'],
                'exchange_rate'=>$rate, 'rate_source'=>'stripe_settlement',
                'charge_amount_minor'=>$c['charge_amount_minor'], 'settlement_amount_minor'=>$c['settlement_amount_minor'],
            ]);
        }
    }

    /** Assessment uses identity conversion or the latest already verified rate for this business/pair. */
    public function postKnownDebt(BusinessWalletDebt $debt): void
    {
        if ($debt->wallet_entry_id || $debt->voided_at) return;
        $wallet = BusinessWallet::where('business_id', $debt->business_id)
            ->whereHas('entries', fn ($q) => $q->where('type', 'online_payment')->where('metadata->settlement_version', 2))
            ->where('currency', $debt->currency)->lockForUpdate()->first();
        if ($wallet) {
            $this->postDebt($wallet, $debt, (int) $debt->amount_minor, ['exchange_rate'=>1, 'rate_source'=>'same_currency']);
            return;
        }
        $p = Payment::where('financial_context->business_id', $debt->business_id)->where('currency', $debt->currency)
            ->where('method', 'online')->whereNotNull('charge_id')->where('processing_cost->status', 'confirmed')
            ->whereNotNull('processing_cost->balance_transaction_id')->whereNotNull('processing_cost->settlement_currency')
            ->whereNotNull('processing_cost->exchange_rate')->where('created_at', '<=', $debt->created_at)
            ->orderByDesc('paid_at')->orderByDesc('id')->first();
        if (!$p || !is_numeric($p->processing_cost['exchange_rate']) || $p->processing_cost['exchange_rate'] <= 0) return;
        $wallet = BusinessWallet::where('business_id', $debt->business_id)->where('currency', $p->processing_cost['settlement_currency'])->lockForUpdate()->first();
        if (!$wallet) return;
        $c = $p->processing_cost;
        $this->postDebt($wallet, $debt, (int) round($debt->amount_minor * $c['exchange_rate']), [
            'source_payment_id'=>$p->id, 'charge_id'=>$p->charge_id, 'balance_transaction_id'=>$c['balance_transaction_id'],
            'exchange_rate'=>$c['exchange_rate'], 'rate_source'=>'latest_confirmed_stripe_rate',
            'rate_verified_at'=>$c['verified_at'] ?? null,
            'charge_amount_minor'=>$c['charge_amount_minor'], 'settlement_amount_minor'=>$c['settlement_amount_minor'],
        ]);
    }

    /** Caller holds the business and wallet locks. The immutable fee is posted exactly once. */
    private function postDebt(BusinessWallet $w, BusinessWalletDebt $debt, int $converted, array $evidence): void
    {
        if ($debt->wallet_entry_id || $debt->voided_at) return;
        $conversion = $evidence + ['settlement_version'=>2, 'fee_type'=>$debt->type, 'original_currency'=>$debt->currency,
            'original_amount_minor'=>$debt->amount_minor, 'currency'=>$w->currency, 'amount_minor'=>$converted];
        if ($debt->type === 'membership_fee' && str_starts_with($debt->event_key, 'member-offline:')) {
            $conversion['member_payment_id'] = (int) substr($debt->event_key, strlen('member-offline:'));
        }
        $entry = $this->ledger->entry($w, 'debt:'.$debt->id, 'offline_fee', -$converted, now(), [
            'booking_id'=>$debt->booking_id, 'channel'=>'admin',
            'description'=>$debt->type==='membership_fee' ? 'Offline membership fee' : 'Offline booking fee · '.$debt->booking?->booking_id,
            'metadata'=>$conversion]);
        $debt->update(['wallet_entry_id'=>$entry->id, 'conversion'=>$conversion, 'converted_at'=>now()]);
        if ($debt->charge_record_id) {
            $record = Payment::find($debt->charge_record_id);
            $record?->forceFill(['status'=>'unpaid', 'paid_at'=>null,
                'notes'=>'System fee assessed · awaiting collection from cleared provider funds',
                'financial_context'=>array_merge($record->financial_context, ['conversion_pending'=>false, 'wallet_conversion'=>$conversion])])->saveQuietly();
        }
        SystemFeeCollections::schedule($w->business_id);
    }

    private function processing(BusinessWallet $w, Payment $p, $at, array $extra, ?PaymentRefund $refund, ?string $state): void
    {
        $reversed = ($refund && ! in_array($state, ['failed', 'canceled'], true)) || (int) ($p->processor_adjustment['loss_minor'] ?? 0) > 0;
        $payer = $refund?->status === 'succeeded' && $refund->feePayer() ? $refund->feePayer() : $p->processing_cost['payer'];
        foreach (['held', 'immediate'] as $timing) {
            $target = $payer === 'provider' && ($timing === 'immediate') === (bool) $reversed ? -(int) $p->processing_cost['settlement_fee_minor'] : 0;
            $this->delta($w, 'settlement-cost:'.$p->id.':'.$timing, 'processing_fee', $target, $timing === 'held' ? $at : now(),
                array_replace($extra, ['stripe_settlement_required'=>$timing === 'held', 'description' => 'Stripe processing cost · '.$p->booking->booking_id]));
        }
    }

    private function refund(BusinessWallet $w, Payment $p, PaymentRefund $refund, string $state, bool $full, int $gross, int $fee, $at, array $extra): void
    {
        $active = ! in_array($state, ['failed', 'canceled'], true);
        $key = 'settlement-refund:'.$refund->id.':'.$p->id;
        // Customer refunds stay in booking currency. Reverse the original
        // provider allocation in its original settlement currency.
        $this->delta($w, $key.':gross', 'refund', $active && $full ? -$gross : 0, $at, array_replace($extra, ['description' => 'Refund · '.$p->booking->booking_id]));
        $this->delta($w, $key.':fee', 'fee_reversal', $active && $full ? $fee : 0, $at, array_replace($extra, ['description' => 'Original Bookboll fee reversed']));
        $retained = $this->delta($w, $key.':retained', 'retained_fee', $active && $refund->retainsBookbollFee() ? -$fee : 0, now(),
            array_replace($extra, ['description' => 'Refund · Provider covers the Bookboll fee']));
        if ((int)$refund->policy_version<4 && $state === 'succeeded' && $refund->retainsBookbollFee() && $retained && empty($retained->metadata['charge_record_id'])) {
            $record = $this->chargeRecord($p->booking, 'REFUND-'.$refund->id.'-'.$p->id, 'retained_refund_fee', self::bookingFee($p), ['wallet_entry_id' => $retained->id]);
            $retained->update(['metadata' => array_merge($retained->metadata, ['charge_record_id' => $record->id])]);
        }
    }

    private function processor(BusinessWallet $w, Payment $p, int $gross, int $fee, $at, array $extra, bool $internalActive = false): void
    {
        $loss = $internalActive ? 0 : (int) ($p->processor_adjustment['loss_minor'] ?? 0);
        $originalTotal = max(1, Money::toMinor($p->amount, $p->currency));
        $amount = (int) round(($gross - $fee) * min($loss, $originalTotal) / $originalTotal);
        $this->delta($w, 'settlement-processor:'.$p->id, 'processor_reversal', -$amount, $at, array_replace($extra, ['description' => 'Stripe reversal · '.$p->booking->booking_id]));
    }

    private function delta(BusinessWallet $w, string $key, string $type, int $target, $at, array $extra): ?BusinessWalletEntry
    {
        $rows = $w->entries()->where('metadata->settlement_key', $key);
        $amount = $target - (int) (clone $rows)->sum('amount_minor');
        if (! $amount) {
            return (clone $rows)->latest('id')->first();
        }
        $extra['metadata'] = array_merge($extra['metadata'] ?? [], ['settlement_key' => $key]);

        return $this->ledger->entry($w, $key.':'.((clone $rows)->count() + 1), $type, $amount, $at, $extra);
    }

    public function pending(int $businessId): int
    {
        return Payment::where('financial_context->business_id', $businessId)->where('financial_context->wallet_version', 2)
            ->where('method', 'online')->whereNotNull('charge_id')->where(fn ($q) => $q->whereIn('type', ['full', 'remaining'])->orWhere(fn ($d) => $d->where('type', 'deposit')->whereNotNull('financial_context->deposit_minor'))->orWhereIn('payment_refund_id', PaymentRefund::where('requested_for', 'provider')->where('policy_version', '<', 2)->whereNotIn('status', ['failed', 'canceled'])->select('id')))
            ->where(fn ($q) => $q->whereNull('processing_cost')->orWhereNull('processing_cost->settlement_payment_minor'))->count()
            + BusinessWalletDebt::where('business_id', $businessId)->whereNull('wallet_entry_id')->whereNull('voided_at')->count();
    }

    private function chargeRecord(Booking $b, string $reference, string $type, int $fee, array $extra): Payment
    {
        return Payment::withoutEvents(fn () => Payment::firstOrCreate(['payment_id' => 'WALLET-'.$reference], [
            'user_id' => Business::find($b->financial_context['business_id'])?->owner_id ?: ($b->created_by ?: $b->user_id),
            'created_by' => auth()->id(), 'type' => $type, 'source_type' => 'wallet_fee', 'date' => now()->toDateString(), 'paid_at' => $type === 'offline_fee' ? null : now(),
            'amount' => Money::toMajor($fee, $b->currency), 'currency' => $b->currency, 'recipient' => '@bookboll', 'method' => 'wallet', 'status' => $type === 'offline_fee' ? 'unpaid' : 'paid',
            'notes' => $type === 'offline_fee' ? 'Offline booking fee · waiting for a verified Stripe conversion rate' : 'Refund · Provider covers the Bookboll fee',
            'financial_context' => array_merge($b->financial_context, $extra, ['wallet_charge' => true, 'wallet_booking_id' => $b->id, 'booking_ref' => $b->booking_id,
                'venue_name' => $b->venue?->name, 'listing_id' => $b->listing_id, 'listing_name' => $b->listing?->name,
                'fee_rate' => $type === 'offline_fee' ? $b->financial_context['offline_fee_rate'] : ($b->financial_context['fee_rate'] ?? null)])]));
    }
}
