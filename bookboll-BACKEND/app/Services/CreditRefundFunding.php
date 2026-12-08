<?php
namespace App\Services;

use App\Models\{BookbollTreasuryAccount, BusinessWallet, CustomerBookingCredit as Credit, Payment, PaymentRefund, User};
use App\Support\Money;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Reserve verified receipt ownership for customer credit. Clearing still gates payouts. */
final class CreditRefundFunding
{
    public function preview(Collection $payments, bool $eventCancellation = false, bool $allowProcessingAdvance = true): array
    {
        $result = ['available'=>false, 'currency'=>'AUD', 'amount_minor'=>0, 'provider_minor'=>0,
            'bookboll_minor'=>0, 'host_minor'=>0, 'original_processing_minor'=>0, 'rows'=>[],
            'native_balances'=>$payments->groupBy('currency')->map(fn($rows,$currency)=>['currency'=>$currency,'amount_minor'=>(int)$rows->sum(fn($p)=>Money::toMinor($p->amount,$currency))])->values()->all()];
        try {
            abort_unless($payments->isNotEmpty() && $payments->pluck('user_id')->filter()->unique()->count()===1
                && $payments->every(fn($p)=>(int)$p->user_id>0), 409, 'The refund must belong to one verified customer account.');
            $providers=[]; $providerFees=[]; $company=0;
            foreach ($payments as $p) {
                $c=$p->processing_cost??[]; $ctx=$p->financial_context??[];
                abort_unless($p->method==='online' && $p->status==='paid' && !$p->payment_refund_id
                    && empty($p->processor_adjustment['loss_minor']) && empty($ctx['stripe_account_id'])
                    && in_array($ctx['operator']??'', $eventCancellation?['provider','bookboll','event_host']:['provider','bookboll'],true)
                    && ($ctx['operator']!=='provider' || (int)($ctx['wallet_version']??0)===2)
                    && ($c['status']??'')==='confirmed' && ($c['settlement_currency']??'')==='AUD'
                    && !empty($c['balance_transaction_id']) && isset($c['settlement_payment_minor'],$c['settlement_bookboll_fee_minor'],$c['settlement_fee_minor'])
                    && in_array($c['payer']??'', ['bookboll','provider'],true),409,'This receipt needs verified AUD settlement before credit can be offered.');
                abort_unless(app(BookbollEarnings::class)->query()->whereKey($p->id)->exists(),409,'The original Bookboll allocation must be reconciled before a credit refund.');
                $companyRow=app(BookbollWallet::class)->receipt($p);
                abort_unless($companyRow['amount_minor']!==null && !$companyRow['reversal_minor']
                    && ($ctx['operator']!=='event_host' || $c['payer']==='bookboll'),409,'The original allocation and fee payer need verified settlement before a credit refund.');
                abort_if(DB::table('financial_handover_lots')->where('payment_id',$p->id)->exists(),409,'This receipt has a financial handover and needs platform review.');
                $gross=(int)$c['settlement_payment_minor']; $fee=(int)$c['settlement_bookboll_fee_minor'];
                abort_unless($gross>0 && $fee>=0 && $fee<=$gross,409,'The payment allocation needs review.');
                $business=$ctx['operator']==='provider' ? (int)($ctx['business_id']??0) : null;
                $host=$ctx['operator']==='event_host' ? $gross-$fee : 0;
                if ($host) {
                    $lot=Credit::where('payment_id',$p->id)->where('source_type','event_earnings')->first();
                    abort_unless($eventCancellation && $lot && !$lot->revoked_at && !$lot->blocked_at
                        && $lot->currency==='AUD' && $lot->amount_minor===$host
                        && !$lot->uses()->whereIn('state',['reserved','spent','refund_pending'])->exists(),409,'The original host credit is not available to fund this refund.');
                }
                $provider=$business ? $gross-$fee : 0; $bookboll=$gross-$provider-$host;
                abort_unless($ctx['operator']!=='provider' || $business>0,409,'The original financial owner needs review.');
                if ($provider) {
                    $w=BusinessWallet::where('business_id',$business)->where('currency','AUD')->first();
                    abort_unless($w && $w->entries()->where('payment_id',$p->id)->where('type','online_payment')->exists(),409,'The original provider earning has not been reconciled.');
                    // Only this receipt's pending share may replace cleared funding.
                    // Processing fees remain with their original payer and need cover.
                    $pending=max(0,(int)$w->entries()->where('payment_id',$p->id)->processingAt(now())->sum('amount_minor'));
                    $providers[$business]=($providers[$business]??0)+max(0,$provider-$pending);
                    $providerFees[$business]=($providerFees[$business]??0)+($c['payer']==='provider'?(int)$c['settlement_fee_minor']:0);
                }
                $company+=max(0,$bookboll-max(0,(int)$companyRow['under_process_minor']));
                $result['rows'][]=['payment_id'=>$p->id,'user_id'=>$p->user_id,'native_minor'=>Money::toMinor($p->amount,$p->currency),
                    'currency'=>$p->currency,'aud_minor'=>$gross,'provider_minor'=>$provider,'host_minor'=>$host,'bookboll_minor'=>$bookboll,
                    'business_id'=>$business,'balance_transaction_id'=>$c['balance_transaction_id'],'fee_payer'=>$c['payer'],
                    'processing_fee_minor'=>(int)$c['settlement_fee_minor'], 'processing_advance_minor'=>0,
                    'reserve_policy'=>'receipt_reserve_v1'];
                $result['amount_minor']+=$gross; $result['provider_minor']+=$provider; $result['bookboll_minor']+=$bookboll;
                $result['host_minor']+=$host;
                $result['original_processing_minor']+=(int)($c['settlement_fee_minor']??0);
            }
            foreach ($providers as $business=>$needed) {
                $wallet=BusinessWallet::where('business_id',$business)->where('currency','AUD')->firstOrFail();
                $available=app(BusinessWalletLedger::class)->balances($wallet)['available_minor'];
                $advance=max(0,$needed-$available);
                abort_if($advance>0 && !$allowProcessingAdvance,409,'The original business needs funds to cover its processing cost before an online refund. Ask Bookboll to review this refund.');
                abort_unless($advance<=($providerFees[$business]??0),409,'Admin review required: the original provider funds have already been used or paid out.');
                $company+=$advance;
                foreach ($result['rows'] as &$row) {
                    if ($row['business_id']!==$business || $row['fee_payer']!=='provider') continue;
                    $row['processing_advance_minor']=min($advance,$row['processing_fee_minor']);
                    $advance-=$row['processing_advance_minor'];
                }
                unset($row);
            }
            $account=BookbollTreasuryAccount::where('mode','recorded')->first();
            $companyBalance=$account?app(BookbollWallet::class)->balances($account):['available_minor'=>0,'negative_minor'=>0];
            abort_unless($companyBalance['negative_minor']>=0 && $companyBalance['available_minor'] >= $company,409,'Admin review required: Bookboll has insufficient unreserved funds to cover the refund shortfall or original processing fee.');
            $result['native_balances']=collect($result['rows'])->groupBy('currency')->map(fn($rows,$currency)=>['currency'=>$currency,'amount_minor'=>(int)$rows->sum('native_minor')])->values()->all();
            $result['processing_advance_minor']=(int)collect($result['rows'])->sum('processing_advance_minor');
            $result['available']=true;
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            $result['reason']=$e->getMessage();
            $result['review_required']=true;
            $result['customer_reason']='Bookboll needs to review the funds for this credit refund. You can request a review or choose the original payment method.';
        }
        return $result;
    }

