<?php

namespace App\Services;

use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/** One cumulative reversal for membership receipts, including pre-settlement holds. */
class MembershipWalletLedger
{
    public static function uses(Payment $payment): bool
    {
        return $payment->source_type === 'membership' && $payment->method === 'online'
            && ($payment->financial_context['wallet_version'] ?? 0) === 2;
    }

    /** Always called with current Stripe evidence, never an event's old snapshot. */
    public function reconcile(Payment $payment, array $charge, ?array $dispute = null): void
    {
        $charge=app(CustomerCreditBankRefunds::class)->withoutCashouts($charge);
        if (!self::uses($payment)) return;
        abort_unless(($charge['id'] ?? '') === $payment->charge_id
            && strtoupper($charge['currency'] ?? '') === $payment->currency
            && (int) ($charge['amount'] ?? 0) === Money::toMinor($payment->amount, $payment->currency),
            409, 'Stripe reversal does not match the membership receipt.');

        $this->locked($payment, function (Payment $p) use ($charge, $dispute) {
            $total = Money::toMinor($p->amount, $p->currency);
            $internal = PaymentRefund::where('charge_id', $p->charge_id)->get()->reject(fn($r)=>$r->delivery_method==='bookboll_credit');
            $refunds = collect($charge['refunds']['data'] ?? []);
            $matches = fn ($r, $saved) => (!empty($saved->stripe_refund_id) && ($r['id'] ?? '') === $saved->stripe_refund_id)
                || ($r['metadata']['bookboll_refund_key'] ?? '') === $saved->idempotency_key;
            $known = fn ($r) => $internal->contains(fn ($saved) => $matches($r, $saved));
            $returnedInternally = $internal->filter(fn ($saved) => $saved->status === 'succeeded'
                || $refunds->contains(fn ($r) => ($r['status'] ?? '') === 'succeeded' && $matches($r, $saved)))->sum('amount_minor');
            $returned = min($total, max(0, (int) ($charge['amount_refunded'] ?? 0)));
            $externalRefund = max(0, $returned - $returnedInternally);
            $pending = $refunds->reject($known)->whereIn('status', ['pending','requires_action'])->sum('amount');
            $prior = $p->processor_adjustment ?? [];
            if ($dispute !== null) {
                abort_unless(strtoupper($dispute['currency'] ?? '') === $p->currency
                    && (!isset($dispute['charge']) || $dispute['charge'] === $p->charge_id), 409, 'Dispute does not match the membership receipt.');
                $prior = ['dispute_id'=>$dispute['id'], 'dispute_status'=>$dispute['status'],
                    'dispute_amount_minor'=>(int) $dispute['amount'], 'dispute_return_pending'=>StripeReversalMovements::awaitingDisputeReturn($dispute)];
            }
            $disputed = (in_array($prior['dispute_status'] ?? '', ['needs_response','under_review','lost'], true) || ($prior['dispute_return_pending']??false))
                ? (int) ($prior['dispute_amount_minor'] ?? 0) : 0;
            $loss = min($total, $externalRefund + $pending + $disputed);
            $feeLoss = (int) round((int) ($p->financial_context['net_fee_minor'] ?? 0) * $loss / max(1, $total));
            $adjustment = [
                'loss_minor'=>$loss, 'fee_loss_minor'=>$feeLoss, 'provider_loss_minor'=>$loss - $feeLoss,
                'state'=>$disputed ? 'disputed' : ($pending ? 'pending' : 'refunded'),
                'external_refunded_minor'=>$externalRefund, 'external_pending_minor'=>$pending,
                'dispute_id'=>$prior['dispute_id'] ?? null, 'dispute_status'=>$prior['dispute_status'] ?? null,
                'dispute_amount_minor'=>$prior['dispute_amount_minor'] ?? 0, 'dispute_return_pending'=>$prior['dispute_return_pending'] ?? false,
            ];
            // Keep the resolved dispute identity so a later refund event can fetch its current state.
            $adjustment = $loss || $adjustment['dispute_id'] ? $adjustment : null;
            $internalSucceeded = $p->payment_refund_id && PaymentRefund::whereKey($p->payment_refund_id)->where('status', 'succeeded')->exists();
            $p->forceFill(['processor_adjustment'=>$adjustment, 'status'=>$returned === $total || $internalSucceeded ? 'refunded' : 'paid'])->saveQuietly();
            $this->post($p);
            app(MembershipReceiptReconciliation::class)->sync($p);
        });
    }

