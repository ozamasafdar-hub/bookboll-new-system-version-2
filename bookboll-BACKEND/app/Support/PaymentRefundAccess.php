<?php
namespace App\Support;

use App\Models\User;

/** Refund authority is explicit; generic provider edit permissions never grant it. */
final class PaymentRefundAccess
{
    public static function allows(?User $actor): bool
    {
        // Existing callers also guard payment corrections and processor reports.
        // Those platform privileges are deliberately not widened by refunds.
        return self::platform($actor);
    }

    public static function canRefund(?User $actor): bool
    {
        return !BusinessSupport::session() && (self::platform($actor) || (bool) AccessScope::managedBusiness($actor));
    }

    public static function platform(?User $actor): bool
    {
        return $actor && $actor->hasAnyRole(['super_admin', 'admin'])
            && !AccessScope::isProviderScoped($actor)
            && !$actor->owner_user_id && !AccessScope::businessId($actor);
    }
}
