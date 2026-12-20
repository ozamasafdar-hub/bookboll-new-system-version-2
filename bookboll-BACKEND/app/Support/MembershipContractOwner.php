<?php
namespace App\Support;
use App\Models\{Business,FinancialContract,MembershipCollection,ProviderMember};

/** Outstanding instalments belong to the agreed contract, not today's venue operator. */
class MembershipContractOwner
{
    public static function snapshot(ProviderMember $member): array {
        if ($contract=FinancialContract::where('subject_type','member')->where('subject_id',$member->id)->first()) return self::effective($contract);
        $order=MembershipCollection::where('member_id',$member->id)->whereIn('status',['paid','subscribed','trial','settled'])->oldest('id')->first();
        if (!$order && $member->automatic_contract_id) $order=MembershipCollection::find($member->automatic_contract_id);
        $business=$order ? ($order->business_id ? Business::find($order->business_id) : null) : MembershipListingPolicy::business($member->program);
        $channel=$order?->channel ?? 'dashboard';
        return ['business_id'=>$order?->business_id ?? $business?->id,'operator'=>($order ? $order->business_id : $business?->id) ? 'provider':'bookboll',
            'business_name'=>$business?->name ?? 'Bookboll','platform_fee'=>$order?->terms['platform_fee'] ?? ($order && $order->status !== 'trial'
                ? ['rate'=>10.0, 'source'=>'historical']
                : CommissionPolicy::membershipRate($member->program,$channel,$business)),
            'offline_platform_fee'=>CommissionPolicy::membershipRate($member->program,'offline',$business),
            'fee_payer'=>($order ? $order->business_id : $business?->id)?'provider':'bookboll','source_order_id'=>$order?->id,'channel'=>$channel,'captured_at'=>now()->toIso8601String()];
    }
    public static function capture(ProviderMember $member): FinancialContract {
        $snapshot=self::snapshot($member);
        return FinancialContract::firstOrCreate(['subject_type'=>'member','subject_id'=>$member->id],['venue_id'=>$member->program?->venue_id,'original_business_id'=>$snapshot['business_id'],'original_operator'=>$snapshot['operator'],'snapshot'=>$snapshot,'created_at'=>now()]);
    }
    public static function effective(FinancialContract $contract, ?\DateTimeInterface $at = null): array {
        $assignment=$contract->assignments()->where('effective_at','<=',$at ?? now())->latest('version')->first();
        if (!$assignment) return $contract->snapshot+['contract_id'=>$contract->id,'ownership_version'=>1];
        $financial=$assignment->terms['financial_snapshot']??$contract->snapshot;
        // A service obligation handover does not by itself sell old receivables.
        if (($assignment->terms['scope']??'')!=='future_obligations') $financial=array_replace($financial,['business_id'=>$assignment->business_id,'operator'=>$assignment->operator]);
        return array_replace($financial,['contract_id'=>$contract->id,'ownership_version'=>$assignment->version,'handover_id'=>$assignment->handover_id,
            'responsible_business_id'=>$assignment->business_id,'responsible_operator'=>$assignment->operator]);
    }
}
