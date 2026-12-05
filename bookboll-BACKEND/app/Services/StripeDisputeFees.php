<?php
namespace App\Services;

use App\Models\{Business, BusinessWallet, BookbollTreasuryAccount, Payment};
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/** Actual dispute costs follow the receipt's saved processing-cost payer. */
class StripeDisputeFees
{
    public static function total(Payment $p, string $field = 'amount_minor'): int
    {
        return (int) collect($p->dispute_costs ?? [])->sum($field);
    }

    public function reconcile(array $charge, ?array $dispute): void
    {
        // Missing evidence never erases a previously verified cost.
        if (!$dispute || !array_key_exists('balance_transactions', $dispute)) return;
        abort_if(config('preview.workspace') && ($dispute['livemode'] ?? false), 409, 'Live dispute evidence is not accepted.');
        abort_unless(($dispute['charge'] ?? null) === $charge['id'] && !empty($dispute['id']),409,'Dispute cost does not match the charge.');
        $bts = collect($dispute['balance_transactions']);
        if ($bts->isEmpty()) return;
        abort_unless($bts->every(fn ($b) => !empty($b['id']) && isset($b['amount'],$b['fee'],$b['net'],$b['currency'])
            && (int)$b['amount']-(int)$b['fee']===(int)$b['net']
            && (!isset($b['source']) || $b['source']===$dispute['id']))
            && $bts->pluck('id')->unique()->count()===$bts->count() && $bts->pluck('currency')->unique()->count()===1,
            409,'Stripe dispute balance transactions do not reconcile.');
        $fee=(int)$bts->sum('fee');$currency=strtoupper($bts->first()['currency']);
        abort_if($fee<0,409,'Dispute fee returns exceed the recorded fees.');
        $payments=Payment::where('charge_id',$charge['id'])->where('method','online')
            ->whereIn('type',['full','remaining','deposit','commission'])
            ->where('processing_cost->status','confirmed')->orderBy('id')->get();
        if ($payments->isEmpty()) return; // Settlement will call us when receipt amounts are known.
        $total=(int)$charge['amount'];
        abort_unless($total>0 && $payments->sum(fn($p)=>Money::toMinor($p->amount,$p->currency))===$total
            && $payments->every(fn($p)=>$p->currency===strtoupper($charge['currency'])
                && ($p->processing_cost['settlement_currency']??null)===$currency
                && (int)($p->processing_cost['settlement_amount_minor']??0)>0
                && in_array($p->processing_cost['payer']??'', ['provider','bookboll'],true)),
            409,'Dispute cost allocation does not match the settled receipts.');
        $account=$payments->contains(fn($p)=>$p->processing_cost['payer']==='bookboll') ? app(BookbollTreasury::class)->account('recorded') : null;
        DB::transaction(function() use($charge,$dispute,$bts,$fee,$currency,$payments,$total,$account) {
            if ($account) {
                $account=BookbollTreasuryAccount::whereKey($account->id)->lockForUpdate()->firstOrFail();
                abort_unless($account->currency===$currency,409,'Company dispute cost currency needs reconciliation.');
            }
            $ids=$payments->map(fn($p)=>$p->financial_context['business_id']??null)->filter()->unique()->sort()->values();
            Business::whereIn('id',$ids)->orderBy('id')->lockForUpdate()->get();
            $locked=Payment::whereIn('id',$payments->modelKeys())->orderBy('id')->lockForUpdate()->get();
            $cursor=0;
            foreach($locked as $p) {
                $amount=Money::toMinor($p->amount,$p->currency);
                $part=intdiv(($cursor+$amount)*$fee,$total)-intdiv($cursor*$fee,$total);
                $cost=$p->processing_cost;$payer=$cost['payer'];
                $originalTotal=(int)round($fee*$total/max(1,(int)$cost['settlement_amount_minor']));
                $evidence=['dispute_id'=>$dispute['id'],'status'=>$dispute['status'],'currency'=>$currency,'amount_minor'=>$part,
                    'original_amount_minor'=>intdiv(($cursor+$amount)*$originalTotal,$total)-intdiv($cursor*$originalTotal,$total),
                    'payer'=>$payer,'balance_transactions'=>$bts->map(fn($b)=>array_intersect_key($b,array_flip(['id','currency','amount','fee','net'])))->all(),
                    'verified_at'=>now()->toIso8601String()];
                $cursor+=$amount;
                $saved=$p->dispute_costs??[];
                $prior=$saved[$dispute['id']]??[];$compare=$evidence;
                unset($prior['verified_at'],$compare['verified_at']);
                if ($prior!==$compare) {
                    $saved[$dispute['id']]=$evidence;
                    $p->forceFill(['dispute_costs'=>$saved])->saveQuietly();
                }
                $walletCurrency=($p->financial_context['wallet_version']??1)===2 ? $currency : $p->currency;
                $walletAmount=$walletCurrency===$currency ? $part : $evidence['original_amount_minor'];
                $wallet=$payer==='provider'
                    ? BusinessWallet::where('business_id',$p->financial_context['business_id'])->where('currency',$walletCurrency)->lockForUpdate()->firstOrFail()
                    : null;
                $rows=$wallet ? $wallet->entries() : $account->entries();
                $rows=$rows->where('payment_id',$p->id)->where('metadata->dispute_fee_id',$dispute['id']);
                $delta=-($wallet ? $walletAmount : $part)-(int)(clone $rows)->sum('amount_minor');
                if (!$delta) continue;
                $key='dispute-fee:'.$p->id.':'.$dispute['id'].':'.((clone $rows)->count()+1);
                $description=$delta<0?'Stripe dispute fee':'Stripe dispute fee returned';
                $metadata=['dispute_fee_id'=>$dispute['id'],'charge_id'=>$charge['id'],'payer'=>$payer,'stripe_evidence'=>array_diff_key($evidence,['balance_transactions'=>true]),
                    'balance_transaction_ids'=>$bts->pluck('id')->all()];
                if($payer==='provider') {
                    app(BusinessWalletLedger::class)->entry($wallet,$key,'dispute_fee',$delta,now(),[
                        'payment_id'=>$p->id,'booking_id'=>$p->booking_id,'channel'=>$p->financial_context['channel']??null,
                        'stripe_settlement_required'=>false,'description'=>$description,'metadata'=>$metadata]);
                } else {
                    // Reserve company cash for the actual Stripe expense. Fee returns can only
                    // reverse this receipt's existing debit; they cannot manufacture income.
                    $account->entries()->create(['event_key'=>$key,'type'=>'stripe_dispute_fee','payment_id'=>$p->id,
                        'amount_minor'=>$delta,'description'=>$description,'metadata'=>$metadata]);
                }
            }
        },3);
    }
}
