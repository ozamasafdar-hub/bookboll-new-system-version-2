<?php

namespace App\Support;

use App\Models\OnesignalSubscription;

/**
 * The two native apps, described once.
 *
 * Everything else that knows about the apps knows one slice of them — the
 * adoption table calls them customer/admin, OneSignal subscriptions use the
 * same words, API sessions carry the `from` header value, and the update
 * policy only exists for the Business app. The admin panel's Mobile Apps page
 * needs all of those side by side, so this is where they meet.
 *
 * Store identifiers are the published ones; the Business app's store LINKS
 * live in settings (see AdminAppUpdate) because the update screen sends people
 * there, and an admin may need to change them.
 */
final class MobileAppCatalog
{
    public const CUSTOMER = 'customer';

    public const ADMIN = 'admin';

    /** @return array<string, array<string, mixed>> keyed by the adoption/OneSignal app key */
    public static function all(): array
    {
        return [
            self::CUSTOMER => [
                'key'               => self::CUSTOMER,
                'name'              => 'Bookboll App',
                'audience'          => 'Customers',
                'description'       => 'Booking, memberships, events and communities for players.',
                'android_package'   => 'com.bookboll.app',
                'ios_bundle'        => 'com.bookboll.app',
                'android_store_url' => 'https://play.google.com/store/apps/details?id=com.bookboll.app',
                'ios_store_url'     => 'https://apps.apple.com/app/id6784857584',
                'surface'           => \MobileApps::CUSTOMER,
                'onesignal_app'     => OnesignalSubscription::APP_CUSTOMER,
                'has_update_policy' => false,
            ],
            self::ADMIN => [
                'key'               => self::ADMIN,
                'name'              => 'Bookboll Business',
                'audience'          => 'Providers and their staff',
                'description'       => 'Bookings, listings, memberships and payouts for the businesses on the platform.',
                'android_package'   => 'com.bookboll.bookbollAdminMobileApp',
                'ios_bundle'        => 'com.bookboll.bookbollAdminMobileApp',
                // Editable in settings; read there, not here.
                'android_store_url' => null,
                'ios_store_url'     => null,
                'surface'           => \MobileApps::ADMIN,
                'onesignal_app'     => OnesignalSubscription::APP_ADMIN,
                'has_update_policy' => true,
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function get(string $key): array
    {
        return self::all()[$key] ?? throw new \InvalidArgumentException("Unknown mobile app [{$key}].");
    }

    /** Are both halves of this app's OneSignal credentials present in config? */
    public static function pushConfigured(string $key): bool
    {
        $apps = (array) config('services.onesignal.apps', []);
        $app = (array) ($apps[$key] ?? []);

        return trim((string) ($app['app_id'] ?? '')) !== ''
            && trim((string) ($app['rest_api_key'] ?? '')) !== '';
    }
}
