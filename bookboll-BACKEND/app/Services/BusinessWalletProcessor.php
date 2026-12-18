<?php

namespace App\Services;

use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Support\Money;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Stripe\Event;

/** Reconcile processor reversals outside our refund action, including partial disputes. */
class BusinessWalletProcessor
{
    public function __construct(private StripeRefundGateway $gateway, private BusinessWalletLedger $ledger) {}

    public function webhook(Event $event): void
    {
        if (! BusinessWalletLedger::enabled() || ($event->account ?? null)) {
            return;
        }
        $object = $event->data->object;
        $chargeId = str_starts_with($event->type, 'charge.dispute.') ? $object->charge : ($event->type === 'charge.refunded' ? $object->id : $object->charge);
        if (! $chargeId || ! Payment::where('charge_id', $chargeId)->where(fn ($q) => $q
            ->whereIn('financial_context->wallet_version', [1, 2])->orWhere('processing_cost->status', 'confirmed')->orWhere('source_type','event_join'))->exists()) {
            return;
        }
        Cache::lock('stripe-refund:'.$chargeId, 60)->block(10, function () use ($chargeId, $event, $object) {
            $charge = $this->gateway->charge($chargeId, null);
            $saved = Payment::where('charge_id', $chargeId)->get()->first(fn ($p) => !empty($p->processor_adjustment['dispute_id']))?->processor_adjustment;
            $disputeId = str_starts_with($event->type, 'charge.dispute.') ? $object->id : ($saved['dispute_id'] ?? null);
            $dispute = $disputeId ? $this->gateway->dispute($disputeId) : null;
            $this->reconcile($charge, $dispute);
        });
    }

    public function reconcile(array $charge, ?array $dispute = null): void
    {
        $charge=app(CustomerCreditBankRefunds::class)->withoutCashouts($charge);
        $before=Payment::where('charge_id',$charge['id'])->get()->mapWithKeys(fn($p)=>[$p->id=>json_encode([$p->status,$p->processor_adjustment])]);
        // Reserve principal first, even if cost evidence still needs reconciliation.
        DB::transaction(function () use ($charge, $dispute) {
            app(FinancialHandoverAccounting::class)->lockPayoutOwner();
            $this->reconcilePrincipal($charge, $dispute);
        }, 3);
        app(StripeDisputeFees::class)->reconcile($charge, $dispute);
        app(StripeReversalMovements::class)->reconcile($charge, $dispute);
        foreach (Payment::where('charge_id', $charge['id'])->whereNotNull('booking_id')->with('booking')->get()->filter(fn($p)=>$before->get($p->id)!==json_encode([$p->status,$p->processor_adjustment]))->unique('booking_id') as $p) {
            if ($p->booking) app(\App\Support\BookingPaymentSync::class)->reversal($p->booking);
        }
    }

