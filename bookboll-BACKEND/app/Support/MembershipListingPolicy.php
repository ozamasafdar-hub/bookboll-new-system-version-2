<?php
namespace App\Support;

use App\Models\Business;
use App\Models\ClassProgram;

/** Advertising entitlement, independent of customer enrolments and provider wallets. */
class MembershipListingPolicy
{
    public const SOURCE = 'membership_listing';
    public static function business(ClassProgram $p): ?Business
    {
        if ($p->operator_type === 'bookboll') return null;
        if ($p->operator_type === 'provider') return $p->operating_business_id ? Business::find($p->operating_business_id) : null;
        $venue = $p->venue;
        // An explicit company operator must not fall back to a former program
        // owner's business after a reviewed venue reassignment.
        if ($venue?->operator_type === 'bookboll') return null;
        $owner = $p->mapped_owner_user_id ?: $p->owner_user_id;
        return $venue?->business_id ? Business::find($venue->business_id)
            : Business::forOwnerId(ctype_digit((string) $owner) ? (int) $owner : null);
    }
    public static function phone(ClassProgram $p): string { return trim((string) ($p->contact_phone ?: $p->venue?->phone)); }
    public static function phoneReady(ClassProgram $p): bool { return self::validPhone(self::phone($p)); }
    public static function validPhone(string $phone): bool { return preg_match('/^\+?[0-9 ()-]{7,40}$/', $phone) === 1 && strlen(preg_replace('/\D/', '', $phone)) >= 7; }
    public static function monthlyPrice(ClassProgram $p): float
    {
        return 0.0;
    }
    public static function websiteEntitled(ClassProgram $p): bool
    {
        return true;
    }
    public static function marketplaceEntitled(ClassProgram $p): bool
    {
        return true;
    }
    public static function acceptsDues(ClassProgram $p): bool
    {
        return $p->status === 'active' && !$p->is_draft
            && !in_array($p->eligibility_status, ['paused', 'ineligible'], true)
            && self::business($p)?->status !== Business::STATUS_SUSPENDED;
    }
    public static function matchesBrand(ClassProgram $p, ?string $brandOwner): bool
    {
        return $brandOwner === null || in_array($brandOwner, [(string) $p->owner_user_id, (string) $p->mapped_owner_user_id], true);
    }
    public static function visible(ClassProgram $p, ?string $brandOwner = null): bool
    {
        if (!self::acceptsDues($p)) return false;
        if ((float) $p->monthly_price <= 0 && !\App\Models\ProviderMemberPlan::where('program_id', $p->id)->where('active', true)->where('public_sale', true)->where('amount','>',0)->exists()) return false;
        if ($brandOwner !== null) {
            if (!self::matchesBrand($p, $brandOwner)) return false;
            return $p->show_on_provider_site && self::websiteEntitled($p);
        }
        return $p->show_on_marketplace && ($p->approval_status ?: 'approved') === 'approved' && self::marketplaceEntitled($p);
    }
    public static function requireOnlineEnrolment(ClassProgram $p): void
    {
        abort_if($p->call_to_subscribe, 409, 'Call the provider to subscribe to this membership.');
    }

    public static function scope($query, $user)
    {
        $venues = AccessScope::allowedVenueIds($user);
        if ($venues !== null) $query->whereIn('id', AccessScope::scopedProgramIds($user, $venues));
        if ($user && !AccessScope::isPlatform($user)) {
            $business=AccessScope::businessId($user);
            $query->where(fn($q)=>$q->whereNull('operator_type')->orWhere(fn($w)=>$w->where('operator_type','provider')->where('operating_business_id',$business ?: -1)));
        }
        return $query;
    }
    public static function retired()
    {
        return sendError('Use the membership listing to enrol online.', ['membership_model' => 'online_enrolment'], 410);
    }
}
