<?php

namespace App\Support;

use App\Models\Business;
use App\Models\User;
use App\Models\Venue;

final class BusinessPaymentPolicy
{
    public static function platformAdmin(User $actor): bool
    {
        return AccessScope::isGlobal($actor) && !AccessScope::isProviderScoped($actor)
            && !AccessScope::businessId($actor) && !AccessScope::ownerUserId($actor);
    }

    private static function business(?Venue $venue): ?Business
    {
        return $venue?->business_id ? Business::find($venue->business_id) : Business::forOwnerId($venue?->owner_user_id);
    }

    public static function canChoose(User $actor, ?Venue $venue): bool
    {
        if (self::platformAdmin($actor)) return true;
        $business = self::business($venue);
        return self::delegated($actor, $business);
    }

    private static function delegated(User $actor, ?Business $business): bool
    {
        return $business && $business->allow_optional_online_payment && AccessScope::managedBusiness($actor)?->is($business);
    }

    public static function isOffline(?string $authority, ?Venue $venue): bool
    {
        if ($authority === 'platform') return true;
        if (!$authority) return false;
        $business = self::business($venue);
        return $business && (string) $business->id === $authority && $business->allow_optional_online_payment;
    }

    public static function authority(User $actor, ?Venue $venue, bool $offline, ?string $previous): ?string
    {
        if (self::platformAdmin($actor)) {
            return $offline ? (self::isOffline($previous, $venue) ? $previous : 'platform') : null;
        }
        // Serialize delegated writes with revocation, which clears delegated choices.
        $business = self::business($venue);
        $business = $business ? Business::lockForUpdate()->find($business->id) : null;
        abort_unless(self::delegated($actor, $business), 403, 'Bookboll must allow this business to choose its listing payment methods.');
        if (!$offline) return null;
        return $previous === 'platform' ? 'platform' : (string) $business->id;
    }
}
