<?php

namespace App\Support;

use App\Models\{BusinessMembership, User};

final class ProviderTaxAccess
{
    public static function businessId(User $user): ?int
    {
        if ($user->status !== User::ACTIVE || AccessScope::isPlatform($user)
            || !AccessScope::isProviderScoped($user) || !$user->hasCapability(Capabilities::MANAGE_TAXES)
            || AccessScope::pinnedVenueIds($user) || AccessScope::pinnedListingIds($user)
            || AccessScope::pinnedProgramIds($user)) {
            return null;
        }

        // A selected scope with zero remaining venues must still be restricted.
        $memberships = BusinessMembership::where('user_id', $user->id);
        $active = (clone $memberships)->active()->get();
        if ($active->isEmpty()) {
            return $memberships->exists() ? null : AccessScope::businessId($user);
        }

        return $active->count() === 1 && $active->first()->scope === 'all'
            ? (int) $active->first()->business_id : null;
    }
}
