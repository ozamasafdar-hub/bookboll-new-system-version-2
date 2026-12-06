<?php
namespace App\Support;
use App\Models\{ClassProgram,FinancialContract,ProviderMember};

/** Operational membership access does not imply ownership of its financial history. */
final class MembershipFinancialAccess
{
    public static function canOperate($actor,ProviderMember $member): bool {
        return $actor && MembershipListingPolicy::scope(ClassProgram::query(),$actor)->whereKey($member->program_id)->exists();
    }
    public static function canReadMoney($actor,ProviderMember $member): bool {
        if (!$actor) return false;
        if (AccessScope::isPlatform($actor)) return self::canOperate($actor,$member);
        if (!$actor->hasRole('provider_admin') && !self::canOperate($actor,$member)) return false;
        $contract=FinancialContract::where('subject_type','member')->where('subject_id',$member->id)->first();
        if (!$contract) return self::canOperate($actor,$member);
        $business=AccessScope::businessId($actor);
        $owner=MembershipContractOwner::effective($contract);
        return $business && ((int)($owner['business_id']??0)===$business || ($actor->hasRole('provider_admin')&&(int)$contract->original_business_id===$business));
    }
    public static function canCollect($actor,ProviderMember $member): bool {
        if (!self::canReadMoney($actor,$member)) return false;
        if (AccessScope::isPlatform($actor)) return true;
        $owner=MembershipContractOwner::snapshot($member);
        return ($owner['operator']??'')==='provider' && (int)($owner['business_id']??0)===(int)(AccessScope::businessId($actor)??-1);
    }
    public static function canRead($actor,ProviderMember $member): bool {return self::canOperate($actor,$member)||self::canReadMoney($actor,$member);}
    private static function historicIds($actor, bool $includeOriginal = true): array {
        if (!$actor || !($business=AccessScope::businessId($actor))) return [];
        return FinancialContract::where('subject_type','member')->where(fn($q)=>$q->where('original_business_id',$business)->orWhereHas('assignments',fn($a)=>$a->where('business_id',$business)->where('effective_at','<=',now())))
            ->get()->filter(fn($c)=>($includeOriginal&&$actor->hasRole('provider_admin')&&(int)$c->original_business_id===$business)||(int)(MembershipContractOwner::effective($c)['business_id']??0)===$business)->pluck('subject_id')->all();
    }
    public static function readQuery($actor) {
        $programs=MembershipListingPolicy::scope(ClassProgram::query(),$actor)->select('id');
        return ProviderMember::where(fn($q)=>$q->whereIn('program_id',$programs)->when($actor?->hasRole('provider_admin'),fn($w)=>$w->orWhereIn('id',self::historicIds($actor))));
    }
    public static function financeQuery($actor) {
        if (AccessScope::isPlatform($actor)) return self::readQuery($actor);
        $programs=MembershipListingPolicy::scope(ClassProgram::query(),$actor)->select('id');
        return self::readQuery($actor)->where(fn($q)=>$q->where(fn($w)=>$w->whereIn('program_id',$programs)->whereNotIn('id',FinancialContract::where('subject_type','member')->select('subject_id')))->orWhereIn('id',self::historicIds($actor)));
    }
    public static function collectionQuery($actor) {
        $query=self::financeQuery($actor);
        if (AccessScope::isPlatform($actor)) return $query;
        return $query->where(fn($q)=>$q->whereNotIn('id',FinancialContract::where('subject_type','member')->select('subject_id'))->orWhereIn('id',self::historicIds($actor,false)));
    }
}
