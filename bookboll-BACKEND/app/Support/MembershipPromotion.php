<?php

namespace App\Support;

use App\Models\{ClassProgram, MembershipCollection, Promocode, PromocodeRedemption, User};
use Illuminate\Support\Facades\DB;

/** First-payment discounts with a durable usage hold until Stripe resolves checkout. */
final class MembershipPromotion
{
    public static function quote(ClassProgram $program, array $quote, ?User $customer, ?string $code, string $channel, bool $lock = false): array
    {
        if (!trim((string)$code)) return $quote;
        abort_unless($customer, 401, 'Sign in to apply a promo code.');
        abort_if($quote['start_trial'] || $quote['first_amount'] !== $quote['regular_amount'] || $quote['offer_cycles']
            || isset($quote['package_months']), 422, 'Promo codes cannot be combined with a trial, introductory offer or package price.');
        $promo = Promocode::where('code',strtoupper(trim($code)))->when($lock,fn($q)=>$q->lockForUpdate())->first();
        abort_unless($promo && !$promo->is_gift_card_promocode && !$promo->comeback_booking_id
            && in_array($promo->applicable_to ?: 'all',['all','program'],true)
            && (!$promo->program_ids || in_array($program->id,array_map('intval',$promo->program_ids),true))
            && BookingPromotion::allowsSurface($promo,$channel), 422, 'This promo code is not available for this membership.');
        $check = clone $promo;
        $check->applicable_to = 'all';
        abort_if($promo->currency && strtoupper($promo->currency)!==$quote['currency'],422,'This code uses a different currency.');
        $check->currency = null; // Membership currency comes from its plan, not the venue's booking currency.
        $business = MembershipListingPolicy::business($program);
        $owner = ['operator'=>$business ? 'provider':'bookboll','business_id'=>$business?->id,'owner_user_id'=>$business?->owner_id];
        $providerOwners = $promo->owner_user_ids ?: ($promo->owner_user_id ? [$promo->owner_user_id] : []);
        abort_if(($promo->recipient === 'provider' && (!$business || !$providerOwners))
            || ($providerOwners && !in_array((int)$business?->owner_id,array_map('intval',$providerOwners),true))
            || ($promo->funding_snapshot && ($promo->funding_snapshot['owner'] ?? null) !== $owner),422,'This code belongs to another membership business.');
        // These restrictions use the membership operator, which may differ from its venue.
        $check->recipient = 'admin';
        $check->owner_user_id = null;
        $check->owner_user_ids = null;
        $check->funding_snapshot = null;
        $fees = CommissionPolicy::membershipRate($program,$channel,$business);
        $gross = Money::toMinor($quote['first_amount'],$quote['currency']);
        $parts = PromotionAllocation::quote($gross,PromotionAllocation::discountMinor($promo,$gross,$quote['currency']),
            $business ? $fees['rate'] : 0,!$business,BookingPromotion::platformFunded($promo));
        abort_unless($parts['discount_minor'] > 0 && $parts['customer_minor'] > 0,422,'This promo code does not apply to this membership price.');
        $snapshot = $parts + ['code'=>$promo->code,'promocode_id'=>$promo->id,'currency'=>$quote['currency'],
            'recipient'=>$parts['funded_by'],'funding_business_id'=>$parts['funded_by']==='provider'?$business?->id:null,
            'funding_name'=>$parts['funded_by']==='provider'?$business?->name:'Bookboll',
            'owner'=>$owner,'discount'=>Money::toMajor($parts['discount_minor'],$quote['currency']),
            'fee_source'=>$fees['source'],'first_payment_only'=>true];
        $fingerprint = hash('sha256',json_encode([$quote['fingerprint'],$snapshot],JSON_THROW_ON_ERROR));
        // Requoting the customer's still-open checkout must not consume its hold twice.
        $reusable = MembershipCollection::where('customer_id',$customer->id)->where('program_id',$program->id)
            ->where('plan_id',$quote['plan_id'])->where('status','open')->latest('id')->value('id');
        $held = DB::table('membership_promotion_reservations as r')->join('membership_collections as c','c.id','=','r.collection_id')
            ->where('r.promocode_id',$promo->id)->where('r.user_id',$customer->id)->where('r.status','held')
            ->where('c.id',$reusable)
            ->where('c.channel',$channel)->where(fn ($q) => $q->where('c.terms->sale_quote->fingerprint',$fingerprint)
                ->orWhere('c.terms->sale_quote->pre_tax_fingerprint',$fingerprint))->exists();
        if ($held) {
            $check->used_count = max(0,(int)$check->used_count-1);
            $uses = $check->used_by_users ?? [];
            $uses[$customer->id] = max(0,(int)($uses[$customer->id] ?? 0)-1);
            $check->used_by_users = $uses;
        }
        abort_unless($check->isValidForOrder($quote['first_amount'],$customer->id,'online',$program->venue_id,null),422,'This promo code is not available for this membership.');
        if ($promo->audience === 'new') abort_if(MembershipCollection::where('customer_id',$customer->id)
            ->whereIn('status',['paid','settling','subscribed'])->exists(),422,'This code is for new customers.');
        $quote['promotion_snapshot'] = $snapshot;
        $quote['first_amount'] = $quote['amount_due_today'] = Money::toMajor($parts['customer_minor'],$quote['currency']);
        if ($quote['minimum_total'] !== null) $quote['minimum_total'] -= $snapshot['discount'];
        if (in_array($quote['interval'],['weekly','monthly','yearly'],true)) $quote['offer_cycles'] = 1;
        $quote['fingerprint'] = $fingerprint;
        return $quote;
    }

