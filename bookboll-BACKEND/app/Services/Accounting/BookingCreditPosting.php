<?php

namespace App\Services\Accounting;

use DomainException;
use Illuminate\Support\Facades\DB;

/** Reallocates existing cash backing. Redeeming credit never records another Stripe receipt. */
final class BookingCreditPosting
{
    public function __construct(private Journal $journal) {}

    public function spend(int $scope, array $use): int
    {
        return $this->journal->locked($scope, function () use ($scope, $use) {
            if ($old = $this->find($scope, $use['id'], 'booking_credit_spent')) {
                if (Journal::canonical(json_decode($old->source, true)['use']) !== Journal::canonical($use)) throw new DomainException('Credit redemption evidence changed.');
                return (int) $old->id;
            }
            $capture = DB::table('accounting_events')->where('scope_id', $scope)->where('id', $use['capture_event_id'])->where('purpose', 'capture_and_processing')->first();
            $source = $capture ? json_decode($capture->source, true) : null;
            $receipt = collect($source['receipts'] ?? [])->firstWhere('id', $use['source_receipt_id']);
            if (!$receipt) throw new DomainException('Captured credit source required.');
            $creditRefund=null;
            if ($receipt['operator']!=='event_host' || !empty($use['credit_refund_event_id'])) {
                $creditRefund=DB::table('accounting_events')->where('scope_id',$scope)->where('id',$use['credit_refund_event_id']??0)
                    ->where('purpose','refund_credit_issued')->where('allocation_id',$receipt['id'])->first();
                if (!$creditRefund) throw new DomainException('Posted credit refund required.');
            }
            $banked=DB::table('accounting_evidence')->where('scope_id', $scope)->where('source_id', 'banked:'.$source['movement']['id'])->exists();
            $policy=$creditRefund?(json_decode($creditRefund->source,true)['request']['reserve_policy']??''):'';
            $receiptReserve=in_array($policy,['receipt_reserve_v1','bookboll_guarantee_v2'],true);
            if (!$banked && !$receiptReserve) throw new DomainException('Source credit cash must be confirmed in Wise.');
            $amount = $use['amount_minor'] ?? null;
            $company = $use['company_minor'] ?? null;
            $target = $use['tender_aud_minor'] ?? $amount;
            if (!is_int($amount) || $amount < 0 || !is_int($company) || $company < 0 || $company > $target || !is_int($target) || $target<=0
                || ($use['currency'] ?? '') !== $source['movement']['currency']) throw new DomainException('Exact settlement credit allocation required.');
            $host = $creditRefund ? json_decode($creditRefund->source,true)['customer_owner'] : 'customer:'.$receipt['host_customer_id'];
            if ($this->journal->balance($scope, 'D_CUSTOMER_CREDIT', $host, $use['currency']) > 0) throw new DomainException('Customer credit debt must be recovered before spending.');
            if ($amount > max(0, -$this->journal->balance($scope, 'L_CUSTOMER_CREDIT', $host, $use['currency'], $receipt['id']))) throw new DomainException('Credit redemption exceeds its source lot.');
            if (!in_array($use['operator'] ?? '', ['provider','bookboll'], true) || ($use['operator']==='bookboll' && $company!==$target)) throw new DomainException('Saved booking owner required.');
            $provider = $target - $company;
            $fx=$target-$amount;
            if ($policy!=='bookboll_guarantee_v2' && $fx>0 && $fx>(new PayoutPosting($this->journal))->creditFunding($scope)['company']) throw new DomainException('Cleared Bookboll funds must cover credit FX.');
            $owner = 'provider:'.($use['business_id'] ?? '');
            if ($provider && !preg_match('/^provider:[1-9][0-9]*$/D', $owner)) throw new DomainException('Saved booking business required.');
            $base = ['currency'=>$use['currency'],'location'=>$banked?'credit:banked':'credit:pending','lot'=>$receipt['id']];
            $lines = $amount ? [['account'=>'L_CUSTOMER_CREDIT','owner'=>$host,'side'=>'debit','amount_minor'=>$amount] + $base] : [];
            if ($fx) $lines[] = ['account'=>'L_COMPANY_DEFERRED','owner'=>'company','side'=>$fx>0?'debit':'credit','amount_minor'=>abs($fx)] + $base;
            if ($company) $lines[] = ['account'=>'L_COMPANY_DEFERRED','owner'=>'company','side'=>'credit','amount_minor'=>$company] + $base;
            if ($provider) $lines[] = ['account'=>$banked?'L_PROVIDER_AVAILABLE':'L_PROVIDER_PENDING','owner'=>$owner,'side'=>'credit','amount_minor'=>$provider] + $base;
            return $this->journal->post($scope, ['movement_id'=>$use['id'],'purpose'=>'booking_credit_spent','allocation_id'=>$receipt['id'],
                'actor'=>'system:saved-credit-use','reason'=>'Existing banked customer credit used for a venue booking','occurred_at'=>$use['occurred_at'],
                'source'=>['use'=>$use,'host_owner'=>$host,'backing_banked'=>$banked]], $lines);
        });
    }

