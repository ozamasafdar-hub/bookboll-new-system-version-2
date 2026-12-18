<?php
namespace App\Services;

use App\Models\{CustomerCreditBankRefund as BankRefund, CustomerBookingCredit as Credit, User, BookbollTreasuryAccount};
use App\Support\{Money, PaymentRefundAccess};
use Illuminate\Support\Facades\{Cache, DB};

/** Converts unused refund credit to its original card. Never reverses a provider twice. */
final class CustomerCreditBankRefunds
{
    public function __construct(private StripeRefundGateway $gateway) {}

    public static function reserved(Credit $credit, bool $native=false): int
    {
        return (int)BankRefund::where('credit_id',$credit->id)->whereNotIn('status',['failed','canceled'])
            ->sum($native?'amount_minor':'backing_minor');
    }

    public static function matches(array $result): ?BankRefund
    {
        $id=$result['id']??null; $key=$result['metadata']['bookboll_refund_key']??null;
        if (!$id && !$key) return null;
        $row=BankRefund::where(fn($q)=>$q->when($id,fn($q)=>$q->where('stripe_refund_id',$id))
            ->when($key,fn($q)=>$q->orWhere('idempotency_key',$key)))->first();
        if ($row) abort_if(($row->stripe_refund_id && $row->stripe_refund_id !== $id)
            || ($key && $row->idempotency_key !== $key),409,'Conflicting card refund references.');
        return $row;
    }

    /** Remove only validated wallet conversions from provider reversal calculations. */
    public function withoutCashouts(array $charge): array
    {
        $rows=[]; $returned=0; $external=0;
        foreach ($charge['refunds']['data']??[] as $result) {
            if ($saved=self::matches($result)) {
                abort_unless($saved->charge_id===($charge['id']??null),409,'Bank refund belongs to another charge.');
                $this->record($saved,$result);
                // A pending card return may already be included in amount_refunded.
                // The wallet has reserved this amount since submission.
                if (in_array($result['status']??'pending',['succeeded','pending','requires_action'],true)) {
                    $returned+=(int)$result['amount'];
                }
            } else {
                $rows[]=$result;
                if (($result['status']??'')==='succeeded') $external+=(int)$result['amount'];
            }
        }
        $total=(int)($charge['amount_refunded']??0);
        // An unexpanded charge cannot distinguish a wallet return from an external refund.
        // Keep the last verified allocation until a complete charge is reconciled.
        if ($total>$returned+$external && !empty($charge['id'])) {
            abort_if(BankRefund::where('charge_id',$charge['id'])->whereNotIn('status',['failed','canceled'])->exists(),
                409,'Refresh the complete refund history before reconciling this payment.');
        }
        $charge['refunds']['data']=$rows;
        $charge['amount_refunded']=max(min($total,$external),$total-$returned);
        return $charge;
    }

    private function authorize(User $actor): void
    {
        abort_unless(PaymentRefundAccess::platform($actor) && !\App\Support\BusinessSupport::session(),403,'Only platform admins can issue bank refunds from Customer Wallets.');
    }

    /** A host and a joiner can have separate credits against the same payment. */
    public static function eligibleSource(Credit $credit): bool
    {
        return empty($credit->metadata['decision_required']) && self::originalPayment($credit);
    }

    public static function originalPayment(Credit $credit): bool
    {
        $payment=$credit->payment;
        return $credit->source_type==='refund_credit' && $payment?->method==='online'
            && $payment->charge_id && empty($payment->financial_context['stripe_account_id'])
            && (int)$credit->user_id>0 && (int)$payment->user_id===(int)$credit->user_id
            && $credit->refund_id && (int)$credit->refund_id===(int)$credit->linkedRefund()?->id
            && $credit->linkedRefund()?->delivery_method==='bookboll_credit'
            && $credit->linkedRefund()->status==='succeeded'
            && ($credit->metadata['funding']??null)!=='credit_transfer'
            && ($credit->native_currency?:$credit->currency)===strtoupper($payment->currency)
            && ($credit->native_amount_minor??$credit->amount_minor)<=Money::toMinor($payment->amount,$payment->currency);
    }

