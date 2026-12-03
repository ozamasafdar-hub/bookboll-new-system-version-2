<?php

namespace App\Support;

use App\Models\Business;

/** Builds customer links for the marketplace and a business's verified storefront. */
final class StorefrontUrl
{
    public static function path(string $path, ?Business $business = null): string
    {
        $base = rtrim(config('app.frontend_url', 'https://bookboll.com'), '/');
        if (!$business) {
            return $base.$path;
        }

        $slug = strtolower(trim((string) ($business->brand_subdomain ?: $business->username)));
        $host = parse_url($base, PHP_URL_HOST) ?: '';
        if (str_ends_with($host, '.railway.app') || in_array($host, ['localhost', '127.0.0.1'], true)) {
            return $base.$path.'?b='.rawurlencode($slug);
        }

        $domain = strtolower(trim((string) $business->brand_custom_domain));
        if ($business->brand_domain_status === 'active' && preg_match('/^(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,}$/', $domain)) {
            return 'https://'.$domain.$path;
        }
        if (!preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $slug)) {
            return $base.$path;
        }

        return 'https://'.$slug.'.'.preg_replace('/^www\./', '', $host).$path;
    }
}
