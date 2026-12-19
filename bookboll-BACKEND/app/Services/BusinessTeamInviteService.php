<?php

namespace App\Services;

use App\Models\{Business, BusinessMembership, User};
use App\Support\{AccessScope, RoleGrantGuard};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class BusinessTeamInviteService
{
    public function options(Request $request, int $id)
    {
        return sendSuccess('Invitation options', \App\Support\BusinessTeamAccess::options($request->user(), Business::findOrFail($id)));
    }

    public function invite(Request $request, int $id)
    {
        $business = Business::findOrFail($id);
        $actor = $request->user();
        if (AccessScope::isProviderScoped($actor)) {
            abort_unless(AccessScope::businessId($actor) === $business->id, 403);
        } elseif (!AccessScope::isGlobal($actor)) {
            $countries = AccessScope::jurisdictionCountryIds($actor);
            abort_if($countries !== null && !in_array((int) $business->country_id, $countries, true), 403);
        }
        abort_unless(RoleGrantGuard::mayGrant($actor,(string)$request->input('role')),403);
        $data = \App\Support\BusinessTeamAccess::validate($request, \App\Support\BusinessTeamAccess::options($actor, $business));
        $request->merge(['assigned_location_ids'=>$data['location_ids']]);
        \App\Support\ProviderTeamScope::validate($request,null,$business);
        abort_unless(RoleGrantGuard::mayGrant($actor, $data['role']), 403);
        $user = DB::transaction(function () use ($business, $data, $actor, $request) {
            $business = Business::whereKey($business->id)->lockForUpdate()->firstOrFail();
            $data = \App\Support\BusinessTeamAccess::validate($request, \App\Support\BusinessTeamAccess::options($actor, $business));
            $ownerId = $business->owner_id ?: $business->activeMemberships()->whereIn('role', BusinessMembership::MANAGING_ROLES)->value('user_id');
            abort_if($data['role'] !== 'provider_admin' && !$ownerId,422,'Invite or assign the business owner before adding its staff.');

            $user = User::create([
                'name' => trim($data['name']), 'email' => strtolower($data['email']), 'phone'=>$data['phone'] ?? null,
                'password' => Str::random(48), 'status' => $data['status'] ?? User::ACTIVE,
                'custom_permissions' => $data['permissions'],
                'assigned_location_ids' => $data['location_ids'] ?: null,
                'assigned_listing_ids'=>$data['assigned_listing_ids']??[], 'assigned_program_ids'=>$data['assigned_program_ids']??[],
                'country_id' => $business->country_id,
                'owner_user_id' => $data['role'] === 'provider_admin' ? null : \App\Support\BusinessMembershipSync::ownerUserIdForBusiness($business->id),
            ]);
            $user->assignRole($data['role']);
            BusinessMembership::create([
                'business_id' => $business->id, 'user_id' => $user->id,
                'role' => $data['role'] === 'provider_admin' ? BusinessMembership::ROLE_OWNER : $data['role'],
                'scope' => $data['location_ids'] ? 'selected' : 'all', 'location_ids' => $data['location_ids'] ?: null,
                'status' => BusinessMembership::STATUS_ACTIVE,
                'version' => 1, 'created_by' => $actor->id,
            ]);
            if ($data['role'] === 'provider_admin') \App\Support\BusinessOwnership::initialize($business, $user);
            \App\Support\AccountAdministration::audit($request, 'business.member_invited', 'business', $business->id, ['user_id'=>$user->id,'role'=>$data['role'],'primary_owner_id'=>$business->owner_id]);
            app(NotificationOutbox::class)->service('team_invite','team_access',$user->id,'1',$user->id,$business->id);
            return $user;
        });
        $delivery = config('preview.workspace') || config('preview.enabled') ? 'preview' : 'queued';
        return sendSuccess('Business team member created', ['user_id' => $user->id, 'business_id' => $business->id, 'delivery' => $delivery]);
    }
}
