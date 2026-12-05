<?php

namespace App\Models\Concerns;

use App\Support\CatalogCache;

/**
 * Attach to any model the marketplace catalogue is built from: saving or
 * deleting a row invalidates the cached catalogue payloads (see CatalogCache).
 *
 * Eloquent calls boot{TraitName}() for every trait a model uses, so this sits
 * beside a model's own booted() without touching it. Only model events fire
 * this — a query-builder update() or raw SQL does not — which is what the
 * cache TTL is still there for.
 */
trait BumpsCatalogCache
{
    protected static function bootBumpsCatalogCache(): void
    {
        static::saved(fn () => CatalogCache::bump());
        static::deleted(fn () => CatalogCache::bump());
    }
}
