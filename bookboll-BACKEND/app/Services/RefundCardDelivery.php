<?php

namespace App\Services;

use App\Models\{CustomerBookingCredit as Credit, CustomerCreditBankRefund as ReturnToCard, PaymentRefund, User};
use Illuminate\Support\Facades\{Cache, DB};
use Illuminate\Support\Str;

/** Each receipt has its own backed amount. A delivery never reverses the sale again. */
final class RefundCardDelivery
{
    public const DEADLINE_REASON = 'Automatic card refund after choice deadline';

    public function __construct(private StripeRefundGateway $gateway, private CustomerCreditBankRefunds $bank) {}

    public static function status(Credit $credit): string
    {
        if (!empty($credit->metadata['accepted_after_failure'])) return 'credit_accepted';
        $last=$credit->bankRefunds->sortByDesc('id')->first();
        if (!$last) return 'card_requested';
        return match ($last->status) {
            'succeeded'=>'card_returned',
            'failed','canceled'=>'card_failed',
            'requires_action'=>'needs_review',
            default=>!$last->stripe_refund_id && $last->created_at->lte(now()->subHours(23))
                ? 'needs_review' : 'card_processing',
        };
    }

    public static function summary(PaymentRefund $refund): string
    {
        $states=Credit::where('refund_id',$refund->id)->with('bankRefunds')->get()->map(self::status(...))->unique();
        if ($states->isEmpty() || $states->contains('needs_review')) return 'needs_review';
        if ($states->contains('card_failed')) return 'card_failed';
        if ($states->count()===2 && $states->contains('credit_accepted') && $states->contains('card_returned')) return 'card_and_credit';
        return $states->count()===1 ? $states->first() : 'card_processing';
    }

    public static function authorized(Credit $credit): bool
    {
        $payment = $credit->payment;
        $refund = $credit->linkedRefund();
        $decision = $refund?->credit_context['decision'] ?? [];
        $row = collect($refund?->credit_context['rows'] ?? [])->firstWhere('payment_id', $credit->payment_id);
        return ($decision['state']??null) === 'card_requested' && !empty($credit->metadata['decision_required'])
            && CustomerCreditBankRefunds::originalPayment($credit)
            && $refund->charge_id === $payment->charge_id && !$refund->stripe_account_id
            && ($credit->portion || $payment->status === 'refunded') && $credit->currency === 'AUD'
            && ($decision['payer_id'] ?? null) == $credit->user_id && (
                ($decision['decided_by'] ?? null) == $credit->user_id
                || (($decision['decision_source'] ?? null) === 'deadline' && !isset($decision['decided_by'])
                    && RefundDecisions::expired($decision) && $refund->requested_by > 0
                    && strtotime($decision['decided_at'] ?? '') >= $decision['auto_card_at'])
            )
            && $decision['currency'] === $credit->native_currency && $decision['amount_minor'] === (int)$refund->amount_minor
            && $credit->amount_minor > 0 && $credit->native_amount_minor > 0
            && $credit->amount_minor === ($row['aud_minor'] ?? null)
            && $credit->native_amount_minor === ($row['native_minor'] ?? null);
    }

    public function run(): void
    {
        if (!config('refund_decisions.deliver_cards')) return;
        app(RefundDecisions::class)->queueExpired();
        // The decision is the durable queue. Failed returns require an explicit retry.
        Credit::where('metadata->decision_required', true)
            ->whereHas('refund', fn($q) => $q->where('credit_context->decision->state','card_requested'))
            ->where(fn($q) => $q->doesntHave('bankRefunds')->orWhereHas('bankRefunds',
                fn($q) => $q->whereNull('stripe_refund_id')->whereIn('status',['submitting','unknown'])))
            ->orderBy('updated_at')->orderBy('id')->limit(50)->get()->each(function ($credit) {
                try {
                    $this->deliver($credit->id);
                } catch (\Throwable $e) {
                    $credit->touch();
                    report($e);
                }
            });

        // A refund can fail after an initial success. Catch missed failure webhooks
        // with a bounded, rotating check of recent returns.
        ReturnToCard::where('status','succeeded')->where('created_at','>=',now()->subDays(30))
            ->where('updated_at','<',now()->subHours(6))->whereHas('credit',
                fn($q)=>$q->where('metadata->decision_required',true))
            ->oldest('updated_at')->limit(10)->get()->each(function ($row) {
                try { $this->bank->sync($row); }
                catch (\Throwable $e) { report($e); }
                finally { $row->touch(); }
            });
    }

