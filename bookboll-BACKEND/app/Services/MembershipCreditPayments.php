<?php
namespace App\Services;

use App\Models\{MembershipCollection, Payment, User};
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/** A membership price is unchanged by its tender: credit is payment, not a discount. */
final class MembershipCreditPayments
{
    public static function amount(MembershipCollection $order): int
    {
        return (int)($order->terms['credit']['native_minor'] ?? 0);
    }

    public static function cash(MembershipCollection $order): int
    {
        return $order->amount_minor-self::amount($order);
    }

    public function reserve(MembershipCollection $order, User $customer, string $quoteId): void
    {
        DB::transaction(function()use($order,$customer,$quoteId){
            app(FinancialHandoverAccounting::class)->lockPayoutOwner();
            User::whereKey($customer->id)->lockForUpdate()->firstOrFail();
            $order=MembershipCollection::whereKey($order->id)->lockForUpdate()->firstOrFail();
            abort_unless((int)$order->customer_id===(int)$customer->id,403);
            if ($credit=$order->terms['credit']??null) {
                abort_unless($credit['quote_id']===$quoteId,409,'Resume your existing credit checkout or wait for it to expire.');
                return;
            }
            abort_unless($order->status==='open' && !$order->session_id && !$order->stripe_subscription_id,409,'This checkout has already started.');
            abort_if($order->terms['sale_quote']['start_trial']??false,422,'Credit is applied when a membership payment becomes due, not when a free trial starts.');
            $feeTerms=$order->terms['platform_fee']??['rate'=>10];
            $collection=!empty($order->terms['collection_fee']);
            $fee=!$order->business_id && !$collection?0:(int)($order->terms['promotion_snapshot']['fee_minor']??Money::percentOf($order->terms['tax']['net_minor'] ?? $order->amount_minor,$feeTerms['rate']));
            $payment=Payment::withoutEvents(fn()=>Payment::create([
                'payment_id'=>'MEM-CASH-'.$order->reference,'source_type'=>'membership','type'=>'full','method'=>'online','status'=>'pending',
                'user_id'=>$customer->id,'amount'=>Money::toMajor($order->amount_minor,$order->currency),'currency'=>$order->currency,'date'=>now(),
                'financial_context'=>['operator'=>$order->business_id?'provider':'bookboll','business_id'=>$order->business_id,'wallet_version'=>2,
                    'fee_rate'=>$collection ? 0 : $feeTerms['rate'], 'fee_source'=>$feeTerms['source'] ?? 'historical',
                'terms_version'=>$order->terms['service_terms']['version'] ?? null,
                'channel'=>$order->channel,'member_id'=>$order->member_id,'program_id'=>$order->program_id,'membership_reference'=>$order->reference,
                    'membership_title'=>$order->title,'currency'=>$order->currency,'net_fee_minor'=>$fee,'total_minor'=>$order->amount_minor,
                    ...(isset($order->terms['tax']) ? ['tax' => $order->terms['tax'], 'fee_basis_minor' => $order->terms['tax']['net_minor']] : []),
                    'online_collection_fee'=>$collection,'collection_fee'=>$collection]]));
            $tender=app(CustomerBookingCredit::class)->reserveSale($customer,$payment,$quoteId);
            $cash=self::cash($order)-Money::toMinor($tender->amount,$order->currency);
            if ($collection) {
                $context=$payment->fresh()->financial_context;
                $context['net_fee_minor']=Money::percentOf($cash,$feeTerms['rate']);
                $payment->update(['financial_context'=>$context]);
            }
            $order->update(['terms'=>array_merge($order->terms,['credit'=>[
                'quote_id'=>$quoteId,'payment_id'=>$tender->id,'cash_payment_id'=>$payment->id,
                'native_minor'=>Money::toMinor($tender->amount,$order->currency),'consented_at'=>now()->toIso8601String(),
            ]])]);
        });
        $order->refresh();
    }

    public function release(MembershipCollection $order): void
    {
        if ($id=$order->terms['credit']['payment_id']??null) DB::transaction(fn()=>app(CustomerBookingCredit::class)->returnPayments([$id],false));
    }