    private function reconcilePrincipal(array $charge, ?array $dispute): void
    {
        foreach (Payment::where('charge_id', $charge['id'])->where('source_type', 'membership')->get() as $membership) {
            app(MembershipWalletLedger::class)->reconcile($membership, $charge, $dispute);
        }
        $payments = Payment::where('charge_id', $charge['id'])->where('method', 'online')->whereIn('type', ['full', 'remaining', 'deposit', 'commission'])->with('booking')->orderBy('id')->get()
            ->filter(fn ($p) => $p->source_type !== 'membership' && ($p->booking || in_array($p->financial_context['operator'] ?? '', ['bookboll','event_host'], true)));
        if ($payments->isEmpty()) {
            return;
        }
        $currency = strtoupper($charge['currency']);
        $total = (int) $charge['amount'];
        abort_unless($total > 0 && $payments->every(fn ($p) => $p->currency === $currency), 409, 'Processor reversal currency does not match its receipts.');
        // Each in-app refund already reverses its own booking's wallet entries.
        $internal = PaymentRefund::where('charge_id', $charge['id'])->whereNotIn('status', ['failed','canceled'])->get()
            ->reject(fn($r)=>$r->delivery_method==='bookboll_credit');
        $processorRefunds = collect($charge['refunds']['data'] ?? []);
        $known = fn ($r) => $internal->contains(fn ($saved) => ($r['id'] ?? '') === $saved->stripe_refund_id
            || ($r['metadata']['bookboll_refund_key'] ?? '') === $saved->idempotency_key);
        $matched = $processorRefunds->filter($known)->where('status', 'succeeded');
        $internalReturned = $internal->filter(fn ($saved) => $saved->status === 'succeeded' || $matched->contains(fn ($r) =>
            ($r['id'] ?? '') === $saved->stripe_refund_id || ($r['metadata']['bookboll_refund_key'] ?? '') === $saved->idempotency_key))->sum('amount_minor');
        $refunded = max(0, (int) ($charge['amount_refunded'] ?? 0) - $internalReturned);
        $pending = $processorRefunds->reject($known)->whereIn('status', ['pending','requires_action'])->sum('amount');
        if (!$dispute) {
            $saved = $payments->first(fn ($p) => !empty($p->processor_adjustment['dispute_id']));
            if ($saved && !empty($saved->processor_adjustment['dispute_status'])) $dispute = [
                'id'=>$saved->processor_adjustment['dispute_id'], 'status'=>$saved->processor_adjustment['dispute_status'],
                'amount'=>$saved->processor_adjustment['dispute_amount_minor'] ?? 0, 'return_pending'=>$saved->processor_adjustment['dispute_return_pending'] ?? false,
            ];
            elseif ($saved && ($saved->processor_adjustment['state'] ?? '') === 'disputed') return;
        }
        if ($dispute) abort_unless((!isset($dispute['charge']) || $dispute['charge']===$charge['id'])
            && (!isset($dispute['currency']) || strtoupper($dispute['currency'])===$currency),409,'Dispute does not match its receipts.');
        $activeDispute = $dispute && (in_array($dispute['status'] ?? '', ['needs_response', 'under_review', 'lost'], true)
            || StripeReversalMovements::awaitingDisputeReturn($dispute) || ($dispute['return_pending'] ?? false));
        $disputed = $activeDispute ? (int) $dispute['amount'] : 0;
        $coveredIds = $internal->flatMap(fn ($refund) => $refund->payment_ids)->unique()->all();
        $payments = $payments->whereNotIn('id', $coveredIds);
        $total = max(0, $total - $internal->sum('amount_minor'));
        if (!$total) return;
        $loss = min($total, $refunded + $pending + $disputed);
        $state = ($pending > 0 || $activeDispute && $dispute['status'] !== 'lost') ? 'disputed' : 'refunded';
        $cursor = 0;
        foreach ($payments as $p) {
            $amount = Money::toMinor($p->amount, $currency);
            // Cumulative allocation conserves every minor unit across multi-slot charges.
            $part = intdiv(min($total, $cursor + $amount) * $loss, $total) - intdiv(min($total, $cursor) * $loss, $total);
            $cursor += $amount;
            DB::transaction(function () use ($p, $part, $dispute, $state) {
                if (in_array($p->financial_context['operator'] ?? '', ['bookboll','event_host'], true)) {
                    $p = Payment::whereKey($p->id)->lockForUpdate()->firstOrFail();
                    $p->forceFill(['processor_adjustment'=>['loss_minor'=>$part, 'state'=>$state,
                        'dispute_id'=>$dispute['id'] ?? ($p->processor_adjustment['dispute_id'] ?? null),
                        'dispute_status'=>$dispute['status'] ?? null, 'dispute_amount_minor'=>$dispute['amount'] ?? 0, 'dispute_return_pending'=>$dispute ? (StripeReversalMovements::awaitingDisputeReturn($dispute) || ($dispute['return_pending']??false)) : false]])->saveQuietly();
                    return;
                }
                if (SettlementWalletLedger::uses($p->booking)) {
                    Business::whereKey($p->financial_context['business_id'])->lockForUpdate()->firstOrFail();
                    $p = Payment::whereKey($p->id)->lockForUpdate()->firstOrFail();
                    $feeLoss = min(SettlementWalletLedger::bookingFee($p), (int) round($part * SettlementWalletLedger::bookingFee($p) / max(1, Money::toMinor($p->amount, $p->currency))));
                    $adjustment = ['loss_minor' => $part, 'fee_loss_minor' => $feeLoss, 'provider_loss_minor' => $part - $feeLoss, 'state' => $state, 'dispute_id' => $dispute['id'] ?? null, 'dispute_status'=>$dispute['status'] ?? null, 'dispute_amount_minor'=>$dispute['amount'] ?? 0, 'dispute_return_pending'=>$dispute ? (StripeReversalMovements::awaitingDisputeReturn($dispute) || ($dispute['return_pending']??false)) : false];
                    if ($p->processor_adjustment !== $adjustment) {
                        $p->forceFill(['processor_adjustment' => $adjustment])->saveQuietly();
                    }
                    app(SettlementWalletLedger::class)->sync($p);

                    return;
                }
                $w = $this->ledger->wallet($p->booking->financial_context['business_id'], $p->currency);
                BusinessWallet::whereKey($w->id)->lockForUpdate()->firstOrFail();
                $p = Payment::whereKey($p->id)->lockForUpdate()->firstOrFail();
                $this->ledger->processorPayment($w, $p, ['loss_minor' => $part, 'state' => $state, 'dispute_id' => $dispute['id'] ?? null, 'dispute_status'=>$dispute['status'] ?? null, 'dispute_amount_minor'=>$dispute['amount'] ?? 0, 'dispute_return_pending'=>$dispute ? (StripeReversalMovements::awaitingDisputeReturn($dispute) || ($dispute['return_pending']??false)) : false]);
            });
        }
        // Payment writes invalidate the report cache after commit.
    }
}