    public function deliver(int $creditId, ?ReturnToCard $retry = null, bool $acceptCredit = false): ReturnToCard
    {
        abort_unless(config('refund_decisions.deliver_cards'),409,'Automatic card refunds are paused.');
        $credit = Credit::with('payment.paymentRefund')->findOrFail($creditId);
        abort_unless(self::authorized($credit),409,'The original card request needs review.');
        $payment = $credit->payment;
        return Cache::lock('stripe-refund:'.$payment->charge_id,120)->block(5,function () use ($payment,$credit,$retry,$acceptCredit) {
            $charge = $this->gateway->charge($payment->charge_id,$payment->payment_intent_id);
            abort_unless(($charge['id']??null)===$payment->charge_id && ($charge['paid']??false) && ($charge['captured']??false)
                && (!$payment->payment_intent_id || $payment->payment_intent_id===($charge['payment_intent']??null))
                && empty($charge['disputed']) && empty($charge['transfer_group']) && empty($charge['transfer_data']['destination'])
                && empty($charge['application_fee']) && strtoupper($charge['currency']??'')===$credit->native_currency
                && (!config('preview.enabled') || ($charge['livemode']??null)===false),
                409,'The captured payment needs review.');
            // Check for an accepted request before any replay, including after a lost response.
            $clean = $this->bank->withoutCashouts($charge);
            $attempt = DB::transaction(function () use ($charge,$clean,$credit,$retry,$acceptCredit) {
                app(FinancialHandoverAccounting::class)->lockPayoutOwner();
                User::whereKey($credit->user_id)->lockForUpdate()->firstOrFail();
                $refund = PaymentRefund::whereKey($credit->refund_id)->lockForUpdate()->firstOrFail();
                $lots = Credit::where('refund_id',$refund->id)->orderBy('id')->lockForUpdate()->get();
                $c = $lots->find($credit->id);
                abort_unless($c && $c->user_id==$credit->user_id && $c->payment_id==$credit->payment_id
                    && $refund->charge_id===$charge['id'] && self::authorized($c)
                    && $lots->sum('amount_minor')===$refund->credit_context['decision']['backing_minor']
                    && $lots->sum('native_amount_minor')===(int)$refund->amount_minor
                    && $lots->pluck('payment_id')->sort()->values()->all()===collect($refund->payment_ids)->sort()->values()->all()
                    && !$c->blocked_at && !$c->revoked_at && !$c->uses()->exists()
                    && empty($c->payment->processor_adjustment['loss_minor']) && empty($c->payment->processor_adjustment['dispute_id']),
                    409,'This refund is on hold for review.');
                $expired = ($refund->credit_context['decision']['decision_source'] ?? null) === 'deadline';
                $last = $c->bankRefunds()->latest('id')->lockForUpdate()->first();
                if (RefundDecisions::state($c)==='credit_accepted') {
                    abort_unless($acceptCredit && $last && $retry?->is($last),409,'Already accepted as credit.');
                    return $last;
                }
                $validRequester = $last && ($last->requested_by == $c->user_id ||
                    ($expired && $last->reason === self::DEADLINE_REASON && $last->requested_by == $refund->requested_by));
                if ($retry) {
                    $ref=$retry->stripe_refund_id ?: ($retry->processor['previous_failed_refund']??null);
                    $prior = collect($charge['refunds']['data'])->firstWhere('id',$ref);
                    abort_unless($ref && $last && $retry->is($last) && in_array($last->status,['failed','canceled'],true)
                        && $prior && $prior['status']===$last->status && $validRequester
                        && ($acceptCredit || ($last->status==='canceled' && $c->bankRefunds()->count()<3)),
                        409,'Refresh your wallet to see the latest refund status.');
                } elseif ($last) {
                    if ($last->stripe_refund_id || !in_array($last->status,['submitting','unknown'],true)) return $last;
                    // Outside Stripe's guaranteed key retention window we only reconcile.
                    abort_unless($last->created_at->gt(now()->subHours(23)) && $last->amount_minor===$c->native_amount_minor
                        && $last->charge_id===$charge['id'] && $last->backing_minor===$c->amount_minor
                        && $validRequester,409,'Verify this submission in Stripe before retrying.');
                }
                $known = PaymentRefund::where('charge_id',$charge['id'])->where('delivery_method','online')
                    ->whereNotIn('status',['failed','canceled'])->get();
                foreach ($clean['refunds']['data'] as $item) {
                    if (in_array($item['status']??'', ['failed','canceled'],true)) continue;
                    abort_unless(!empty($item['id']) && $known->contains('stripe_refund_id',$item['id']),
                        409,'An external refund needs reconciliation.');
                }
                $other = ReturnToCard::where('charge_id',$charge['id'])->whereNotIn('status',['failed','canceled'])
                    ->when($last,fn($q)=>$q->where('id','!=',$last->id))->get();
                abort_if($other->contains('credit_id',$c->id)
                    || ($clean['amount_refunded']??0)>$known->sum('amount_minor')
                    || $other->sum('amount_minor')+$known->sum('amount_minor')+$c->native_amount_minor>$charge['amount']
                    || $charge['amount_refunded']+$c->native_amount_minor>$charge['amount'],
                    409,'There is insufficient refundable card balance.');
                if ($acceptCredit) {
                    abort_unless($retry && $last && $c->bankRefunds()->where('stripe_refund_id',$ref)->where('status',$last->status)->exists()
                        && !$c->bankRefunds()->whereNotIn('status',['failed','canceled'])->exists(),409,'Verify the card refund first.');
                    $context=$refund->credit_context;
                    $when=now()->toIso8601String();
                    $context['decision']['recovered'][$c->id]=['attempt'=>$last->id,'accepted_by'=>$c->user_id,'at'=>$when];
                    $refund->update(['credit_context'=>$context]);
                    $c->update(['available_at'=>now(),'metadata'=>array_replace($c->metadata,[
                        'title'=>'Bookboll credit accepted after card return failed','accepted_after_failure'=>true,
                        'consented_by'=>$c->user_id,'consented_at'=>$when,
                    ])]);
                    return $last;
                }
                if ($last && !$retry) return $last;
                // Preserve the original refund initiator on a timeout. Retries are payer actions.
                $automatic = $expired && !$retry;
                $row = ReturnToCard::create(['credit_id'=>$c->id,'requested_by'=>$automatic ? $refund->requested_by : $c->user_id,
                    'idempotency_key'=>'wallet-return-'.Str::uuid(),'charge_id'=>$charge['id'],
                    'currency'=>$c->native_currency,'amount_minor'=>$c->native_amount_minor,'backing_minor'=>$c->amount_minor,
                    'status'=>'submitting','reason'=>$automatic ? self::DEADLINE_REASON : 'Original card chosen by payer']);
                $this->bank->reserveDelivery($row);
                return $row;
            },3);

            if (!$attempt->stripe_refund_id && in_array($attempt->status,['submitting','unknown'],true)) {
                try {
                    $charge['refund_amount']=$attempt->amount_minor;
                    $result=$this->gateway->create($charge,$attempt->reason === self::DEADLINE_REASON ? '' : 'requested_by_customer',$attempt->idempotency_key,null);
                    $this->bank->record($attempt,$result);
                } catch (\Throwable $e) {
                    ReturnToCard::whereKey($attempt->id)->where('status','submitting')->update(['status'=>'unknown']);
                    if ($e instanceof \Stripe\Exception\InvalidRequestException && $e->getHttpStatus()===400
                        && str_starts_with($e->getMessage(),'A previous attempt to refund charge ')
                        && $this->bank->rejectRetry($attempt,$this->gateway->charge($attempt->charge_id,null))) {
                        return $attempt->fresh();
                    }
                    report($e);
                }
            }
            return $attempt->fresh();
        });
    }
}