    /** Called inside the locked purchase transaction, after its quote was verified. */
    public static function reserve(MembershipCollection $order): void
    {
        $snapshot = $order->terms['promotion_snapshot'] ?? null;
        if (!$snapshot) return;
        $promo = Promocode::whereKey($snapshot['promocode_id'])->lockForUpdate()->firstOrFail();
        if (DB::table('membership_promotion_reservations')->where('collection_id',$order->id)->exists()) return;
        $promo->incrementUsage($order->customer_id);
        DB::table('membership_promotion_reservations')->insert(['promocode_id'=>$promo->id,'collection_id'=>$order->id,
            'user_id'=>$order->customer_id,'status'=>'held','created_at'=>now(),'updated_at'=>now()]);
    }

    public static function redeem(MembershipCollection $order, int $paymentId): void
    {
        $snapshot = $order->terms['promotion_snapshot'] ?? null;
        if (!$snapshot) return;
        $source = $order->contract_id ?: $order->id;
        $reservation = DB::table('membership_promotion_reservations')->where('collection_id',$source)->lockForUpdate()->first();
        abort_unless($reservation && in_array($reservation->status,['held','redeemed'],true),409,'The membership discount reservation needs review.');
        if ($reservation->status === 'redeemed') {
            abort_unless((int)$reservation->payment_id === $paymentId,409,'This membership discount already belongs to another payment.');
            return;
        }
        DB::table('membership_promotion_reservations')->where('id',$reservation->id)->update(['status'=>'redeemed','payment_id'=>$paymentId,'updated_at'=>now()]);
        $customer = User::findOrFail($order->customer_id);
        PromocodeRedemption::create(['promocode_id'=>$snapshot['promocode_id'],'code'=>$snapshot['code'],
            'source_type'=>'membership','source_id'=>$source,'customer_email'=>$customer->email,'customer_name'=>$customer->name,
            'order_amount'=>Money::toMajor($snapshot['original_minor'],$snapshot['currency']),'discount_amount'=>$snapshot['discount'],
            'currency'=>$snapshot['currency'],'recipient'=>$snapshot['funded_by'],'redeemed_at'=>now()]);
    }

    /** Never called for a timeout: only a checkout proven expired/void may free its usage. */
    public static function releaseExpired(MembershipCollection $order): void
    {
        DB::transaction(function () use ($order) {
            $order = MembershipCollection::whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($order->status !== 'expired') return;
            $reservation = DB::table('membership_promotion_reservations')->where('collection_id',$order->id)->lockForUpdate()->first();
            if (!$reservation || $reservation->status !== 'held') return;
            $promo = Promocode::whereKey($reservation->promocode_id)->lockForUpdate()->firstOrFail();
            $promo->decrementUsage($reservation->user_id);
            DB::table('membership_promotion_reservations')->where('id',$reservation->id)->update(['status'=>'released','updated_at'=>now()]);
        },3);
    }
}
