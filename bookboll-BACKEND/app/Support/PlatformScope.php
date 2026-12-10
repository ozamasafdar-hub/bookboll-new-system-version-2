<?php
namespace App\Support;

use App\Models\{Business,User,Venue};
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Each selected dimension narrows access; no selection means all locations. */
final class PlatformScope
{
    public static function ids($value): array {return array_values(array_unique(array_filter(array_map('intval',(array)$value),fn($id)=>$id>0)));}

    public static function hasNoAssignment(User $user): bool {
        foreach (['assigned_country_ids','assigned_city_ids','assigned_business_ids'] as $field) {
            if (self::ids($user->$field)) return false;
        }
        return !AccessScope::pinnedVenueIds($user);
    }

    public static function venues(User $u) {
        $q=Venue::query();
        if (AccessScope::isGlobal($u)) return $q;
        $countries=self::ids($u->assigned_country_ids);$cities=self::ids($u->assigned_city_ids);
        $businesses=self::ids($u->assigned_business_ids);$venues=AccessScope::pinnedVenueIds($u);
        if (!$countries && !$cities && !$businesses && !$venues) return $q->whereRaw('1=0');
        return $q->when($countries,fn($q)=>$q->where(fn($w)=>$w->whereIn('country_id',$countries)->orWhereIn('city_id',\Nnjeim\World\Models\City::whereIn('country_id',$countries)->select('id'))))
            ->when($cities,fn($q)=>$q->whereIn('city_id',$cities))
            ->when($businesses,fn($q)=>$q->where(fn($w)=>$w->whereIn('business_id',$businesses)->orWhere(fn($v)=>$v->whereNull('business_id')->whereIn('owner_user_id',Business::whereIn('id',$businesses)->select('owner_id')))))
            ->when($venues,fn($q)=>$q->whereIn('id',$venues));
    }

    /** Structural containment also covers venues created after the assignment. */
    public static function contains(User $actor, User $target): bool {
        if (AccessScope::isGlobal($actor)) return true;
        if ($target->platform_scope_all || self::hasNoAssignment($target)) return false;
        $own=AccessScope::allowedVenueIds($actor)??[];
        $pins=AccessScope::pinnedVenueIds($target);
        if ($pins) return !array_diff($pins,$own);
        $any=false;
        foreach (['assigned_country_ids','assigned_city_ids','assigned_business_ids'] as $field) {
            $required=self::ids($actor->$field);$selected=self::ids($target->$field);$any=$any || (bool)$selected;
            if (!$required) continue;
            if ($selected && !array_diff($selected,$required)) continue;
            if ($field==='assigned_country_ids' && ($cities=self::ids($target->assigned_city_ids)) && !\Nnjeim\World\Models\City::whereIn('id',$cities)->whereNotIn('country_id',$required)->exists()) continue;
            return false;
        }
        return $any && !AccessScope::pinnedVenueIds($actor);
    }

    public static function businesses(User $actor) {
        $q=Business::query();if(AccessScope::isGlobal($actor))return $q;
        $countries=self::ids($actor->assigned_country_ids);$cities=self::ids($actor->assigned_city_ids);$selected=self::ids($actor->assigned_business_ids);$pins=AccessScope::pinnedVenueIds($actor);
        if(!$countries&&!$cities&&!$selected&&!$pins)return $q->whereRaw('1=0');
        $venues=self::venues($actor)->pluck('id')->all();
        $inside=Venue::whereIn('id',$venues)->whereNotNull('business_id')->select('business_id');
        $outside=Venue::whereNotIn('id',$venues)->whereNotNull('business_id')->select('business_id');
        $q->when($countries,fn($q)=>$q->where(fn($w)=>$w->whereIn('country_id',$countries)->orWhere(fn($n)=>$n->whereNull('country_id')->whereIn('id',$inside))))
          ->when($selected,fn($q)=>$q->whereIn('id',$selected));
        if($cities||$pins)$q->whereIn('id',$inside);
        return $q->whereNotIn('id',$outside);
    }

    public static function assertVenueDestination(?User $actor, array $data, ?Venue $existing=null): void {
        if (!$actor || !AccessScope::isPlatform($actor) || AccessScope::isGlobal($actor)) return;
        $city=(int)($data['city_id']??$existing?->city_id);$country=(int)\Nnjeim\World\Models\City::whereKey($city)->value('country_id');
        $business=(int)($data['business_id']??$existing?->business_id);
        if (!$business && !empty($data['owner_user_id'])) $business=(int)Business::forOwnerId((int)$data['owner_user_id'])?->id;
        $countries=self::ids($actor->assigned_country_ids);$cities=self::ids($actor->assigned_city_ids);$businesses=self::ids($actor->assigned_business_ids);$pins=AccessScope::pinnedVenueIds($actor);
        abort_unless(($countries||$cities||$businesses||$pins) && (!$countries||in_array($country,$countries,true)) && (!$cities||in_array($city,$cities,true)) && (!$businesses||in_array($business,$businesses,true)) && (!$pins||($existing&&in_array((int)$existing->id,$pins,true))),403,'This venue is outside your assigned scope.');
        if(isset($data['country_id']))abort_unless((int)$data['country_id']===$country,422,'The selected city must belong to the selected country.');
    }

    public static function validate(Request $r, ?User $target=null): array {
        $role=$r->input('role',$target?RoleGrantGuard::primaryTeamRole($target):null);
        if (!in_array($role,Capabilities::platformRoles(),true)) return [];
        $d=$r->validate(['platform_scope_all'=>'sometimes|boolean','assigned_country_ids'=>'sometimes|array','assigned_country_ids.*'=>'integer|exists:countries,id',
            'assigned_city_ids'=>'sometimes|array','assigned_city_ids.*'=>'integer|exists:cities,id','assigned_business_ids'=>'sometimes|array','assigned_business_ids.*'=>'integer|exists:businesses,id']);
        $candidate=$target ? clone $target : new User();
        foreach(['platform_scope_all','assigned_country_ids','assigned_city_ids','assigned_business_ids','assigned_location_ids'] as $field) {
            if($r->has($field))$candidate->setAttribute($field,$r->input($field));
        }
        if($r->has('venues'))$candidate->assigned_location_ids=$r->input('venues');
        $actor=$r->user();
        if (!AccountAdministration::isSuperAdmin($actor)) {
            abort_if((bool)$candidate->platform_scope_all && (!$target?->platform_scope_all || !AccessScope::isGlobal($actor)),403,'Only Superadmin can assign entire-platform access.');
            $candidate->id=null; // Validate submitted pins without inheriting the old pivot assignment.
            if (!self::contains($actor,$candidate)) throw ValidationException::withMessages(['assigned_location_ids'=>'Choose an explicit assignment within your access. Retain your country, city and business limits when delegating.']);
            $base=Capabilities::roleMap()[$role]??[];
            $overrides=$r->input('custom_permissions',$candidate->custom_permissions??[]);
            $effective=array_diff(array_unique(array_merge($base,$overrides['grant']??[])),$overrides['revoke']??[]);
            if(array_diff($effective,$actor->capabilities()))throw ValidationException::withMessages(['custom_permissions'=>'This role grants powers you cannot delegate. Remove those permissions first.']);
        }
        return $d;
    }
}