    /** Caller owns the common payout lock, businesses and payment/refund rows. */
    public function issue(PaymentRefund $refund, array $funding, int $consentedBy): void
    {
        abort_unless($funding['available'] && $consentedBy>0,409,'Funded credit and customer agreement are required.');
        foreach (collect($funding['rows'])->pluck('user_id')->unique()->sort() as $id) User::whereKey($id)->lockForUpdate()->firstOrFail();
        foreach ($funding['rows'] as $row) {
            $this->advanceProcessingFee($refund, $row);
            Credit::firstOrCreate(['payment_id'=>$row['payment_id'],'source_type'=>'refund_credit'],[
                'user_id'=>$row['user_id'],'refund_id'=>$refund->id,'currency'=>'AUD','amount_minor'=>$row['aud_minor'],'native_currency'=>$row['currency'],'native_amount_minor'=>$row['native_minor'],'available_at'=>now(),
                'metadata'=>['title'=>'Payment refunded as Bookboll credit','original_currency'=>$row['currency'],'original_minor'=>$row['native_minor'],
                    'funded_at'=>now()->toIso8601String(),'balance_transaction_id'=>$row['balance_transaction_id'],
                    'reserve_policy'=>$row['reserve_policy']??null,
                    'consented_by'=>$consentedBy,'consented_at'=>now()->toIso8601String(),'refund_id'=>$refund->id],
            ]);
        }
    }

    /** A recoverable advance is a cash transfer, never new income or a second processing fee. */
    private function advanceProcessingFee(PaymentRefund $refund, array $row): void
    {
        $amount=(int)($row['processing_advance_minor']??0);
        if (!$amount) return;
        $account=BookbollTreasuryAccount::where('mode','recorded')->lockForUpdate()->firstOrFail();
        $wallet=BusinessWallet::where('business_id',$row['business_id'])->where('currency','AUD')->lockForUpdate()->firstOrFail();
        $key='credit-refund-advance:'.$refund->id.':'.$row['payment_id'];
        $metadata=['refund_id'=>$refund->id,'business_id'=>$row['business_id'],'processing_fee_advance'=>true,'original_fee_payer'=>'provider'];
        $ledger=app(BusinessWalletLedger::class);
        $ledger->entry($wallet,$key,'credit_refund_advance',$amount,now(),[
            'payment_id'=>$row['payment_id'],'stripe_settlement_required'=>false,'description'=>'Bookboll advance for original processing cost','metadata'=>$metadata]);
        $repayment=$ledger->entry($wallet,$key.':repayment','advance_repayment',-$amount,now(),[
            'payment_id'=>$row['payment_id'],'stripe_settlement_required'=>false,'description'=>'Processing advance owed to Bookboll','metadata'=>$metadata]);
        \App\Models\BusinessWalletDebt::firstOrCreate(['event_key'=>$key],[
            'business_id'=>$row['business_id'],'type'=>'credit_refund_advance','currency'=>'AUD','amount_minor'=>$amount,
            'wallet_entry_id'=>$repayment->id,'converted_at'=>now(),
            'conversion'=>['currency'=>'AUD','amount_minor'=>$amount,'refund_id'=>$refund->id,'payment_id'=>$row['payment_id'],'processing_fee_advance'=>true]]);
        $account->entries()->firstOrCreate(['event_key'=>$key],[
            'payment_id'=>$row['payment_id'],'type'=>'credit_refund_advance','amount_minor'=>-$amount,
            'description'=>'Processing fee advance · recoverable from provider','metadata'=>$metadata]);
        SystemFeeCollections::schedule($row['business_id']);
    }
}
