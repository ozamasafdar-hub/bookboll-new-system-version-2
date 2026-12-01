<?php
namespace App\Services;

use App\Models\Payment;
use App\Models\StripeFeeReport;
use App\Support\Money;
use App\Support\PaymentRefundAccess;
use Illuminate\Support\Facades\Cache;

/** Authorizes every document download and keeps account-wide Stripe reports server-side. */
class StripeFeeEvidence
{
    public function __construct(private PaymentDetailService $details, private PaymentReportService $payments,
        private StripeProcessingFeeGateway $charges, private StripeFeeReportGateway $reports) {}

    public function payment($actor, int $id): Payment
    {
        $p=$this->details->find($actor,$id);
        abort_unless($p->processing_cost,404,'Stripe has not confirmed processing-cost details yet.');
        abort_unless(\App\Support\AccessScope::isPlatform($actor) || ($p->processing_cost['payer']??null)==='provider',404,
            'This processing cost is paid by Bookboll, not your business.');
        abort_if(($p->processing_cost['status']??'')==='confirmed' && ($p->processing_cost['source']??'')!=='Stripe Balance Transaction API',409,
            'This record uses simulated or unverified fees. Stripe fee evidence is available only for actual Stripe payment records.');
        return $p;
    }
    public function completeScope($actor, Payment $p): bool
    {
        if (!$p->charge_id) return false;
        $all=Payment::where('charge_id',$p->charge_id)->where('method','online')->whereIn('type',['full','remaining','deposit','commission'])->pluck('id');
        return $all->isNotEmpty() && $this->payments->authorizedQuery($actor)->whereIn('id',$all)->count()===$all->count();
    }
    public function fingerprint(Payment $p): string
    {
        $c=$p->processing_cost;
        return hash('sha256',json_encode([$p->charge_id,$c['balance_transaction_id']??null,$c['settlement_currency']??null,$c['stripe_fee_minor']??null]));
    }
    public function data($actor, Payment $p, bool $checkout = false): array
    {
        $cost=$p->processing_cost;
        $complete=$this->completeScope($actor,$p);
        $bookingCount=1;
        if ($checkout && $p->charge_id) {
            $payments=$this->payments->authorizedQuery($actor)->where('charge_id',$p->charge_id)->where('method','online')
                ->whereIn('type',['full','remaining','deposit','commission'])->get();
            $bookingCount=$payments->pluck('booking_id')->filter()->unique()->count();
            $verified=$payments->every(fn ($row) => ($row->processing_cost['status']??'')==='confirmed'
                && ($row->processing_cost['source']??'')==='Stripe Balance Transaction API'
                && ($row->processing_cost['balance_transaction_id']??null)===($cost['balance_transaction_id']??null)
                && ($row->processing_cost['settlement_currency']??null)===($cost['settlement_currency']??null));
            if ($verified) {
                foreach (['settlement_fee_minor','settlement_payment_minor','payment_amount_minor','amount_minor'] as $key)
                    $cost[$key]=$payments->sum(fn ($row) => (int)($row->processing_cost[$key]??0));
                $payers=$payments->map(fn ($row) => $row->processing_cost['payer']??null)->unique();
                $cost['payer']=$payers->count()===1?$payers->first():'mixed';
            } else $cost['status']='pending';
        }
        if (!$complete) foreach (['charge_amount_minor','settlement_amount_minor','stripe_fee_minor','stripe_net_minor','fee_details'] as $k) unset($cost[$k]);
        $rows=collect($cost['fee_details']??[]);
        $breakdown=$rows->isNotEmpty() && $rows->every(fn($r)=>strtoupper($r['currency']??'')===($cost['settlement_currency']??'') && isset($r['amount']))
            && $rows->sum('amount')===($cost['stripe_fee_minor']??null);
        $test=(bool)config('preview.enabled') || str_starts_with((string)config('services.stripe.secret'),'sk_test_');
        $admin=PaymentRefundAccess::allows($actor);
        $p->loadMissing('booking.listing','booking.venue');
        return ['payment_id'=>$checkout?($p->booking?->checkout_reference ?: $p->charge_id):$p->payment_id,'payment_record_id'=>$p->id,'payment_status'=>$p->status,'currency'=>$p->currency,
            'minor_factor'=>Money::factor($p->currency),'settlement_minor_factor'=>Money::factor($cost['settlement_currency']??$p->currency),
            'scope'=>$checkout?'checkout':'booking','booking_count'=>$bookingCount,
            'booking_ref'=>$checkout?null:$p->booking?->booking_id,'listing_name'=>$p->booking?->listing?->name,'venue_name'=>$p->booking?->venue?->name,
            'cost'=>$cost,'complete_charge_access'=>$complete,'breakdown_verified'=>$breakdown,'sandbox'=>$test,
            'statement'=>'Prepared by Bookboll from Stripe Balance Transaction API records. This is not a Stripe-issued receipt or tax invoice.',
            'allocation'=>$checkout ? 'One Stripe processing fee for the online payment across its bookings. Components below are included in that fee, not extra deductions. Access is restricted to your business records.' : 'This booking’s fee is part of the original online payment’s Stripe fee, not an additional charge. Booking-currency equivalents use the actual Stripe settlement ratio.',
            'report'=>$this->state($p,$complete),
            'stripe_payment_url'=>$admin ? 'https://dashboard.stripe.com/'.($test?'test/':'').'payments/'.rawurlencode($p->charge_id) : null,
            'stripe_invoices_url'=>$admin ? 'https://dashboard.stripe.com/'.($test?'test/':'').'settings/plans-and-fees/invoice-history' : null];
    }
    public function state(Payment $p, bool $complete): array
    {
        if (!$complete) return ['status'=>'restricted','message'=>'The original Stripe charge includes records outside your access. Your allocated cost is available in the statement.'];
        $r=StripeFeeReport::where('charge_id',$p->charge_id)->where('fingerprint',$this->fingerprint($p))->first();
        return $r ? ['status'=>$r->status,'message'=>$r->message,'report_id'=>$r->report_id,'checked_at'=>$r->checked_at?->toIso8601String(),
            'can_check'=>$r->status!=='ready' && (!$r->checked_at || $r->checked_at->lt(now()->subSeconds($r->status==='pending'?10:3600)))]
            : ['status'=>'not_requested','can_check'=>($p->processing_cost['status']??'')==='confirmed',
                'message'=>'Retrieve the fee rows for this charge directly from Stripe. Reports can take up to 96 hours to become available.'];
    }
    public function request($actor, int $id): array
    {
        $p=$this->payment($actor,$id);
        abort_unless($this->completeScope($actor,$p),403,'You cannot access the complete original Stripe charge.');
        abort_unless(($p->processing_cost['status']??'')==='confirmed',409,'Wait for Stripe to confirm the processing cost.');
        return Cache::lock('stripe-fee-report:'.$p->charge_id,90)->block(5,function() use($p) {
            $hash=$this->fingerprint($p);
            $r=StripeFeeReport::firstOrCreate(['charge_id'=>$p->charge_id],['fingerprint'=>$hash]);
            if ($r->fingerprint!==$hash) $r->update(['fingerprint'=>$hash,'status'=>'pending','report_id'=>null,'extracted_rows'=>null,'checked_at'=>null,'message'=>null]);
            if ($r->status==='ready' || ($r->checked_at && $r->checked_at->gt(now()->subSeconds($r->status==='pending'?10:3600)))) return $this->state($p,true);
            try {
                if (!$r->report_id) {
                    $charge=$this->charges->charge($p->charge_id);
                    abort_unless(($charge['balance_transaction']['id']??null)===($p->processing_cost['balance_transaction_id']??null),409,'The Stripe settlement reference changed.');
                    $r->livemode=(bool)($charge['livemode']??false);
                    $type=$this->reports->type();
                    abort_unless(($type['livemode']??false)===$r->livemode,409,'Stripe report mode does not match this payment.');
                    $at=(int)($charge['created']??0);
                    if (!$at || $at>=(int)($type['data_available_end']??0) || $at<(int)($type['data_available_start']??0)) {
                        $r->fill(['status'=>'waiting','message'=>'Stripe has not made this payment’s fee report available yet. Try again later.']);
                    } else {
                        // Use the transaction's UTC date, then filter by charge. Stripe's fee reporting timestamps
                        // need not be identical to the charge's creation second.
                        $day=(int)(floor($at/86400)*86400);
                        $start=max($day,(int)$type['data_available_start']);$end=min($day+86400,(int)$type['data_available_end']);
                        $run=$this->reports->start($start,$end,$p->processing_cost['settlement_currency'],'bookboll-fee-report-'.$r->id.'-'.$hash);
                        abort_unless(!empty($run['id']),409,'Stripe did not create the report.');
                        $r->report_id=$run['id'];$this->accept($r,$p,$run);
                    }
                } else $this->accept($r,$p,$this->reports->report($r->report_id));
            } catch (\Stripe\Exception\InvalidRequestException|\Stripe\Exception\PermissionException $e) {
                $r->fill(['status'=>'unavailable','message'=>$r->livemode===false ? 'Stripe has not made this fee report available in this sandbox. The API-based breakdown and Bookboll statement remain available.' : 'Stripe has not made the fee report available to this account. Bookboll can check access in Stripe.']);
            } catch (\Throwable $e) {
                $r->fill(['status'=>'retry','message'=>'The Stripe fee report could not be verified. Try again later. No fees or wallet balances were changed.']);
            }
            $r->checked_at=now();$r->save();
            return $this->state($p,true);
        });
    }
    private function accept(StripeFeeReport $r, Payment $p, array $run): void
    {
        abort_unless(($run['report_type']??'')===StripeFeeReportGateway::TYPE && ($run['livemode']??null)===$r->livemode,409,'Stripe returned a different report.');
        if (($run['status']??'')!=='succeeded') {
            $r->fill(['status'=>($run['status']??'')==='failed'?'unavailable':'pending','message'=>($run['status']??'')==='failed'?'Stripe could not produce this report.':'Stripe is preparing the report. Check again shortly.']);return;
        }
        $csv=$this->reports->contents($run['result']??[]);
        $rows=$this->extract($csv,$p);
        $r->fill(['status'=>'ready','extracted_rows'=>$rows,'message'=>'Fee rows retrieved from Stripe’s report and restricted to this original charge. This CSV extract is not a Stripe tax invoice.']);
    }
    public function extract(string $csv, Payment $p): array
    {
        abort_unless(strlen($csv)<=20*1024*1024,409,'Stripe report exceeds the supported size.');
        $f=fopen('php://temp','r+');fwrite($f,$csv);rewind($f);
        try {
            $header=fgetcsv($f,0,',','"','');
            abort_unless(is_array($header),409,'Stripe fee report is empty.');$header[0]=ltrim($header[0],"\xEF\xBB\xBF");
            $columns=['incurred_by','incurred_by_type','fee_description','amount','tax','currency','balance_transaction_id','fee_transaction_id','incurred_at'];
            abort_unless(!array_diff($columns,$header) && count($header)===count(array_unique($header)),409,'Stripe fee report columns are incomplete.');
            $rows=[];$sum=0;
            while (($row=fgetcsv($f,0,',','"',''))!==false) {
                if (count($row)!==count($header)) continue;
                $data=array_combine($header,$row);
                if ($data['incurred_by']!==$p->charge_id || $data['incurred_by_type']!=='charge') continue;
                abort_unless(strtoupper($data['currency'])===$p->processing_cost['settlement_currency'] && is_numeric($data['amount']) && ($data['tax']===''||is_numeric($data['tax'])),409,'Stripe fee currency or amount does not match.');
                $sum+=Money::toMinor($data['amount'],$data['currency'])+Money::toMinor($data['tax']?:0,$data['currency']);
                $rows[]=array_intersect_key($data,array_flip($columns));
            }
            abort_unless($rows && $sum===(int)$p->processing_cost['stripe_fee_minor'],409,'Stripe report totals do not match the recorded processing cost.');
            return $rows;
        } finally { fclose($f); }
    }
    public function reportRows($actor, int $id): array
    {
        $p=$this->payment($actor,$id);
        abort_unless($this->completeScope($actor,$p),403);
        $r=StripeFeeReport::where('charge_id',$p->charge_id)->where('fingerprint',$this->fingerprint($p))->where('status','ready')->first();
        abort_unless($r && $r->extracted_rows,404,'A verified Stripe fee report is not available yet.');
        return $r->extracted_rows;
    }
}
