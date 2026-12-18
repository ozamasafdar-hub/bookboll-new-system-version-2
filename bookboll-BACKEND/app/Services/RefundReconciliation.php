<?php

namespace App\Services;

use App\Models\{BusinessWalletDebt, CustomerBookingCredit as Credit, CustomerCreditBankRefund as BankRefund, Payment, PaymentRefund, User};
use App\Support\{AccessScope, BusinessSupport, Capabilities, PaymentRefundAccess};
use DomainException;
use Illuminate\Support\Facades\{Cache, DB};

final class RefundReconciliation
{
    public function __construct(
        private PaymentReportService $reports,
        private PaymentRefundService $refunds,
        private CustomerCreditBankRefunds $returns,
        private StripeRefundGateway $stripe
    ) {}

    public static function allowed(User $actor): bool
    {
        return PaymentRefundAccess::platform($actor) && !BusinessSupport::session()
            && $actor->hasCapability(Capabilities::VIEW_PAYMENTS)
            && $actor->hasCapability(Capabilities::VIEW_CUSTOMER_WALLETS);
    }

    public function inspect(User $actor, int $id, bool $check): array
    {
        abort_unless(self::allowed($actor), 403);
        $canCheck = $actor->hasCapability(Capabilities::REFUND_STRIPE);
        abort_if($check && !$canCheck, 403);
        $source = $this->reports->authorizedQuery($actor)->findOrFail($id);
        abort_unless($source->method === 'online' && $source->charge_id, 422, 'Open the original online payment.');
        $charge = $source->charge_id;
        $payments = $this->refunds->chargePayments($source, ['id'=>$charge]);
        $ids = $payments->modelKeys();
        $visible = $this->reports->authorizedQuery($actor)->whereIn('id',$ids)->pluck('id')->all();
        abort_if(array_diff($ids,$visible), 403, 'This checkout includes payments outside your scope.');
        $currency = strtoupper($source->currency);
        [$amount] = $this->refunds->chargeTotals($payments, $currency);

        if ($check) {
            Cache::lock('stripe-refund:'.$charge, 120)->block(5, function () use ($source,$charge,$payments,$currency,$amount,$actor) {
                $issue = null;
                try {
                    $this->recheck($source, $payments, $currency, $amount);
                } catch (DomainException $e) {
                    $issue = $e->getMessage();
                } catch (\Stripe\Exception\ApiErrorException $e) {
                    $issue = 'Stripe could not verify this charge. Check again later.';
                }
                DB::table('refund_rechecks')->insert([
                    'charge_id'=>$charge, 'actor_id'=>$actor->id, 'checked_at'=>now(),
                    'fingerprint'=>$this->fingerprint($charge), 'issue'=>$issue,
                ]);
            });
        }

        $latest = DB::table('refund_rechecks')->where('charge_id',$charge)->latest('id')->first();
        $success = DB::table('refund_rechecks')->where('charge_id',$charge)->whereNull('issue')->latest('id')->first();
        $issues = [];
        if ($latest?->issue) $issues[] = $latest->issue;
        $cards = $this->requests($charge);
        $current = $latest && $latest->fingerprint === $this->fingerprint($charge, $cards);
        $rows = [];
        $push = function ($at, $title, $minor, $aud, $note = null) use (&$rows) {
            $rows[] = ['time'=>$at?->toIso8601String(), 'title'=>$title, 'minor'=>$minor, 'aud'=>$aud, 'note'=>$note];
        };
        $gross = $payments->sum(fn($p)=>$p->processing_cost['settlement_payment_minor'] ?? 0);
        $push($source->paid_at ?: $source->created_at, 'Online payment', $amount, $gross ?: null);
        $credits = Credit::with(['uses','payment.paymentRefund'])->whereIn('payment_id',$ids)->orderBy('id')->get();
        $uses = $credits->flatMap->uses;
        $useIds = $this->reports->authorizedQuery($actor)->whereIn('id',$uses->pluck('payment_id'))->pluck('id');
        foreach ($credits as $credit) {
            $host = $credit->source_type === 'event_earnings';
            $decision = RefundDecisions::state($credit);
            $push($credit->created_at, $host ? 'Host earnings' : ($decision ? 'Customer refund reserved' : 'Customer credit issued'),
                $credit->native_amount_minor ?? $credit->amount_minor, $credit->amount_minor,
                $host ? 'Credit only' : null);
            $record = $credit->payment?->paymentRefund?->credit_context['decision']??[];
            if ($decision && ($when=$record['decided_at']??null)) {
                $push(\Illuminate\Support\Carbon::parse($when),$record['state']==='credit_accepted'?'Customer accepted credit':'Customer chose original card',null,null);
                if ($accepted=$record['recovered'][$credit->id]['at']??null) {
                    $push(\Illuminate\Support\Carbon::parse($accepted),'Customer accepted credit after failed card return',null,null);
                }
            }
            if ($credit->blocked_at) $issues[] = 'Credit on hold. '.($credit->blocked_reason ?: 'Review the customer wallet.');
            if ($credit->revoked_at) $push($credit->revoked_at,'Credit revoked',null,null);
            foreach ($credit->uses as $use) {
                if ($use->state === 'returned' && !$use->settlement_minor) continue;
                $note = $useIds->contains($use->payment_id) ? 'Payment #'.$use->payment_id : null;
                $value = $use->native_amount_minor ?? $use->amount_minor;
                $label = match ($use->state) {
                    'reserved'=>'Held for checkout', 'refund_pending'=>'Credit return pending', default=>'Credit used',
                };
                $push($use->created_at,$label,$value,$use->amount_minor,$note);
                if ($use->state === 'returned') $push($use->updated_at,'Credit restored',$value,$use->amount_minor,$note);
            }
        }
        $refunds = PaymentRefund::where('charge_id',$charge)->get();
        foreach ($refunds as $refund) {
            if ($refund->feePayer()) $push($refund->created_at,'Fees paid by '.($refund->feePayer()==='provider'?'provider':'Bookboll'),
                null,$refund->credit_context['original_processing_minor'] ?? null, 'Processing fees');
        }
        $debt = BusinessWalletDebt::where('type','credit_refund_advance')->whereNull('voided_at')
            ->where(fn($q)=>$q->whereIn('conversion->payment_id',$ids)
                ->when(AccessScope::isGlobal($actor),fn($q)=>$q->orWhereIn('conversion->credit_use_id',$uses->pluck('id'))))
            ->get(['amount_minor','conversion'])->sum(fn($d)=>max(0,$d->amount_minor-(int)($d->conversion['collected_minor'] ?? 0)));

        $delivered = DB::table('refund_deliveries')->where('charge_id',$charge)->pluck('refund_id')->filter();
        $postings = \App\Models\BookbollTreasuryEntry::whereIn('payment_id',$ids)
            ->where('type','customer_credit_bank_refund')->get(['amount_minor','metadata'])
            ->groupBy(fn($entry)=>$entry->metadata['credit_bank_refund_id'] ?? 0);
        $missing = $pending = $returned = $failed = 0;
        $seen = [];
        foreach ($cards as $card) {
            $ref = $card->stripe_refund_id;
            if ($ref && isset($seen[$ref])) $issues[] = 'Duplicate Stripe refund ID.';
            if ($ref) $seen[$ref] = true;
            if (!$ref || !$delivered->containsStrict($ref)) $missing++;
            if ($card->status === 'succeeded') {
                $returned += $card->amount_minor;
                $label = 'Returned to card';
            } elseif (in_array($card->status,['failed','canceled'],true)) {
                $failed++;
                $label = 'Card refund '.$card->status;
            } else {
                $pending++;
                $label = 'Card refund pending';
            }
            $net = $card->processor['balance_transaction']['net'] ?? null;
            $difference = 0;
            if ($card instanceof BankRefund && $card->status === 'succeeded') {
                if ($net === null) $issues[] = 'Card refunded. Waiting for AUD settlement evidence.';
                elseif ($postings->get($card->id,collect())->sum('amount_minor') !== $net) {
                    $issues[] = 'Card refund and Bookboll ledger differ. Check Stripe to reconcile.';
                }
                if ($net !== null) $difference = abs($net)-$card->backing_minor;
            }
            $push($card->created_at,$label,$card->amount_minor,$net === null ? null : abs($net));
            if ($difference) $push($card->created_at,'Settlement difference',null,$difference);
        }
        $missingUpdate = $missing > 0 && !$current;
        $status = $pending ? 'Card refund pending' : ($returned ? ($returned === $amount ? 'Card refunded' : 'Partially refunded to card')
            : ($failed ? 'Card refund unsuccessful' : 'No card returns'));
        return [
            'currency'=>$currency, 'card_status'=>$status, 'returned_minor'=>$returned, 'provider_owed_minor'=>$debt,
            'missing_deliveries'=>$missing, 'issues'=>array_values(array_unique($issues)), 'can_check'=>$canCheck,
            'missing_update'=>$missingUpdate, 'last_checked_at'=>$latest ? \Illuminate\Support\Carbon::parse($latest->checked_at)->toIso8601String() : null,
            'verified'=>$current && !$issues && !$pending, 'pending'=>$pending>0,
            'last_verified_at'=>$success ? \Illuminate\Support\Carbon::parse($success->checked_at)->toIso8601String() : null,
            'timeline'=>collect($rows)->sortBy('time')->values()->all(),
        ];
    }

