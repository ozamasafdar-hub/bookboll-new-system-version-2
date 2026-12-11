<?php

namespace App\Support;

use App\Models\User;

/**
 * Who may hand out which role.
 *
 * `capability:manage_team` answers "may this person administer a team at all";
 * it does not answer "may this person create a SUPER ADMIN". Without that second
 * question a provider's own manager — who legitimately holds manage_team so they
 * can invite staff — could grant themselves the whole platform.
 *
 * The ladder, mirroring how the dashboard's RoleSelect offers roles:
 *   • global roles (super_admin, admin) may only be granted by a global role;
 *   • platform roles may only be granted by a global role;
 *   • provider roles may be granted by a global role, or by a provider-side
 *     manager holding manage_team (for their own business).
 *
 * Nobody may edit or delete an account that outranks them, and nobody may
 * delete themselves.
 */
class RoleGrantGuard
{
    /** Rank: higher wins. Used only for "may I touch this account". */
    protected static function rank(string $role): int
    {
        return match ($role) {
            'super_admin'                      => 100,
            'admin'                            => 90,
            'country_admin' => 90,
            'platform_staff' => 70,
            'platform_viewer','data_room' => 60,
            'provider_admin'                   => 50,
            'facility_admin'                   => 40,
            'provider_supervisor'              => 35,
            'staff', 'senior_employee'         => 30,
            'junior_employee'                  => 20,
            'provider_viewer', 'guard'         => 10,
            default                            => 0,
        };
    }

    /** The strongest role an account holds. */
    public static function rankOf(?User $user): int
    {
        if (! $user) {
            return 0;
        }

        return $user->roles->reduce(fn ($carry, $r) => max($carry, self::rank($r->name)), 0);
    }

    /** Use the same displayed team role when checking an access edit. */
    public static function primaryTeamRole(User $user): ?string
    {
        $roles = $user->getRoleNames()->all();
        foreach (array_merge(Capabilities::platformRoles(), Capabilities::providerRoles()) as $role) {
            if (in_array($role, $roles, true)) return $role;
        }
        return $roles[0] ?? null;
    }

    public static function mayGrant(?User $actor, string $role): bool
    {
        if (! $actor) {
            return false;
        }

        if (in_array($role,['super_admin','admin','country_admin'],true)) return AccountAdministration::isSuperAdmin($actor);
        $isGlobal = AccessScope::isGlobal($actor) && !AccessScope::isProviderScoped($actor) && !AccessScope::businessId($actor) && !$actor->owner_user_id;

        // Only a global admin creates global or platform-side accounts.
        if (in_array($role, Capabilities::platformRoles(), true)) {
            return AccountAdministration::isSuperAdmin($actor) || ($actor->hasAnyRole(['admin','country_admin']) && $actor->hasCapability(Capabilities::MANAGE_TEAM));
        }

        if ($role === 'provider_admin') {
            $business = AccessScope::business($actor);
            return AccountAdministration::isSuperAdmin($actor) || ($business && BusinessOwnership::mayManage($actor, $business));
        }
        if (in_array($role, Capabilities::providerRoles(), true)) {
            // A provider manager may staff their own business; never above themselves.
            return $isGlobal || self::rankOf($actor) > self::rank($role);
        }

        // Unknown / customer-side roles are not team roles.
        return false;
    }

    /** May $actor modify or delete $target? */
    public static function mayTouch(?User $actor, ?User $target): bool
    {
        if (! $actor || ! $target) {
            return false;
        }
        if ($businessId = AccessScope::businessId($actor)) {
            if (AccessScope::businessId($target) !== $businessId) return false;
        } elseif (AccessScope::isProviderScoped($actor)) {
            return false;
        }
        if ($actor->id === $target->id) return true;
        if ($target->hasAnyRole(['super_admin','admin','country_admin'])) return AccountAdministration::isSuperAdmin($actor);
        if (AccountAdministration::isSuperAdmin($actor)) return true;

        return AccessScope::isProviderScoped($actor) ? ($actor->hasRole('provider_admin') || self::rankOf($actor) > self::rankOf($target)) : self::rankOf($actor) >= self::rankOf($target);
    }

    /** Direct account edits and removals have the directory's jurisdiction. */
    public static function mayAdministerAccount(User $actor, User $target): bool
    {
        if (!self::mayTouch($actor, $target)) return false;
        if (AccessScope::businessId($actor)) return ProviderTeamScope::contains($actor,$target);
        if (AccessScope::isGlobal($actor)) return true;
        if ($target->hasAnyRole(Capabilities::platformRoles())) {
            if (!$actor->hasAnyRole(['admin','country_admin']) || $target->platform_scope_all) return false;
            return PlatformScope::contains($actor,$target);
        }
        if (!AccessScope::businessId($target)) return false;
        return TeamDirectory::scope(User::query(), $actor)->whereKey($target->id)->exists();
    }

    public static function denied(string $what = 'do that')
    {
        return sendError("You do not have permission to {$what}.", [], 403);
    }
}