    public function returnCredit(int $scope, string $id, array $proof): int
    {
        return $this->journal->locked($scope, function () use ($scope, $id, $proof) {
            $spent = $this->find($scope, $id, 'booking_credit_spent');
            if (!$spent || ($proof['state'] ?? '') !== 'returned') throw new DomainException('Confirmed prior credit redemption and return required.');
            if ($old = $this->find($scope, $id, 'booking_credit_returned')) {
                if (Journal::canonical(json_decode($old->source, true)['proof']) !== Journal::canonical($proof)) throw new DomainException('Credit return evidence changed.');
                return (int)$old->id;
            }
            $source = json_decode($spent->source, true); $use = $source['use']; $host = $source['host_owner'];
            $refund=DB::table('accounting_events')->where('id',$use['credit_refund_event_id']??0)->where('scope_id',$scope)->first();
            $guaranteed=$refund && (json_decode($refund->source,true)['request']['reserve_policy']??'')==='bookboll_guarantee_v2';
            $base = ['currency'=>$use['currency'],'location'=>'credit:banked','lot'=>$use['source_receipt_id']];
            $lines = []; $target=$use['tender_aud_minor']??$use['amount_minor']; $fx=$target-$use['amount_minor']; $company = $use['company_minor']-$fx; $provider = $target-$use['company_minor'];
            if (!$guaranteed && $company > max(0,-$this->journal->balance($scope,'L_COMPANY_DEFERRED','company',$use['currency']))) {
                throw new DomainException('Company funding must be reconciled before restoring spendable credit.');
            }
            if ($company) $lines[] = ['account'=>'L_COMPANY_DEFERRED','owner'=>'company','side'=>$company>0?'debit':'credit','amount_minor'=>abs($company)] + $base;
            $debt = 0; $owner = 'provider:'.($use['business_id'] ?? '');
            if ($provider) {
                $pending=empty($source['backing_banked']) && array_key_exists('backing_banked',$source)
                    ? min($provider,max(0,-$this->journal->balance($scope,'L_PROVIDER_PENDING',$owner,$use['currency'],$use['source_receipt_id']))) : 0;
                if ($pending) $lines[] = ['account'=>'L_PROVIDER_PENDING','owner'=>$owner,'side'=>'debit','amount_minor'=>$pending] + array_replace($base,['location'=>'credit:pending']);
                $provider-=$pending;
                $available = min($provider, max(0, -$this->journal->balance($scope, 'L_PROVIDER_AVAILABLE', $owner, $use['currency'])));
                if ($available) $lines[] = ['account'=>'L_PROVIDER_AVAILABLE','owner'=>$owner,'side'=>'debit','amount_minor'=>$available] + $base;
                $debt = $provider-$available;
                if ($debt && !$guaranteed) throw new DomainException('Provider debt recovery must be reconciled before restoring spendable credit.');
                if ($debt) $lines[]=['account'=>'D_PROVIDER','owner'=>$owner,'side'=>'debit','amount_minor'=>$debt]+$base;
            }
            $recovery = min($use['amount_minor'], max(0, $this->journal->balance($scope, 'D_CUSTOMER_CREDIT', $host, $use['currency'], $use['source_receipt_id'])));
            if ($recovery) $lines[] = ['account'=>'D_CUSTOMER_CREDIT','owner'=>$host,'side'=>'credit','amount_minor'=>$recovery] + $base;
            if ($use['amount_minor']>$recovery) $lines[] = ['account'=>'L_CUSTOMER_CREDIT','owner'=>$host,'side'=>'credit','amount_minor'=>$use['amount_minor']-$recovery] + $base;
            $event = $this->journal->post($scope, ['movement_id'=>$id,'purpose'=>'booking_credit_returned','allocation_id'=>$use['source_receipt_id'],
                'actor'=>'system:saved-credit-use','reason'=>'Booking credit returned at its original backing and fee allocation','occurred_at'=>$proof['occurred_at'],
                'source'=>['spend_event_id'=>$spent->id,'proof'=>$proof]], $lines);
            if ($debt) DB::table('accounting_debts')->insert(['scope_id'=>$scope,'debt_key'=>'credit-return-advance:'.$id,'owner'=>$owner,'currency'=>$use['currency'],'amount_minor'=>$debt,'provisional'=>false,'due_at'=>\Carbon\CarbonImmutable::parse($proof['occurred_at'])->utc(),'event_id'=>$event]);
            return $event;
        });
    }

    private function find(int $scope, string $id, string $purpose): ?object
    {
        return DB::table('accounting_events')->where('scope_id',$scope)->where('movement_id',$id)->where('purpose',$purpose)->first();
    }
}