    /** Refund creation calls this before contacting Stripe; unknown outcomes keep their hold. */
    public function sync(Payment $payment): void
    {
        if (self::uses($payment)) $this->locked($payment, function (Payment $p) {
            $this->post($p);
            app(MembershipReceiptReconciliation::class)->sync($p);
        });
    }

    private function locked(Payment $payment, callable $action): void
    {
        DB::transaction(function () use ($payment, $action) {
            if ($id = $payment->financial_context['business_id'] ?? null) Business::whereKey($id)->lockForUpdate()->firstOrFail();
            $action(Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail());
        }, 3);
    }

    private function post(Payment $p): void
    {
        $c = $p->processing_cost ?? [];
        $businessId = $p->financial_context['business_id'] ?? null;
        if (!$businessId || ($c['status'] ?? '') !== 'confirmed') return;
        $wallet = BusinessWallet::where('business_id', $businessId)->where('currency', $c['settlement_currency'])->lockForUpdate()->first();
        if (!$wallet) return;
        $credit = $wallet->entries()->where('payment_id', $p->id)->where('type', 'online_payment')->first();
        if (!$credit) return; // No provider credit exists before settlement.
        $total = Money::toMinor($p->amount, $p->currency);
        $refund = $p->payment_refund_id ? PaymentRefund::find($p->payment_refund_id) : null;
        $active = $refund && !in_array($refund->status, ['failed','canceled'], true);
        $loss = min($total, max($active ? $total : 0, (int) ($p->processor_adjustment['loss_minor'] ?? 0)));
        $amount = (int) round(((int) $c['settlement_payment_minor'] - (int) $c['settlement_bookboll_fee_minor']) * $loss / max(1, $total));
        $retained = $active && $refund->retainsBookbollFee() ? (int)$c['settlement_bookboll_fee_minor'] : 0;

        $extra = ['payment_id'=>$p->id, 'channel'=>$credit->channel, 'metadata'=>[
            'membership_reversal'=>true, 'retained_platform_fee_minor'=>$retained, 'charge_id'=>$p->charge_id, 'balance_transaction_id'=>$c['balance_transaction_id'],
            'refund_id'=>$refund?->id, 'dispute_id'=>$p->processor_adjustment['dispute_id'] ?? null,
        ]];
        // Include the previous membership refund implementation's entries when calculating the delta.
        $reversals = $wallet->entries()->where('payment_id', $p->id)->whereIn('type', ['refund','processor_reversal','processor_recovery','refund_failed']);
        $this->delta($wallet, $p, $reversals, 'principal', -$amount, $active ? 'refund' : 'processor_reversal', true, $extra);
        $retainedRows=$wallet->entries()->where('payment_id',$p->id)->where('type','retained_fee');
        $this->delta($wallet,$p,$retainedRows,'retained-fee',-$retained,'retained_fee',false,$extra);
        foreach ([true, false] as $held) {
            $costs = $wallet->entries()->where('payment_id', $p->id)->where('type', 'processing_fee')->where('stripe_settlement_required', $held);
            $payer = $refund?->status === 'succeeded' && $refund->feePayer() ? $refund->feePayer() : ($c['payer'] ?? 'provider');
            $target = $payer === 'provider' && ($held === ($loss === 0)) ? -(int) $c['settlement_fee_minor'] : 0;
            $this->delta($wallet, $p, $costs, $held ? 'cost-held' : 'cost-immediate', $target, 'processing_fee', $held, $extra);
        }
    }

    private function delta(BusinessWallet $wallet, Payment $p, $rows, string $bucket, int $target, string $type, bool $held, array $extra): void
    {
        $delta = $target - (int) (clone $rows)->sum('amount_minor');
        if (!$delta) return;
        app(BusinessWalletLedger::class)->entry($wallet, 'membership-adjustment:'.$p->id.':'.$bucket.':'.((clone $rows)->count()+1),
            $type, $delta, now(), $extra + ['stripe_settlement_required'=>$held,
                'description'=>($delta < 0 ? 'Membership refund / dispute adjustment' : 'Membership adjustment released').' · '.$p->payment_id]);
    }
}
