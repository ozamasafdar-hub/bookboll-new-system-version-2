<?php

namespace App\Support;

use App\Models\Setting;

/**
 * Whether a given build of the Bookboll Business app may still run.
 *
 * The app sends its platform and version on every launch; the answer comes
 * from the "Mobile app updates" rows in `settings`, which the admin panel
 * edits. Per platform, because Google Play and the App Store go live at
 * different times — bumping one minimum must not strand the other platform
 * on a store page that does not have the new version yet.
 *
 * Three answers. `required`: below the minimum, the app shows nothing but an
 * update screen. `optional`: at or above the minimum but below the latest, the
 * app offers an update once and carries on. `none`: nothing to do. The switch
 * `admin_app_updates_enabled` turns every answer into `none`, for the day a
 * release has to be pulled and nobody should be pushed towards it.
 */
final class AdminAppUpdate
{
    public const PLATFORMS = ['android', 'ios'];

    public const KEY_ENABLED = 'admin_app_updates_enabled';

    public const KEY_MESSAGE = 'admin_app_update_message';

    public const UPDATE_NONE = 'none';

    public const UPDATE_OPTIONAL = 'optional';

    public const UPDATE_REQUIRED = 'required';

    /** @return string[] every settings key this reads */
    public static function keys(): array
    {
        $keys = [self::KEY_ENABLED, self::KEY_MESSAGE];

        foreach (self::PLATFORMS as $platform) {
            $keys[] = "admin_app_{$platform}_min_version";
            $keys[] = "admin_app_{$platform}_latest_version";
            $keys[] = "admin_app_{$platform}_store_url";
        }

        return $keys;
    }

    /**
     * Everything the settings say, read in one query.
     *
     * @return array{enabled: bool, message: ?string, android: array, ios: array}
     */
    public static function settings(): array
    {
        $rows = Setting::query()->whereIn('key', self::keys())->pluck('value', 'key');

        $text = fn (string $key): ?string => trim((string) ($rows[$key] ?? '')) ?: null;

        $settings = [
            // Enabled unless someone has switched it off: a missing row must
            // not silently disable updates.
            'enabled' => ($rows[self::KEY_ENABLED] ?? '1') !== '0',
            'message' => $text(self::KEY_MESSAGE),
        ];

        foreach (self::PLATFORMS as $platform) {
            $settings[$platform] = [
                'min_version'    => $text("admin_app_{$platform}_min_version"),
                'latest_version' => $text("admin_app_{$platform}_latest_version"),
                'store_url'      => $text("admin_app_{$platform}_store_url"),
            ];
        }

        return $settings;
    }

    /**
     * What this build should do.
     *
     * @param  array|null  $settings  the result of settings(), when the caller already has it
     * @return array{platform: string, version: string, update: string, min_version: ?string, latest_version: ?string, store_url: ?string, message: ?string}
     */
    public static function decide(string $platform, string $version, ?array $settings = null): array
    {
        $settings ??= self::settings();
        $platformSettings = $settings[$platform] ?? null;

        $answer = [
            'platform'       => $platform,
            'version'        => $version,
            'update'         => self::UPDATE_NONE,
            'min_version'    => $platformSettings['min_version'] ?? null,
            'latest_version' => $platformSettings['latest_version'] ?? null,
            'store_url'      => $platformSettings['store_url'] ?? null,
            'message'        => $settings['message'] ?? null,
        ];

        if ($platformSettings === null || ! $settings['enabled'] || ! self::isVersion($version)) {
            return $answer;
        }

        if ($answer['min_version'] && self::compare($version, $answer['min_version']) < 0) {
            $answer['update'] = self::UPDATE_REQUIRED;
        } elseif ($answer['latest_version'] && self::compare($version, $answer['latest_version']) < 0) {
            $answer['update'] = self::UPDATE_OPTIONAL;
        }

        return $answer;
    }

    /** "2.1.0", "2.1", "2.1.0.4" — digits and dots only. */
    public static function isVersion(string $version): bool
    {
        return (bool) preg_match('/^\d+(\.\d+){0,3}$/', trim($version));
    }

    /**
     * Compare two dotted versions numerically, like <=>.
     *
     * Numeric, not string: "2.10.0" is newer than "2.9.9", and "2.1" is the
     * same version as "2.1.0".
     */
    public static function compare(string $a, string $b): int
    {
        $partsA = self::parts($a);
        $partsB = self::parts($b);
        $length = max(count($partsA), count($partsB));

        for ($i = 0; $i < $length; $i++) {
            $difference = ($partsA[$i] ?? 0) <=> ($partsB[$i] ?? 0);

            if ($difference !== 0) {
                return $difference;
            }
        }

        return 0;
    }

    /** @return int[] */
    private static function parts(string $version): array
    {
        preg_match_all('/\d+/', $version, $matches);

        return array_map('intval', $matches[0]);
    }
}
