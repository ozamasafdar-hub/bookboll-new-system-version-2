<?php

namespace App\Support;

use App\Events\AdminAppRefresh;
use App\Models\User;
use App\Models\Venue;
use App\Notifications\AdminAlert;
use Illuminate\Support\Facades\Log;

/**
 * Raise a dashboard-bell notification.
 *
 * Every method stores the notification and pushes a live refresh over Pusher, so
 * the bell updates without a reload. All of it is best-effort — a notification
 * must never break the action that triggered it.
 */
class AdminAlerts
{
    /** Bookboll staff who should see platform-wide alerts. */
    private const PLATFORM_ROLES = ['super_admin', 'admin', 'country_admin', 'platform_staff'];

    /**
     * Send to specific users.
     *
     * `$event` names the personal preference this alert answers to (see
     * ProviderNotifications::EVENTS). Each recipient is checked separately —
     * two people on one business choose differently. An alert with no event,
     * or an event nobody listed, is always delivered: silence must never be
     * what happens by accident.
     */
    public static function toUsers($users, string $kind, string $tone, string $title, string $sub = '', string $link = '/admin', ?string $event = null): void
    {
        try {
            foreach (collect($users)->filter() as $user) {
                if (in_array($kind,['approval','provider'],true) && AccessScope::isPlatform($user)
                    && !($user->notification_preferences['platform_'.$kind] ?? true)) continue;
                if ($user->status !== User::ACTIVE ||
                    ($kind === 'wallet' && !$user->hasCapability(Capabilities::VIEW_WALLET)) ||
                    ! ProviderNotifications::allows($user, $event)) {
                    continue;
                }
                $user->notify(new AdminAlert($kind, $tone, $title, $sub, $link));
                broadcast(new AdminAppRefresh((int) $user->id, ['reason' => 'notification']));
            }
        } catch (\Throwable $e) {
            Log::error('AdminAlerts failed: '.$e->getMessage(), ['title' => $title]);
        }
    }

    /** Send to one user id (the provider owner, a staff member, …). */
    public static function toUser(?int $userId, string $kind, string $tone, string $title, string $sub = '', string $link = '/admin', ?string $event = null): void
    {
        if (! $userId) {
            return;
        }

        self::toUsers(User::where('id', $userId)->get(), $kind, $tone, $title, $sub, $link, $event);
    }

    /** Send to Bookboll staff — country admins only for their own countries. */
    public static function toPlatform(string $kind, string $tone, string $title, string $sub = '', string $link = '/approvals', ?int $countryId = null): void
    {
        if (in_array($kind,['provider','approval'],true) && str_starts_with($link,'/approvals?')) {
            parse_str(parse_url($link,PHP_URL_QUERY),$args);
            rescue(fn()=>\App\Services\PlatformActions::submission($args['type'],(int)$args['review']));
            return;
        }
        self::toUsers(self::platformStaff($countryId), $kind, $tone, $title, $sub, $link);
    }

    /** Bookboll staff who should receive platform alerts for this country. */
    public static function platformStaff(?int $countryId = null)
    {
        return User::whereHas('roles', fn ($q) => $q->whereIn('name', self::PLATFORM_ROLES))
            ->get()
            ->filter(function (User $u) use ($countryId) {
                if ($u->status !== User::ACTIVE) return false;
                $countries = AccessScope::jurisdictionCountryIds($u);
                return $countries === null || ($countryId && in_array($countryId,$countries,true));
            });
    }

    /** Send to whoever owns the venue (their team sees it via the owner's feed). */
    public static function toVenueOwner(?int $venueId, string $kind, string $tone, string $title, string $sub = '', string $link = '/admin', ?string $event = null): void
    {
        if (! $venueId) {
            return;
        }

        self::toUser((int) Venue::where('id', $venueId)->value('owner_user_id') ?: null, $kind, $tone, $title, $sub, $link, $event);
    }
}
