<?php
namespace App\Services;

use App\Models\{Payment,PaymentRefund,Business,BusinessWallet,BookbollTreasuryAccount};
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/** Actual processor movements supply FX/cost evidence, never the provider/platform ownership rule. */
class StripeReversalMovements
{
    public static function awaitingDisputeReturn(array $dispute): bool
    {
        $bts=collect($dispute['balance_transactions'] ?? []);
        return ($dispute['status'] ?? '') === 'won' && $bts->contains(fn($b)=>(int)($b['amount']??0)<0)
            && !$bts->contains(fn($b)=>(int)($b['amount']??0)>0);
    }

    public function reconcile(array $charge, ?array $dispute = null): void
    {
        $charge=app(CustomerCreditBankRefunds::class)->withoutCashouts($charge);
        abort_if(config('preview.workspace') && ($charge['livemode'] ?? false),409,'Live reversal evidence is not accepted.');
        $payments=Payment::where('charge_id',$charge['id'])->where('method','online')
            ->whereIn('type',['full','remaining','deposit','commission'])->orderBy('id')->get();
        if ($payments->isEmpty()) return;
        // Older confirmed fee snapshots may predate per-receipt settlement
        // allocations. Refresh them from the expanded original charge before
        // calculating a reversal; a refund's FX rate cannot supply that basis.
        if ($payments->contains(fn($p)=>StripeProcessingFees::eligible($p)
            && !isset($p->processing_cost['settlement_payment_minor'],$p->processing_cost['settlement_bookboll_fee_minor']))
            && is_array($charge['balance_transaction']??null)) {
            app(StripeProcessingFees::class)->record($charge);
        }
        $internal=PaymentRefund::where('charge_id',$charge['id'])->whereNotIn('status',['failed','canceled'])->get()
            ->reject(fn($r)=>$r->delivery_method==='bookboll_credit');
        foreach ($charge['refunds']['data'] ?? [] as $refund) {
            abort_unless(($refund['charge'] ?? $charge['id'])===$charge['id']
                && strtoupper($refund['currency']??$charge['currency'])===strtoupper($charge['currency'])
                && (int)($refund['amount']??0)>0,409,'Refund does not match its charge.');
            $saved=$internal->first(fn($r)=>$r->stripe_refund_id===($refund['id']??null)
                || $r->idempotency_key===($refund['metadata']['bookboll_refund_key']??null));
            $ids=$saved ? $saved->payment_ids : $payments->whereNotIn('id',$internal->flatMap(fn($r)=>$r->payment_ids)->all())->modelKeys();
            foreach (['balance_transaction'=>-1,'failure_balance_transaction'=>1] as $field=>$sign) {
                if (empty($refund[$field])) continue;
                $this->remember($charge['id'],$refund['id'],'refund',$sign*(int)$refund['amount'],$ids,$refund[$field]);
            }
        }
        if ($dispute) {
            foreach ($dispute['balance_transactions'] ?? [] as $bt) {
                $this->remember($charge['id'],$dispute['id'],'dispute',((int)$bt['amount']<=>0)*(int)$dispute['amount'],
                    $payments->modelKeys(),$bt);
            }
        }
        $this->post($charge['id']);
    }

    private function remember(string $charge, string $source, string $kind, int $original, array $ids, $bt): void
    {
        $id=is_array($bt)?($bt['id']??null):$bt;
        abort_unless(is_string($id) && str_starts_with($id,'txn_') && $ids,409,'Reversal needs linked payment evidence.');
        $old=DB::table('stripe_reversal_movements')->where('id',$id)->first();
        abort_if($old && ($old->charge_id!==$charge || $old->source_id!==$source || (int)$old->original_minor!==$original),409,'Reversal identity changed.');
        if (!$old) DB::table('stripe_reversal_movements')->insert([
            'id'=>$id,'charge_id'=>$charge,'source_id'=>$source,'kind'=>$kind,'original_minor'=>$original,
            'payment_ids'=>json_encode(array_values($ids)),'created_at'=>now(),'updated_at'=>now()]);
        if(is_array($bt)) $this->confirm($id,$bt);
    }

