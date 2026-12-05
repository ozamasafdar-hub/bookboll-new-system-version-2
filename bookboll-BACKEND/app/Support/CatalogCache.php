<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;

/**
 * Versioned keys for the marketplace catalogue caches.
 *
 * The catalogue endpoints (listings, venues, directory) cache their payloads
 * for a short while because every customer in a city asks the same question.
 * A plain TTL alone was wrong, though: a provider who approves or edits a
 * court expects it on the marketplace NOW, not within a minute — the test
 * suite says so in as many words (ListingDuplicateTest).
 *
 * So every cached catalogue key carries a version number, and the models the
 * catalogue is built from bump that number when they are saved or deleted
 * (see BumpsCatalogCache). A bump orphans every existing entry at once; the
 * TTL remains only as a backstop for writes that bypass model events (bulk
 * query-builder updates, raw SQL).
 */
final class CatalogCache
{
    public const VERSION_KEY = 'mp:catalog:version';

    public static function version(): int
    {
        return (int) Cache::get(self::VERSION_KEY, 1);
    }

    /** Invalidate every catalogue entry by moving the version forward. */
    public static function bump(): void
    {
        if (Cache::has(self::VERSION_KEY)) {
            Cache::increment(self::VERSION_KEY);
        } else {
            Cache::forever(self::VERSION_KEY, 2);
        }
    }

    /**
     * A cache key for one catalogue read: the kind of payload, the current
     * version, and a digest of everything the answer depends on.
     *
     * @param  array<mixed>  $parts
     */
    public static function key(string $kind, array $parts = []): string
    {
        return 'mp:'.$kind.':v'.self::version().':'.sha1(json_encode($parts));
    }
}