    public function issue(User $actor,int $creditId,int $amount,string $key,string $reason): BankRefund
    {
        $this->authorize($actor);
        abort_unless($actor->hasCapability(\App\Support\Capabilities::REFUND_STRIPE),403);
        $credit=Credit::with('payment.paymentRefund')->findOrFail($creditId);
        $payment=$credit->payment;
        \App\Support\CustomerWalletScope::assertCredit($actor,$credit);
        abort_unless(self::eligibleSource($credit),422,'Only unused refund credit from this customer’s own online payment can return to the original card. Host earnings are credit only.');
        return Cache::lock('stripe-refund:'.$payment->charge_id,120)->block(5,function()use($actor,$credit,$payment,$amount,$key,$reason){
            if($saved=BankRefund::where('idempotency_key',$key)->first()) {
                abort_unless($saved->credit_id===$credit->id && $saved->amount_minor===$amount,409,'This request key belongs to another refund.');
                return $this->refresh($actor,$saved->id);
            }
            $charge=$this->gateway->charge($payment->charge_id,$payment->payment_intent_id);
            $clean=$this->withoutCashouts($charge);
            abort_unless(($charge['id']??null)===$payment->charge_id && ($charge['paid']??false) && ($charge['captured']??false) && empty($charge['disputed'])
                && empty($charge['transfer_group']) && empty($charge['transfer_data']['destination'])
                && strtoupper($charge['currency']??'')===($credit->native_currency?:$credit->currency),409,'The original payment needs review before a bank refund.');
            $legacy=\App\Models\PaymentRefund::where('charge_id',$charge['id'])->where('delivery_method','online')->whereNotIn('status',['failed','canceled'])->get();
            $unknown=collect($clean['refunds']['data']??[])->contains(fn($r)=>!in_array($r['status']??'', ['failed','canceled'],true)
                && !$legacy->contains(fn($saved)=>$saved->stripe_refund_id===($r['id']??null) || $saved->idempotency_key===($r['metadata']['bookboll_refund_key']??null)));
            abort_if($unknown || (int)($clean['amount_refunded']??0)>$legacy->sum('amount_minor'),409,'An external refund needs reconciliation before converting credit.');
            $saved=DB::transaction(function()use($actor,$credit,$amount,$key,$reason,$charge){
                app(FinancialHandoverAccounting::class)->lockPayoutOwner();
                User::whereKey($credit->user_id)->lockForUpdate()->firstOrFail();
                $c=Credit::whereKey($credit->id)->lockForUpdate()->firstOrFail();
                $c->load(['payment'=>fn($q)=>$q->lockForUpdate(),'payment.paymentRefund']);
                abort_unless((int)$c->user_id===(int)$credit->user_id && (int)$c->payment_id===(int)$credit->payment_id
                    && self::eligibleSource($c) && $c->payment->charge_id===$charge['id'],409,'The original payment changed. Refresh this wallet.');
                $entry=collect(app(CustomerBookingCredit::class)->statement(User::findOrFail($c->user_id))['entries'])->firstWhere('id',$c->id);
                abort_unless($entry && $entry['state']==='available' && $amount>0 && $amount<=$entry['remaining_minor'],409,'Only available, unspent credit can be refunded. Refresh this wallet.');
                $pending=BankRefund::where('charge_id',$charge['id'])->whereNotIn('status',['succeeded','failed','canceled'])->sum('amount_minor');
                abort_unless($amount+$pending+(int)($charge['amount_refunded']??0)<=(int)$charge['amount'],409,'The original card payment has insufficient refundable balance.');
                $backing=$amount===$entry['remaining_minor'] ? $entry['remaining_backing_aud_minor']
                    : intdiv($amount*$entry['remaining_backing_aud_minor'],$entry['remaining_minor']);
                abort_unless($backing>0,422,'This refund is too small to allocate its recorded backing.');
                $r=BankRefund::create(['credit_id'=>$c->id,'requested_by'=>$actor->id,'idempotency_key'=>$key,'charge_id'=>$charge['id'],
                    'currency'=>$entry['currency'],'amount_minor'=>$amount,'backing_minor'=>$backing,'status'=>'submitting','reason'=>$reason]);
                $this->post($r,-$backing);
                return $r;
            });
            try {
                $result=$this->gateway->create(array_replace($charge,['refund_amount'=>$amount]),'requested_by_customer',$key,null);
                $this->record($saved,$result);
            } catch(\Throwable $e) {
                BankRefund::whereKey($saved->id)->where('status','submitting')->update(['status'=>'unknown']);
                report($e);
            }
            return $saved->fresh();
        });
    }