    /** A complete payout item may finish evidence previously known only by transaction ID. */
    public function confirm(string $id,array $bt): void
    {
        $movement=DB::table('stripe_reversal_movements')->where('id',$id)->first();
        abort_unless($movement && ($bt['id']??null)===$id && isset($bt['currency'],$bt['amount'],$bt['fee'],$bt['net'])
            && (int)$bt['amount']-(int)$bt['fee']===(int)$bt['net']
            && (!isset($bt['source']) || $bt['source']===$movement->source_id),409,'Reversal balance evidence does not reconcile.');
        $payments=Payment::whereIn('id',json_decode($movement->payment_ids,true))->orderBy('id')->get();
        $currency=strtoupper($bt['currency']);
        abort_unless($payments->isNotEmpty() && $payments->every(fn($p)=>($p->processing_cost['status']??'')==='confirmed'
            && isset($p->processing_cost['settlement_payment_minor'],$p->processing_cost['settlement_bookboll_fee_minor'])
            && ($p->processing_cost['settlement_currency']??'')===$currency
            && in_array($p->processing_cost['payer']??'', ['provider','bookboll'],true)),409,'Reversal settlement is not confirmed.');
        $total=$payments->sum(fn($p)=>Money::toMinor($p->amount,$p->currency));
        $prior=DB::table('stripe_reversal_movements')->where('charge_id',$movement->charge_id)
            ->where('sequence','<',$movement->sequence)->whereNotNull('allocations')->orderBy('sequence')->get();
        $cursor=0;$allocations=[];
        foreach($payments as $p) {
            $amount=Money::toMinor($p->amount,$p->currency);$c=$p->processing_cost;
            $actual=intdiv(($cursor+$amount)*(int)$bt['amount'],$total)-intdiv($cursor*(int)$bt['amount'],$total);
            $fee=intdiv(($cursor+$amount)*(int)$bt['fee'],$total)-intdiv($cursor*(int)$bt['fee'],$total);
            $original=intdiv(($cursor+$amount)*(int)$movement->original_minor,$total)-intdiv($cursor*(int)$movement->original_minor,$total);
            $before=(int)$prior->sum(fn($m)=>json_decode($m->allocations,true)[$p->id]['original_minor']??0);
            $clamp=fn($value)=>max(-$amount,min(0,$value));
            $fraction=fn($value,$basis)=>(int)round($basis*$clamp($value)/max(1,$amount));
            $principal=$fraction($before+$original,(int)$c['settlement_payment_minor'])-$fraction($before,(int)$c['settlement_payment_minor']);
            $owned=($p->financial_context['operator']??'')==='bookboll';
            $company=$owned?$principal:$fraction($before+$original,(int)$c['settlement_bookboll_fee_minor'])-$fraction($before,(int)$c['settlement_bookboll_fee_minor']);
            if (!$owned) {
                $providerBasis=(int)$c['settlement_payment_minor']-(int)$c['settlement_bookboll_fee_minor'];
                $principal=$company+$fraction($before+$original,$providerBasis)-$fraction($before,$providerBasis);
            }
            $fx=$actual-$principal;
            // Dispute fees already have their own ledger; refund fees share the original fee payer.
            $extra=$fx-($movement->kind==='refund'?$fee:0);
            $allocations[$p->id]=['original_minor'=>$original, 'principal_company_minor'=>$company, 'processor_fee_minor'=>$fee, 'company_minor'=>$company+($c['payer']==='bookboll'?$fx-$fee:0),
                'provider_minor'=>$principal-$company+($c['payer']==='provider'?$fx-$fee:0),
                'fx_minor'=>$extra,'payer'=>$c['payer']];
            $cursor+=$amount;
        }
        abort_unless(array_sum(array_column($allocations,'company_minor'))+array_sum(array_column($allocations,'provider_minor'))===(int)$bt['net'],409,'Reversal ownership does not balance.');
        if ($movement->amount_minor!==null) {
            abort_unless((int)$movement->amount_minor===(int)$bt['amount'] && (int)$movement->fee_minor===(int)$bt['fee']
                && $movement->currency===$currency,409,'Verified processor movement changed.');
        }
        DB::table('stripe_reversal_movements')->where('id',$id)->update(['currency'=>$currency,'amount_minor'=>$bt['amount'],
            'fee_minor'=>$bt['fee'],'net_minor'=>$bt['net'],'allocations'=>json_encode($allocations),'updated_at'=>now()]);
    }

