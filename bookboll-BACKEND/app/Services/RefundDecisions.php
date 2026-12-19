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
        $days = config('refund_decisions.fallback_days');
        if ($days >= 7 && $days <= 90 && config('refund_decisions.deliver_cards')
            && $refund->charge_id && !$refund->stripe_account_id && $refund->requested_by > 0) {
            $context['decision']['auto_card_at'] = strtotime($context['decision']['opened_at']) + $days * 86400;
        }
        $refund->credit_context = $context;
    }

    public static function state(Credit $lot): ?string
    {
        if (empty($lot->metadata['decision_required'])) return null;
        $refund = $lot->linkedRefund();
        if (!$refund || $refund->id != $lot->refund_id) return 'needs_review';
        if (isset($refund->credit_context['decision']['recovered'][$lot->id])) return 'credit_accepted';
        return $refund->credit_context['decision']['state'] ?? 'needs_review';
    }

    /** One prompt per approved charge or scoped refund, including multi-receipt checkouts. */
    public function pending(User $payer): array
    {
        $lots = Credit::where('user_id', $payer->id)->where('source_type', 'refund_credit')
            ->whereNotNull('refund_id')->where('metadata->decision_required', true)
            ->whereNull('blocked_at')->whereNull('revoked_at')
            ->with(['payment.paymentRefund','refund'])->withCount(['uses','bankRefunds'])->get()->groupBy('refund_id');
        if ($lots->isEmpty()) return [];
        $ids = $lots->keys();
        return PaymentRefund::whereIn('id', $ids)->where('status', 'succeeded')
            ->where('delivery_method', 'bookboll_credit')
            ->where('credit_context->decision->state', 'awaiting_decision')
            ->latest('id')->get(['id','payment_ids','credit_context','currency','amount_minor'])
            ->filter(fn ($r) => ($r->credit_context['decision']['payer_id'] ?? null) === $payer->id
                && $lots[$r->id]->sum('native_amount_minor')===(int)$r->amount_minor
                && $lots[$r->id]->sum('amount_minor')===($r->credit_context['decision']['backing_minor']??null)
                && $lots[$r->id]->every(fn ($lot) => !$lot->uses_count && !$lot->bank_refunds_count
                    && CustomerCreditBankRefunds::originalPayment($lot)
                    && empty($lot->payment->processor_adjustment['loss_minor']) && empty($lot->payment->processor_adjustment['dispute_id']))
                && $lots[$r->id]->pluck('payment_id')->sort()->values()->all() === collect($r->payment_ids)->sort()->values()->all())
            ->map(fn ($r) => [
                'id'=>$r->id, 'amount_minor'=>(int)$r->amount_minor, 'currency'=>$r->currency,
                'payment_ids'=>$r->payment_ids, 'opened_at'=>$r->credit_context['decision']['opened_at'],
                'deadline_passed'=>self::expired($r->credit_context['decision']),
                'auto_card_at'=>$r->credit_context['decision']['auto_card_at'] ?? null,
            ])->values()->all();
    }

    public static function expired(array $decision): bool
    {
        $at = $decision['auto_card_at'] ?? null;
        $start = strtotime($decision['opened_at'] ?? '');
        return is_int($at) && $start && $at >= $start + 7 * 86400
            && $at <= $start + 90 * 86400 && now()->timestamp >= $at;
    }

    public function queueExpired(): void
    {
        if (!config('refund_decisions.deliver_cards')) return;
        PaymentRefund::where('status','succeeded')->where('delivery_method','bookboll_credit')
            ->where('credit_context->decision->state','awaiting_decision')
            ->whereNotNull('credit_context->decision->auto_card_at')
            ->where('credit_context->decision->auto_card_at','<=',now()->timestamp)
            ->chunkById(50, function ($refunds) {
                foreach ($refunds as $refund) {
                    try {
                        $decision = $refund->credit_context['decision'];
                        $payer = User::findOrFail($decision['payer_id']);
                        $this->resolve($payer, $refund->id, 'card', null, true);
                    } catch (\Throwable $e) {
                        // A held refund must stay reserved without delaying other deliveries.
                        report($e);
                    }
                }
            });
    }

    /** A card choice stays reserved until processor settlement. */
    public function choose(User $payer, int $refundId, string $destination, ?array $reviewed = null): array
    {
        return $this->resolve($payer, $refundId, $destination, $reviewed, false);
    }

    private function resolve(User $payer, int $refundId, string $destination, ?array $reviewed, bool $automatic): array
    {
        abort_unless(in_array($destination, ['credit','card'], true), 422, 'Choose credit or the original card.');
        return DB::transaction(function () use ($payer, $refundId, $destination, $reviewed, $automatic) {
            app(FinancialHandoverAccounting::class)->lockPayoutOwner();
            User::whereKey($payer->id)->lockForUpdate()->firstOrFail();
            $refund = PaymentRefund::lockForUpdate()->findOrFail($refundId);
            $context = $refund->credit_context;
            $decision = $context['decision'] ?? null;
            abort_unless($decision && $decision['payer_id'] === $payer->id, 403, 'Only the original payer can choose.');
            abort_unless($refund->currency === $decision['currency'] && (int)$refund->amount_minor === $decision['amount_minor']
                && (!$reviewed || ($reviewed['currency'] === $decision['currency']
                    && (int)$reviewed['amount_minor'] === $decision['amount_minor'])),
                409, 'The refund amount has changed. Refresh your wallet before choosing.');
            $state = $destination === 'credit' ? 'credit_accepted' : 'card_requested';
            if ($decision['state'] === $state) return $decision;
            abort_unless($decision['state'] === 'awaiting_decision' && $refund->status === 'succeeded'
                && $refund->delivery_method === 'bookboll_credit', 409, 'This refund is no longer awaiting a choice.');
            if ($automatic) {
                abort_unless($destination === 'card' && self::expired($decision) && $refund->requested_by > 0
                    && !$refund->stripe_account_id, 409, 'Automatic refund needs review.');
            } else {
                abort_if($destination === 'credit' && self::expired($decision), 409, 'The deadline passed. Your refund is due back to your card.');
            }
            $lots = Credit::where('refund_id', $refund->id)->orderBy('id')->lockForUpdate()->with('payment')->get();
            abort_unless($lots->isNotEmpty() && $lots->sum('amount_minor') === $decision['backing_minor']
                && $lots->sum('native_amount_minor') === $decision['amount_minor']
                && $lots->pluck('payment_id')->sort()->values()->all() === collect($refund->payment_ids)->sort()->values()->all(),
                409, 'Refund funding needs review.');
            $funding = collect($context['rows'])->keyBy('payment_id');
            foreach ($lots as $lot) {
                if ($automatic) abort_unless(CustomerCreditBankRefunds::originalPayment($lot), 409, 'Original payment needs review.');
                $p = $lot->payment;
                $row = $funding->get($lot->payment_id);
                abort_unless($p && $lot->linkedRefund()?->id == $refund->id && $p->user_id == $payer->id
                    && $row && $lot->amount_minor === $row['aud_minor'] && $lot->native_amount_minor === $row['native_minor']
                    && $p->charge_id === $refund->charge_id && ($lot->portion || $p->status === 'refunded') && $p->method === 'online'
                    && empty($p->processor_adjustment['loss_minor']) && empty($p->processor_adjustment['dispute_id'])
                    && $lot->source_type === 'refund_credit' && $lot->user_id == $payer->id
                    && $lot->currency === 'AUD' && $lot->native_currency === $decision['currency']
                    && !empty($lot->metadata['decision_required']) && !$lot->revoked_at && !$lot->blocked_at
                    && !$lot->uses()->exists() && !$lot->bankRefunds()->exists(), 409, 'The refund is on hold for review.');
            }
            $decision['state'] = $state;
            $decision['decided_by'] = $automatic ? null : $payer->id;
            $decision['decision_source'] = $automatic ? 'deadline' : 'payer';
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