    public function refresh(User $actor,int $id): BankRefund
    {
        $this->authorize($actor);
        $refund=BankRefund::findOrFail($id);
        \App\Support\CustomerWalletScope::assertCredit($actor,Credit::findOrFail($refund->credit_id));
        return $this->sync($refund);
    }

    /** Read-only processor polling also recovers missed webhooks and timeouts. */
    public function sync(BankRefund $r): BankRefund
    {
        $charge=$this->gateway->charge($r->charge_id,null);

        foreach($charge['refunds']['data']??[] as $result) {
            if(self::matches($result)?->id!==$r->id)continue;
            $this->record($r,$result);
            // Recover a stale membership adjustment from a prior partial charge
            // snapshot. Rebuild from the full receipt, preserving external losses.
            $payment=$r->credit->payment;
            if (($result['status']??null)==='succeeded' && $payment && MembershipWalletLedger::uses($payment)
                && !empty($payment->processor_adjustment['external_refunded_minor']) && empty($charge['disputed'])) {
                app(MembershipWalletLedger::class)->reconcile($payment,$charge);
            }
        }
        // An uncertain submission keeps credit reserved. Do not retry with a new key.
        return $r->fresh();
    }

    public function record(BankRefund $refund,array $result): void
    {
        abort_unless(($result['charge']??null)===$refund->charge_id && (int)($result['amount']??0)===$refund->amount_minor
            && strtoupper($result['currency']??'')===$refund->currency,409,'Bank refund evidence does not match the reserved credit.');
        $status=$result['status']??'pending';
        abort_unless(in_array($status,['pending','requires_action','succeeded','failed','canceled'],true),409,'Unknown bank refund state.');
        // Stripe can deliver refund.updated alongside charge.refunded. Retry only
        // the local posting, always re-reading the locked row and the posted delta.
        DB::transaction(function()use($refund,$result,$status){
            app(FinancialHandoverAccounting::class)->lockPayoutOwner();
            User::whereKey($refund->credit->user_id)->lockForUpdate()->firstOrFail();
            Credit::whereKey($refund->credit_id)->lockForUpdate()->firstOrFail();
            $r=BankRefund::whereKey($refund->id)->lockForUpdate()->firstOrFail();
            abort_unless(!empty($result['id']) && (!$r->stripe_refund_id || $r->stripe_refund_id===$result['id'])
                && ($result['metadata']['bookboll_refund_key']??$r->idempotency_key)===$r->idempotency_key,
                409,'Conflicting card refund evidence.');
            // A settled return can still bounce. Never regress on stale pending/success events.
            if (in_array($r->status,['failed','canceled'],true) && $r->status!==$status) return;
            if ($r->status==='succeeded' && !in_array($status,['succeeded','failed','canceled'],true)) return;
            foreach(['balance_transaction','failure_balance_transaction'] as $field) {
                $old=$r->processor[$field]??null;$incoming=$result[$field]??null;
                if(is_array($old) && (!is_array($incoming) || ($incoming['id']??null)===($old['id']??null))) {
                    if(is_array($incoming)) abort_unless(($incoming['net']??null)===($old['net']??null),409,'Verified refund settlement changed.');
                    $result[$field]=$old;
                }
            }
            $r->update(['stripe_refund_id'=>$result['id'],'status'=>$status,'processor'=>$result]);
            $target=-$r->backing_minor;
            if(in_array($status,['failed','canceled'],true)) $target=0;
            elseif(is_array($bt=$result['balance_transaction']??null)) {
                abort_unless(strtoupper($bt['currency']??'')==='AUD' && isset($bt['net']) && (int)$bt['net']<0,409,'Refund settlement needs AUD evidence.');
                $target=(int)$bt['net']; // Bookboll bears actual gateway/FX differences.
            }
            if(in_array($status,['failed','canceled'],true) && is_array($out=$result['balance_transaction']??null) && is_array($back=$result['failure_balance_transaction']??null)) {
                abort_unless(strtoupper($out['currency']??'')==='AUD' && strtoupper($back['currency']??'')==='AUD',409,'Failed refund settlement needs AUD evidence.');
                $target=(int)$out['net']+(int)$back['net'];
            }
            $this->post($r,$target);
        }, 3);
    }