    public function refundPreview(Payment $payment, bool $provider): array
    {
        abort_unless($payment->source_type==='membership' && $payment->method==='account_credit',422,'This receipt is not a membership credit payment.');
        $uses=\App\Models\CustomerBookingCreditUse::where('payment_id',$payment->id)->orderBy('id')->get();
        $amount=Money::toMinor($payment->amount,$payment->currency);
        $eligible=$payment->status==='paid' && $uses->isNotEmpty() && $uses->every(fn($u)=>$u->state==='spent');
        return ['eligible'=>$eligible,'provider_authority'=>$provider,'booking_scope'=>null,'bookings'=>[],'selected_booking_ids'=>[],
            'selection_reason'=>$eligible?null:'This credit payment has already been returned or is not complete.',
            'fingerprint'=>hash('sha256',json_encode([$payment->id,$payment->status,$payment->financial_context,$uses->map->getAttributes()->all()])),
            'charge_id'=>null,'currency'=>$payment->currency,'amount'=>Money::toMajor($amount,$payment->currency),'amount_minor'=>$amount,
            'payments'=>[['id'=>$payment->id,'payment_id'=>$payment->payment_id,'booking_ref'=>null,'amount'=>$payment->amount,'type'=>$payment->type]],
            'wallet_fee_policy'=>true,'policy_version'=>4,'retained_wallet_fee'=>Money::toMajor((int)($payment->financial_context['net_fee_minor']??0),$payment->currency),
            'processing_fee_policy'=>false,'provider_processing_fee'=>0,'processing_fee_pending'=>false,'cancels_deposit_bookings'=>[],
            'reverses_provider_transfer'=>false,'refunds_application_fee'=>false,'credit_refund'=>['available'=>$eligible,'reason'=>null,'currency'=>$payment->currency,'amount_minor'=>$amount]];
    }

    public function refund(Payment $payment, User $actor, string $fingerprint, string $reason, bool $retainFee): array
    {
        return DB::transaction(function()use($payment,$actor,$fingerprint,$reason,$retainFee){
            app(FinancialHandoverAccounting::class)->lockPayoutOwner();
            $payment=Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ($payment->status==='refunded') return ['status'=>'succeeded','delivery_method'=>'bookboll_credit'];
            $preview=$this->refundPreview($payment,$retainFee);
            abort_unless($preview['eligible'] && hash_equals($preview['fingerprint'],$fingerprint),409,'Refresh this refund before confirming.');
            app(CustomerBookingCredit::class)->returnPayments([$payment->id],true,true,$retainFee);
            $payment->refresh()->update(['financial_context'=>array_merge($payment->financial_context,['credit_return'=>[
                'requested_by'=>$actor->id,'reason'=>$reason,'retains_platform_fee'=>$retainFee,'returned_at'=>now()->toIso8601String()]])]);
            app(MembershipReceiptReconciliation::class)->sync($payment->fresh());
            return ['status'=>'succeeded','delivery_method'=>'bookboll_credit','amount'=>$payment->amount,'currency'=>$payment->currency];
        });
    }

    public function applyToRenewal(MembershipCollection $contract, MembershipCollection $order, array $invoice): void
    {
        if (empty($contract->terms['use_credit_for_renewals']) || ($invoice['billing_reason']??'')==='subscription_create') return;
        if (!self::amount($order)) {
            $customer=User::findOrFail($contract->customer_id);
            $balance=collect(app(CustomerBookingCredit::class)->statement($customer)['balances'])->firstWhere('currency',$order->currency);
            if ((int)($balance['available_minor']??0)<=0) return;
            try { $quote=app(CustomerCreditQuote::class)->create($customer,$order->currency,$order->amount_minor); }
            catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                // Missing current FX evidence must not invent a conversion or prevent the agreed card payment.
                if ($e->getStatusCode()===422) return;
                throw $e;
            }
            if (!$quote['native_minor']) return;
            $this->reserve($order,$customer,$quote['id']);
        }
        if (!empty($order->terms['credit_applied_to_invoice'])) return;
        app(MembershipCheckoutGateway::class)->applyInvoiceCredit($invoice,$order);
        $order->update(['terms'=>array_merge($order->terms,['credit_applied_to_invoice'=>$invoice['id']])]);
    }
}
