<?php

namespace App\Console\Commands;

use App\Services\ImageVariantService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Make card-sized copies of every photo on the public disk that lacks one.
 *
 * Runs hourly, capped per pass, so the first run after deploy works through
 * the backlog in chunks instead of one long process the host might kill, and
 * later runs only find the handful of new files. Photos written by any path
 * (the upload endpoint, the admin panel, imports) are covered because this
 * walks the disk rather than a list of columns.
 *
 * Banner-sized copies are made only for files promo banners actually use —
 * the `uploads/banners` folder and whatever `settings.hero_banners` points at —
 * since nothing else is shown full-width.
 */
class GenerateImageVariants extends Command
{
    protected $signature = 'images:variants
        {--limit=300 : Most source files to resize in one pass}
        {--force : Rebuild variants that already exist}
        {--dry-run : List what would be made without writing anything}';

    protected $description = 'Create resized (card/banner) copies of uploaded photos that do not have one yet';

    public function handle(ImageVariantService $variants): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $force = (bool) $this->option('force');
        $dry   = (bool) $this->option('dry-run');

        $disk  = Storage::disk('public');
        $files = collect($disk->allFiles())
            ->filter(fn ($f) => $variants->isCandidate($f))
            ->values();

        $bannerFiles = $this->bannerFiles($variants);

        $made = 0;
        $skipped = 0;
        $examined = 0;

        foreach ($files as $relative) {
            $widths = [ImageVariantService::CARD];
            if (str_starts_with($relative, 'uploads/banners/') || isset($bannerFiles[$relative])) {
                $widths[] = ImageVariantService::BANNER;
            }

            foreach ($widths as $width) {
                $variant = 'variants/w'.$width.'/'.sha1($relative).'.jpg';
                if (! $force && $disk->exists($variant)) {
                    $skipped++;
                    continue;
                }

                $examined++;
                if ($dry) {
                    $this->line("would make  w{$width}  {$relative}");
                    $made++;
                } else {
                    $t = microtime(true);
                    $result = $variants->ensure($relative, $width, $force);
                    if ($result) {
                        $made++;
                        $this->line(sprintf('made  w%d  %s  (%.0f ms)', $width, $relative, (microtime(true) - $t) * 1000));
                    } else {
                        // Small enough already, or not decodable — nothing to show.
                        $skipped++;
                    }
                }

                if ($examined >= $limit) {
                    break 2;
                }
            }
        }

        $this->info(sprintf(
            '%s %d variant(s); %d already present or not needed; %d source file(s) on disk.%s',
            $dry ? 'Would make' : 'Made',
            $made,
            $skipped,
            $files->count(),
            $examined >= $limit ? " Hit --limit={$limit}; run again for the rest." : ''
        ));

        return self::SUCCESS;
    }

    /**
     * Disk paths the platform's hero banners point at, so those get a 1280 copy.
     *
     * @return array<string, true>
     */
    protected function bannerFiles(ImageVariantService $variants): array
    {
        $out = [];
        try {
            $raw = DB::table('settings')->where('key', 'hero_banners')->value('value');
            $rows = is_string($raw) ? json_decode($raw, true) : $raw;
            foreach (is_array($rows) ? $rows : [] as $row) {
                $img = is_array($row) ? ($row['image'] ?? $row['image_url'] ?? '') : '';
                $rel = is_string($img) && $img !== '' ? $variants->relativePath($img) : null;
                if ($rel) {
                    $out[$rel] = true;
                }
            }
        } catch (\Throwable) {
            // No settings table (fresh install) — banners simply get no 1280 copy this pass.
        }

        return $out;
    }
}