    private function requests(string $charge): array
    {
        return [
            ...BankRefund::where('charge_id',$charge)->with('credit.payment.paymentRefund')->orderBy('id')->get()
                ->reject(fn($r)=>$r->status==='failed' && !$r->stripe_refund_id && !empty($r->processor['rejected_before_creation'])),
            ...PaymentRefund::where('charge_id',$charge)->where('delivery_method','online')->orderBy('id')->get(),
        ];
    }

    private function fingerprint(string $charge, ?array $cards = null): string
    {
        return hash('sha256', json_encode(array_map(fn($r)=>[$r::class,$r->id,$r->stripe_refund_id,$r->amount_minor,$r->currency,$r->status], $cards ?? $this->requests($charge))));
    }

    private function recheck(Payment $source, $payments, string $currency, int $amount): void
    {
        $charge = $source->charge_id;
        $account = $source->financial_context['stripe_account_id'] ?? null;
        $ids = $payments->modelKeys();
        if (!$source->user_id || $payments->contains(fn($p)=>$p->user_id != $source->user_id
            || ($p->charge_id && $p->charge_id !== $charge)
            || ($p->payment_intent_id && $p->payment_intent_id !== $source->payment_intent_id)
            || ($p->financial_context['stripe_account_id'] ?? null) !== $account)) {
            throw new DomainException('This charge has inconsistent payment ownership.');
        }
        $requests = $this->requests($charge);
        foreach ($requests as $r) {
            if ($r instanceof BankRefund) {
                if (!$r->credit || !CustomerCreditBankRefunds::originalPayment($r->credit)
                    || (!empty($r->credit->metadata['decision_required']) && !RefundCardDelivery::authorized($r->credit))
                    || !in_array($r->credit->payment_id,$ids) || $r->credit->user_id != $source->user_id) {
                    throw new DomainException('This return cannot be tied to the original payer.');
                }
            } elseif (!$r->payment_ids || array_diff($r->payment_ids,$ids) || $r->stripe_account_id !== $account) {
                throw new DomainException('The original refund includes unrelated payments.');
            }
        }

        $evidence = $this->stripe->charge($charge,$source->payment_intent_id,$account);
        $matches = RefundEvidence::matchAll($evidence,$charge,$source->payment_intent_id,$currency,$amount,$requests);
        $settlements = [];
        foreach ($matches as $index=>$item) {
            $r = $requests[$index];
            if ($r instanceof BankRefund && $item['status'] === 'succeeded') {
                $bt = $item['balance_transaction'] ?? null;
                if (!is_array($bt) || strtoupper($bt['currency'] ?? '') !== 'AUD' || ($bt['net'] ?? 0) >= 0
                    || ($bt['source'] ?? null) !== $item['id'] || empty($bt['id']) || isset($settlements[$bt['id']])) {
                    throw new DomainException('A refund is missing verified AUD settlement.');
                }
                $settlements[$bt['id']] = true;
                $old = $r->processor['balance_transaction'] ?? null;
                if (is_array($old) && (($old['id'] ?? null) !== $bt['id'] || ($old['net'] ?? null) !== $bt['net'])) {
                    throw new DomainException('The verified settlement changed. Review this return before posting.');
                }
            }
        }
        // Only apply existing requests. Neither path calls the gateway's create method.
        foreach ($matches as $index=>$item) {
            $r = $requests[$index];
            if ($r instanceof BankRefund) {
                $this->returns->record($r,$item);
            } else {
                $this->refunds->sync($r,$evidence);
            }
            if ($r->fresh()->status !== $item['status']) throw new DomainException('A newer refund update needs review.');
        }
    }
}
