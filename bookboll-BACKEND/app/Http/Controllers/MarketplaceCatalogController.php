<?php

namespace App\Http\Controllers;

use App\Services\BrandResolutionService;
use App\Services\CategoryPopularityService;
use App\Services\ImageVariantService;
use App\Services\MarketplaceCatalogService;
use App\Services\MarketplaceGeoService;
use Illuminate\Http\Request;

class MarketplaceCatalogController extends Controller
{
    public function __construct(
        protected MarketplaceCatalogService $catalog,
        protected MarketplaceGeoService $geo,
        protected BrandResolutionService $brand,
    ) {
    }

    /**
     * Resolve a provider's white-label storefront from its subdomain slug.
     * Public: the storefront calls this before first paint, signed-out.
     */
    public function brand(Request $request)
    {
        return $this->brand->resolve($request);
    }

    public function bookingPolicies()
    {
        return sendSuccess('Booking policies', \App\Support\BookingPolicies::published(), 200, false)
            ->header('Cache-Control', 'no-store');
    }

    public function listings(Request $request)
    {
        return $this->catalog->listings($request);
    }

    /**
     * Record one explicit category selection.
     *
     * Public and unauthenticated — the storefront posts this before anyone
     * signs in. Nothing in the payload is a count: the server decides whether
     * a selection counts at all.
     */
    public function categoryClick(Request $request, CategoryPopularityService $popularity)
    {
        return $popularity->record($request);
    }

    public function venues(Request $request)
    {
        return $this->catalog->venues($request);
    }

    public function venue($id, Request $request)
    {
        return $this->catalog->venue($id, $request);
    }

    public function listing($id, Request $request)
    {
        return $this->catalog->listing($id, $request);
    }

    /**
     * A provider's venues with opening hours — the white-label "Our locations"
     * page and the "Visit Us" block. Public: the storefront renders it signed-out.
     */
    public function brandLocations(Request $request)
    {
        return $this->catalog->brandLocations($request);
    }

    /**
     * The marketplace's own branding — name, colours, logo and meta, as the super
     * admin set them. Public: the storefront needs it before anyone signs in.
     */
    /**
     * Brand settings change when an admin edits them — rarely — and every
     * customer app open reads them. Two minutes of cache; an edit is live
     * within that.
     */
    public const BRAND_CACHE_SECONDS = 120;

    public function platformBrand()
    {
        $settings = \Illuminate\Support\Facades\Cache::remember(
            'mp:platform-brand',
            now()->addSeconds(self::BRAND_CACHE_SECONDS),
            fn () => $this->platformBrandSettings()
        );

        return sendSuccess('Platform brand', ['settings' => $settings]);
    }

    /** @return array<string, string> */
    protected function platformBrandSettings(): array
    {
        $keys = [
            'brand_name', 'brand_tagline', 'brand_logo_url', 'brand_primary', 'brand_accent', 'brand_background',
            'brand_meta_title', 'brand_meta_description',
            'storefront_sort_space', 'storefront_sort_venue', 'hero_banners',
            'tracking_meta_pixel', 'tracking_ga4', 'tracking_gtm', 'tracking_head',
            // Branding for the back-office chrome itself — the business site's
            // sign-in/signup screens share that mark, so it is served here too.
            'admin_logo_url', 'admin_primary',
        ];

        $settings = \Illuminate\Support\Facades\DB::table('settings')
            ->whereIn('key', $keys)
            ->pluck('value', 'key');

        $out = collect($keys)->mapWithKeys(
            fn ($key) => [$key => $settings->get($key) ?? '']
        )->all();

        $out['hero_banners'] = $this->bannersWithResizedImages($out['hero_banners'] ?? '');

        return $out;
    }

    /**
     * Hero banner photos at banner width (see ImageVariantService) — the raw
     * setting still names the upload, so the admin editor keeps working on the
     * original; only what the storefronts show is swapped. Anything that does
     * not parse as the banner list is returned untouched.
     */
    protected function bannersWithResizedImages(mixed $raw): mixed
    {
        $rows = is_string($raw) ? json_decode($raw, true) : $raw;
        if (! is_array($rows)) {
            return $raw;
        }

        $variants = app(ImageVariantService::class);
        $changed = false;
        foreach ($rows as $i => $row) {
            if (! is_array($row)) {
                continue;
            }
            foreach (['image', 'image_url'] as $field) {
                if (! empty($row[$field]) && is_string($row[$field])) {
                    $resized = $variants->url($row[$field], ImageVariantService::BANNER);
                    if ($resized !== $row[$field]) {
                        $rows[$i][$field] = $resized;
                        $changed = true;
                    }
                }
            }
        }

        if (! $changed) {
            return $raw;
        }

        return is_string($raw)
            ? json_encode($rows, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            : $rows;
    }

    /** Flat catalogue for the build-time sitemap generator. */
    public function sitemap()
    {
        return sendSuccess('Sitemap data', $this->catalog->sitemap());
    }

    public function countries(Request $request)
    {
        return $this->geo->countries($request);
    }

    public function cities(Request $request)
    {
        return $this->geo->cities($request);
    }

    public function city($id)
    {
        return $this->geo->city($id);
    }

    public function directory()
    {
        return $this->geo->directory();
    }

    public function defaultCity(Request $request)
    {
        return $this->geo->defaultCity($request);
    }

    public function servedRegions(Request $request)
    {
        return $this->geo->servedRegions($request);
    }

    public function loyaltyConfig(Request $request)
    {
        return $this->catalog->loyaltyConfig($request);
    }
}
