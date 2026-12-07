<?php
namespace App\Services;

use App\Models\{BookbollTreasuryAccount, BusinessWallet, CustomerBookingCredit as Credit, Payment, PaymentRefund, User};
use App\Support\Money;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Convert existing, cleared ownership into customer liability. Never create cash. */
final class CreditRefundFunding
{
    public function preview(Collection $payments, bool $eventCancellation = false): array
    {
        $result = ['available'=>false, 'currency'=>'AUD', 'amount_minor'=>0, 'provider_minor'=>0,
            'bookboll_minor'=>0, 'host_minor'=>0, 'original_processing_minor'=>0, 'rows'=>[]];
        try {
            abort_unless($payments->isNotEmpty() && $payments->pluck('user_id')->filter()->unique()->count()===1
                && $payments->every(fn($p)=>(int)$p->user_id>0), 409, 'The refund must belong to one verified customer account.');
            $providers=[]; $company=0;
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
                abort_unless(app(BookbollWallet::class)->fundingAvailable($p)
                    && ($ctx['operator']!=='event_host' || $c['payer']==='bookboll'),409,'The original allocation and fee payer need verified settlement before a credit refund.');
                abort_if(DB::table('financial_handover_lots')->where('payment_id',$p->id)->exists(),409,'This receipt has a financial handover and needs platform review.');
                $gross=(int)$c['settlement_payment_minor']; $fee=(int)$c['settlement_bookboll_fee_minor'];
                abort_unless($gross>0 && $fee>=0 && $fee<=$gross,409,'The payment allocation needs review.');
                // Exact cash-arrival evidence, not a forecast or the day of the week.
                $proof=new Credit; $proof->setRelation('payment',$p);
                abort_unless(app(CustomerBookingCredit::class)->banked($proof),409,'The original payment has not yet cleared into Wise.');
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
                    $providers[$business]=($providers[$business]??0)+$provider;
                }
                $company+=$bookboll;
                $result['rows'][]=['payment_id'=>$p->id,'user_id'=>$p->user_id,'native_minor'=>Money::toMinor($p->amount,$p->currency),
                    'currency'=>$p->currency,'aud_minor'=>$gross,'provider_minor'=>$provider,'host_minor'=>$host,'bookboll_minor'=>$bookboll,
                    'business_id'=>$business,'balance_transaction_id'=>$c['balance_transaction_id'],'fee_payer'=>$c['payer']];
                $result['amount_minor']+=$gross; $result['provider_minor']+=$provider; $result['bookboll_minor']+=$bookboll;
                $result['host_minor']+=$host;
                $result['original_processing_minor']+=(int)($c['settlement_fee_minor']??0);
            }
            foreach ($providers as $business=>$needed) {
                $wallet=BusinessWallet::where('business_id',$business)->where('currency','AUD')->firstOrFail();
                abort_unless(app(BusinessWalletLedger::class)->balances($wallet)['available_minor'] >= $needed,409,'The provider needs more cleared, unreserved funds to cover this refund.');
            }
            $account=BookbollTreasuryAccount::where('mode','recorded')->first();
            abort_unless(!$company || ($account && app(BookbollWallet::class)->balances($account)['available_minor'] >= $company),409,'Bookboll needs more cleared, unreserved funds to cover this refund.');
            $result['native_balances']=collect($result['rows'])->groupBy('currency')->map(fn($rows,$currency)=>['currency'=>$currency,'amount_minor'=>(int)$rows->sum('native_minor')])->values()->all();
            $result['available']=true;
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            $result['reason']=$e->getMessage();
        }
        return $result;
    }

    /** Caller owns the common payout lock, businesses and payment/refund rows. */
    public function issue(PaymentRefund $refund, array $funding, int $consentedBy): void
    {
        abort_unless($funding['available'] && $consentedBy>0,409,'Funded credit and customer agreement are required.');
        foreach (collect($funding['rows'])->pluck('user_id')->unique()->sort() as $id) User::whereKey($id)->lockForUpdate()->firstOrFail();
        foreach ($funding['rows'] as $row) {
            Credit::firstOrCreate(['payment_id'=>$row['payment_id'],'source_type'=>'refund_credit'],[
                'user_id'=>$row['user_id'],'refund_id'=>$refund->id,'currency'=>'AUD','amount_minor'=>$row['aud_minor'],'native_currency'=>$row['currency'],'native_amount_minor'=>$row['native_minor'],'available_at'=>now(),
                'metadata'=>['title'=>'Payment refunded as Bookboll credit','original_currency'=>$row['currency'],'original_minor'=>$row['native_minor'],
                    'funded_at'=>now()->toIso8601String(),'balance_transaction_id'=>$row['balance_transaction_id'],
                    'consented_by'=>$consentedBy,'consented_at'=>now()->toIso8601String(),'refund_id'=>$refund->id],
            ]);
        }
    }
}
