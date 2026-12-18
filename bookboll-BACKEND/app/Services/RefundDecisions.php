<?php

namespace App\Services;

use App\Models\{CustomerBookingCredit as Credit, PaymentRefund, User};
use Illuminate\Support\Facades\DB;

/** One decision per approved refund, even when a charge covers several receipts.
 * The existing refund row records the sale reversal. Its locked credit_context
 * records delivery separately. The same AUD lots back both stages. */
final class RefundDecisions
{
    public static function open(PaymentRefund $refund, array $funding): void
    {
        if (!config('refund_decisions.enabled')) return;
        $rows = collect($funding['rows']);
        $payer = $rows->first()['user_id'] ?? null;
        abort_unless(DB::transactionLevel() && $refund->status === 'submitting'
            && $rows->pluck('user_id')->unique()->count() === 1
            && $refund->delivery_method === 'bookboll_credit' && $payer > 0
            && $rows->pluck('payment_id')->sort()->values()->all() === collect($refund->payment_ids)->sort()->values()->all()
            && $rows->every(fn ($r) => $r['currency'] === $refund->currency && $r['aud_minor'] > 0 && $r['native_minor'] > 0)
            && $rows->sum('native_minor') === (int)$refund->amount_minor
            && $rows->sum('aud_minor') === (int)$funding['amount_minor'],
            409, 'The refund and its funding must reconcile before offering a choice.');

        $context = $refund->credit_context;
        unset($context['consented_by'], $context['consented_at'], $context['consent_basis']);
        $context['decision'] = [
            'state'=>'awaiting_decision', 'payer_id'=>(int)$payer, 'opened_at'=>now()->toIso8601String(),
            'currency'=>$refund->currency, 'amount_minor'=>(int)$refund->amount_minor,
            'backing_minor'=>(int)$funding['amount_minor'],
        ];
        $refund->credit_context = $context;
    }

    public static function state(Credit $lot): ?string
    {
        if (empty($lot->metadata['decision_required'])) return null;
        $refund = $lot->payment?->paymentRefund;
        if (!$refund || $refund->id != $lot->refund_id) return 'needs_review';
        return $refund->credit_context['decision']['state'] ?? 'needs_review';
    }

    /** Internal transition only. A card choice stays reserved until processor settlement. */
    public function choose(User $payer, int $refundId, string $destination): array
    {
        abort_unless(in_array($destination, ['credit','card'], true), 422, 'Choose credit or the original card.');
        return DB::transaction(function () use ($payer, $refundId, $destination) {
            app(FinancialHandoverAccounting::class)->lockPayoutOwner();
            User::whereKey($payer->id)->lockForUpdate()->firstOrFail();
            $refund = PaymentRefund::lockForUpdate()->findOrFail($refundId);
            $context = $refund->credit_context;
            $decision = $context['decision'] ?? null;
            abort_unless($decision && $decision['payer_id'] === $payer->id, 403, 'Only the original payer can choose.');
            $state = $destination === 'credit' ? 'credit_accepted' : 'card_requested';
            if ($decision['state'] === $state) return $decision;
            abort_unless($decision['state'] === 'awaiting_decision' && $refund->status === 'succeeded'
                && $refund->delivery_method === 'bookboll_credit', 409, 'This refund is no longer awaiting a choice.');
            $lots = Credit::where('refund_id', $refund->id)->orderBy('id')->lockForUpdate()->with('payment')->get();
            abort_unless($lots->isNotEmpty() && $lots->sum('amount_minor') === $decision['backing_minor']
                && $lots->sum('native_amount_minor') === $decision['amount_minor']
                && $lots->pluck('payment_id')->sort()->values()->all() === collect($refund->payment_ids)->sort()->values()->all(),
                409, 'Refund funding needs review.');
            $funding = collect($context['rows'])->keyBy('payment_id');
            foreach ($lots as $lot) {
                $p = $lot->payment;
                $row = $funding->get($lot->payment_id);
                abort_unless($p && $p->payment_refund_id == $refund->id && $p->user_id == $payer->id
                    && $row && $lot->amount_minor === $row['aud_minor'] && $lot->native_amount_minor === $row['native_minor']
                    && $p->charge_id === $refund->charge_id && $p->status === 'refunded' && $p->method === 'online'
                    && empty($p->processor_adjustment['loss_minor']) && empty($p->processor_adjustment['dispute_id'])
                    && $lot->source_type === 'refund_credit' && $lot->user_id == $payer->id
                    && $lot->currency === 'AUD' && $lot->native_currency === $decision['currency']
                    && !empty($lot->metadata['decision_required']) && !$lot->revoked_at && !$lot->blocked_at
                    && !$lot->uses()->exists() && !$lot->bankRefunds()->exists(), 409, 'The refund is on hold for review.');
            }
            $decision['state'] = $state;
            $decision['decided_by'] = $payer->id;
            $decision['decided_at'] = now()->toIso8601String();
            $context['decision'] = $decision;
            $refund->update(['credit_context'=>$context]);
            if ($destination === 'credit') {
                foreach ($lots as $lot) {
                    $lot->update(['available_at'=>now(), 'metadata'=>array_replace($lot->metadata, [
                        'title'=>'Payment refunded as Bookboll credit', 'consented_by'=>$payer->id,
                        'consented_at'=>$decision['decided_at'],
                    ])]);
                }
            }
            return $decision;
        });
    }
}