    public function post(string $charge): void
    {
        $movements=DB::table('stripe_reversal_movements')->where('charge_id',$charge)->whereNotNull('allocations')->orderBy('sequence')->get();
        foreach($movements as $movement) $this->confirm($movement->id,['id'=>$movement->id,'source'=>$movement->source_id,
            'currency'=>$movement->currency,'amount'=>$movement->amount_minor,'fee'=>$movement->fee_minor,'net'=>$movement->net_minor]);
        $movements=DB::table('stripe_reversal_movements')->where('charge_id',$charge)->whereNotNull('allocations')->orderBy('sequence')->get();
        if($movements->isEmpty()) return;
        $account=app(BookbollTreasury::class)->account('recorded');
        DB::transaction(function()use($charge,$movements,$account) {
            BookbollTreasuryAccount::whereKey($account->id)->lockForUpdate()->firstOrFail();
            $payments=Payment::where('charge_id',$charge)->where('processing_cost->status','confirmed')->orderBy('id')->get();
            Business::whereIn('id',$payments->map(fn($p)=>$p->financial_context['business_id']??null)->filter()->unique()->sort())->orderBy('id')->lockForUpdate()->get();
            foreach($payments as $p) {
                $target=(int)$movements->sum(fn($m)=>(json_decode($m->allocations,true)[$p->id]['fx_minor']??0));
                $payer=$p->processing_cost['payer'];$currency=$p->processing_cost['settlement_currency'];
                $walletCurrency=($p->financial_context['wallet_version']??1)===2 ? $currency : $p->currency;
                $wallet=$payer==='provider'?BusinessWallet::where('business_id',$p->financial_context['business_id'])->where('currency',$walletCurrency)->lockForUpdate()->firstOrFail():null;
                // Older wallets keep their original currency. Use the receipt's frozen
                // settlement ratio, preserving the exact processor-currency evidence.
                $walletTarget=$wallet && $walletCurrency!==$currency
                    ? (int)round($target*(int)$p->processing_cost['charge_amount_minor']/max(1,(int)$p->processing_cost['settlement_amount_minor']))
                    : $target;
                abort_unless($wallet || $account->currency===$currency,409,'FX settlement currency needs reconciliation.');
                $rows=($wallet?$wallet->entries():$account->entries())->where('payment_id',$p->id)->where('type','stripe_fx_adjustment');
                $released=StripeWalletAvailability::movementsReleased($movements);
                $posted=(int)(clone $rows)->sum('amount_minor');
                $delta=($released ? $walletTarget : min(0,$walletTarget))-$posted;
                if(!$delta) continue;
                $key='stripe-fx:'.$p->id.':'.((clone $rows)->count()+1);
                $data=['payment_id'=>$p->id,'metadata'=>['charge_id'=>$charge,'payer'=>$payer,'movement_ids'=>$movements->pluck('id')->all(),'settlement_currency'=>$currency,'settlement_fx_minor'=>$target],
                    'description'=>$delta<0?'Refund / dispute exchange adjustment':'Refund / dispute exchange adjustment returned'];
                if($wallet) app(BusinessWalletLedger::class)->entry($wallet,$key,'stripe_fx_adjustment',$delta,now(),$data+[
                    'booking_id'=>$p->booking_id,'stripe_settlement_required'=>false]);
                else $account->entries()->create($data+['event_key'=>$key,'type'=>'stripe_fx_adjustment','amount_minor'=>$delta]);
            }
        },3);
    }

    public static function companyFx(Payment $p): int
    {
        if(($p->processing_cost['payer']??'')!=='bookboll') return 0;
        return (int)DB::table('stripe_reversal_movements')->where('charge_id',$p->charge_id)->whereNotNull('allocations')->get()
            ->sum(fn($m)=>json_decode($m->allocations,true)[$p->id]['fx_minor']??0);
    }
}
