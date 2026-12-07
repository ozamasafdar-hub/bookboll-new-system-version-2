<?php
namespace App\Services;

use App\Models\{Payment,User};
use App\Support\{Money,StripeMinimumCharge};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Internal price quote, not a new Stripe conversion or a bank FX trade. */
final class CustomerCreditQuote
{
    public function rate(string $currency): array
    {
        if ($currency==='AUD') return ['numerator'=>1,'denominator'=>1,'source'=>'same_currency','as_of'=>now()->toIso8601String()];
        $p=Payment::where('currency',$currency)->where('method','online')->where('processing_cost->status','confirmed')
            ->where('processing_cost->settlement_currency','AUD')->whereBetween('paid_at',[now()->subHours(72),now()])
            ->whereNotNull('charge_id')->orderByDesc('paid_at')->orderByDesc('id')->first();
        $a=(int)($p?->processing_cost['settlement_payment_minor']??0); $b=$p?Money::toMinor($p->amount,$currency):0;
        abort_unless($a>0 && $b>0,422,'A recent verified conversion rate is unavailable for this currency. You can pay online instead.');
        return ['numerator'=>$a,'denominator'=>$b,'source'=>'recent_stripe_settlement_reference','payment_id'=>$p->id,
            'as_of'=>$p->paid_at->toIso8601String(),'description'=>'Reference rate from a recent settled payment; this booking does not create a Stripe currency conversion.'];
    }

    public function create(User $user,string $currency,int $due): array
    {
        $rate=$this->rate($currency); $a=$rate['numerator'];$b=$rate['denominator'];
        $balance=collect(app(CustomerBookingCredit::class)->statement($user)['balances'])->firstWhere('currency',$currency);
        $available=(int)($balance['available_minor']??0);
        abort_unless($available>0,422,'No available credit in this booking currency. Credit can only pay bookings in the same currency.');
        $native=min($due,$available);
        if ($native<$due) {
            $floor=Money::toMinor(StripeMinimumCharge::floorFor($currency)??0.01,$currency);
            $native=min($native,max(0,$due-$floor));
        }
        $aud=$native?intdiv($native*$a+$b-1,$b):0;
        $id=(string)Str::uuid();$expiry=now()->addMinutes(15);
        DB::table('customer_credit_quotes')->insert(['id'=>$id,'user_id'=>$user->id,'currency'=>$currency,'due_minor'=>$due,
            'native_minor'=>$native,'aud_minor'=>$aud,'rate'=>json_encode($rate),'expires_at'=>$expiry,'created_at'=>now(),'updated_at'=>now()]);
        return ['id'=>$id,'currency'=>$currency,'due_minor'=>$due,'native_minor'=>$native,'native_amount'=>Money::toMajor($native,$currency),
            'aud_minor'=>$aud,'rate'=>$rate,'expires_at'=>$expiry->toIso8601String(),'available_native_minor'=>$available,'currency_policy'=>'same_currency'];
    }
}
