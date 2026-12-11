<?php
namespace App\Support;

use App\Models\{Business,Listing,User};
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Provider delegation can only narrow an actor's business and record access. */
final class ProviderTeamScope
{
    public static function contains(User $actor, User $target): bool
    {
        if (AccessScope::businessId($actor)!==AccessScope::businessId($target)) return false;
        foreach (['pinnedVenueIds','pinnedListingIds','pinnedProgramIds'] as $method) {
            $limit=AccessScope::$method($actor); $requested=AccessScope::$method($target);
            if ($limit && (!$requested || array_diff($requested,$limit))) return false;
        }
        return !array_diff($target->capabilities(),$actor->capabilities());
    }

    public static function validate(Request $request, ?User $target=null, ?Business $business=null): void
    {
        $actor=$request->user();
        $role=$request->input('role',$target?RoleGrantGuard::primaryTeamRole($target):'');
        if (!in_array($role,Capabilities::providerRoles(),true)) return;
        $business??=$target?AccessScope::business($target):AccessScope::business($actor);
        if (!$business && $request->filled('owner_user_id')) $business=Business::forOwnerId((int)$request->owner_user_id);
        if (!$business) return; // Owner creation is handled by the business ownership flow.
        $venues=TeamDirectory::venues($actor);
        $owner=BusinessMembershipSync::ownerUserIdForBusiness($business->id);
        $venues->where(fn($q)=>$q->where('business_id',$business->id)->when($owner,fn($q)=>$q->orWhere(fn($l)=>$l->whereNull('business_id')->where('owner_user_id',$owner))));
        $venueIds=$venues->pluck('id')->map(fn($id)=>(int)$id)->all();
        $selected=(array)$request->input('assigned_location_ids',$request->input('venues',$target?AccessScope::pinnedVenueIds($target):[]));
        if ($selected) $venueIds=array_values(array_intersect($venueIds,array_map('intval',$selected)));
        $listingIds=Listing::whereIn('venue_id',$venueIds)->pluck('id')->map(fn($id)=>(int)$id)->all();
        $programIds=AccessScope::scopedProgramIds($actor,$venueIds);
        $programIds=\App\Models\ClassProgram::whereIn('id',$programIds)->where(function($q) use($venueIds,$selected,$actor) {
            $q->whereIn('venue_id',$venueIds);
            if (!$selected && !AccessScope::pinnedVenueIds($actor)) $q->orWhereNull('venue_id');
        })->pluck('id')->map(fn($id)=>(int)$id)->all();
        // A platform administrator's program query can include several businesses.
        $businessUser=$business->activeMemberships()->whereIn('role',['owner','provider_admin'])->first()?->user;
        if ($businessUser) $programIds=array_values(array_intersect($programIds,AccessScope::scopedProgramIds($businessUser,$venueIds)));
        foreach (['assigned_listing_ids'=>[$listingIds,'pinnedListingIds'],'assigned_program_ids'=>[$programIds,'pinnedProgramIds']] as $field=>[$allowed,$method]) {
            $ids=array_values(array_unique(array_map('intval',(array)$request->input($field,$target?AccessScope::$method($target):[]))));
            $limit=AccessScope::isProviderScoped($actor)?AccessScope::$method($actor):[];
            if (array_diff($ids,$allowed) || ($limit && (!$ids || array_diff($ids,$limit)))) {
                throw ValidationException::withMessages([$field=>'Select only records in this business, selected venues and your own assigned access.']);
            }
        }
    }

    public static function validatePermissions(Request $request,string $role, string $field='custom_permissions'): void
    {
        $actor=$request->user();
        if (!AccessScope::isProviderScoped($actor) || $role==='provider_admin') return;
        $revoke=(array)$request->input("$field.revoke",[]);
        $effective=array_diff(array_merge(Capabilities::roleMap()[$role]??[],(array)$request->input("$field.grant",[])),$revoke);
        if (array_diff($effective,$actor->capabilities())) throw ValidationException::withMessages([$field=>'You cannot grant permissions beyond your own access. Revoke those permissions or ask an owner.']);
    }
}