    /** A bank payout may include this refund. Its entire cash movement belongs to Bookboll. */
    public function bankMovement(BookbollTreasuryAccount $account,int $deposit,array $item): ?int
    {
        $r=BankRefund::where('stripe_refund_id',$item['source']??'')->lockForUpdate()->first();
        if(!$r)return null;
        abort_unless(($item['currency']??'')==='aud' && isset($item['amount'],$item['fee'],$item['net'])
            && $item['amount']-$item['fee']===$item['net'],409,'Credit bank-refund payout evidence is invalid.');
        $result=$r->processor; $field=$item['amount']<0?'balance_transaction':'failure_balance_transaction';
        $known=$result[$field]??null;$known=is_array($known)?($known['id']??null):$known;
        abort_unless($known && $known===($item['id']??null),409,'Verify the original bank-refund transaction before matching this payout.');
        $result[$field]=$item;$this->record($r,$result);
        $key='wise-credit-bank:'.$item['id'];
        $old=$account->entries()->where('event_key',$key)->first();
        abort_if($old && (int)$old->wise_deposit_id!==$deposit,409,'This bank refund already belongs to another payout.');
        $account->entries()->firstOrCreate(['event_key'=>$key],['type'=>'wise_credit_bank_refund','wise_deposit_id'=>$deposit,
            'payment_id'=>$r->credit->payment_id,'amount_minor'=>$item['net'],'description'=>'Bank refund settlement evidence',
            'metadata'=>['credit_bank_refund_id'=>$r->id,'stripe_transaction'=>$item['id']]]);
        return (int)$item['net'];
    }

    public function reserveDelivery(BankRefund $refund): void
    {
        abort_unless(DB::transactionLevel() && $refund->status==='submitting',409);
        $this->post($refund,-$refund->backing_minor);
    }

    /** A rejected retry created no Stripe object. Keep its local audit trail,
     * return the reserve, and never treat an ambiguous timeout as a rejection. */
    public function rejectRetry(BankRefund $attempt, array $charge): bool
    {
        if ($attempt->stripe_refund_id || ($charge['id']??null)!==$attempt->charge_id
            || !empty($charge['refunds']['has_more']) || !isset($charge['refunds']['data'])) return false;
        $prior=$attempt->credit->bankRefunds()->where('status','failed')->whereNotNull('stripe_refund_id')->latest('id')->first();
        if (!$prior) return false;
        $history=collect($charge['refunds']['data']);
        if ($history->contains(fn($r)=>($r['metadata']['bookboll_refund_key']??null)===$attempt->idempotency_key)
            || ($history->firstWhere('id',$prior->stripe_refund_id)['status']??null)!=='failed') return false;
        return DB::transaction(function () use ($attempt,$prior) {
            app(FinancialHandoverAccounting::class)->lockPayoutOwner();
            $row=BankRefund::whereKey($attempt->id)->lockForUpdate()->firstOrFail();
            if ($row->stripe_refund_id || !in_array($row->status,['unknown','submitting'],true)) return false;
            $row->update(['status'=>'failed','processor'=>['rejected_before_creation'=>true,
                'previous_failed_refund'=>$prior->stripe_refund_id]]);
            $this->post($row,0);
            return true;
        },3);
    }

    private function post(BankRefund $r,int $target): void
    {
        $a=BookbollTreasuryAccount::firstOrCreate(['mode'=>'recorded'],['currency'=>'AUD']);
        $rows=$a->entries()->where('type','customer_credit_bank_refund')->where('metadata->credit_bank_refund_id',$r->id);
        $delta=$target-(int)(clone $rows)->sum('amount_minor');
        if(!$delta)return;
        $a->entries()->create(['event_key'=>'credit-bank-refund:'.$r->id.':'.((clone $rows)->count()+1),
            'payment_id'=>$r->credit->payment_id,'type'=>'customer_credit_bank_refund','amount_minor'=>$delta,
            'description'=>$target===0?'Bank refund failed · reserve restored':'Customer credit refunded to original payment method',
            'metadata'=>['credit_bank_refund_id'=>$r->id,'credit_id'=>$r->credit_id,'currency'=>$r->currency,'native_minor'=>$r->amount_minor,'status'=>$r->status]]);
    }
}
