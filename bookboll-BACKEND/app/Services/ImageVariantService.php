<?php

namespace App\Services;

use Illuminate\Support\Facades\Storage;

/**
 * Resized copies of uploaded photos, for the card-sized places that show them.
 *
 * Uploads are stored as the browser sent them — up to 8 MB, and the legacy
 * `listings/` folder holds 2–3 MB PNG screenshots — and every surface served
 * the original. The customer app's home feed alone pulled ~25 of them (12 MB)
 * and then decoded each at full resolution on the phone, which is what made
 * the screen stutter. A 236-point card needs a 640-pixel image.
 *
 * Variants live on the same public disk under `variants/w{width}/{sha1}.jpg`,
 * so they are served by the web server exactly like the originals and need no
 * route, no library beyond GD, and no change to how paths are stored. They are
 * made at upload time and by `images:variants` (scheduled hourly, which also
 * covers photos written by other paths — the admin panel, imports). Until a
 * variant exists `url()` hands back the original, so nothing ever breaks for
 * want of one.
 *
 * Only files on OUR disk are touched: a remote URL (imgbb, a CDN) is returned
 * untouched and never fetched.
 */
class ImageVariantService
{
    /** Card photos: listing/venue tiles, program and community cards, avatars. */
    public const CARD = 640;

    /** Full-width promo banners on a 3× phone screen. */
    public const BANNER = 1280;

    /** Largest source we will decode: beyond ~40 MP GD needs more RAM than a shared host allows. */
    protected const MAX_PIXELS = 40_000_000;

    /** A source already narrower than the target is left alone unless it is heavy (PNG screenshots). */
    protected const SMALL_FILE_BYTES = 300 * 1024;

    protected const JPEG_QUALITY = 82;

    protected const DIR = 'variants';

    protected const EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp', 'gif'];

    /** @var array<string, bool> exists() answers for this request, so a list costs one stat per distinct photo. */
    protected array $exists = [];

    /**
     * The URL to show for a photo at this width: the resized copy when one
     * exists, otherwise the original exactly as given.
     */
    public function url(?string $original, int $width = self::CARD): string
    {
        $original = trim((string) $original);
        if ($original === '') {
            return '';
        }

        $relative = $this->relativePath($original);
        if ($relative === null) {
            return $original;
        }

        $variant = $this->variantPath($relative, $width);
        if (! array_key_exists($variant, $this->exists)) {
            $this->exists[$variant] = Storage::disk('public')->exists($variant);
        }

        return $this->exists[$variant] ? Storage::disk('public')->url($variant) : $original;
    }

    /**
     * url() over a list, dropping blanks.
     *
     * @param  iterable<mixed>  $originals
     * @return array<int, string>
     */
    public function urls(iterable $originals, int $width = self::CARD): array
    {
        $out = [];
        foreach ($originals as $o) {
            $u = is_string($o) ? $this->url($o, $width) : '';
            if ($u !== '') {
                $out[] = $u;
            }
        }

        return $out;
    }

    /**
     * Make the variant if it is missing.
     *
     * Returns the variant's path on the public disk, or null when there is
     * nothing to do: not our file, not an image, already small enough, or
     * undecodable. Never throws for a bad image — callers run this inside an
     * upload or a sweep, and neither should fail over one photo.
     */
    public function ensure(string $original, int $width = self::CARD, bool $force = false): ?string
    {
        $relative = $this->relativePath($original);
        if ($relative === null) {
            return null;
        }

        $disk = Storage::disk('public');
        if (! $disk->exists($relative)) {
            return null;
        }

        $variant = $this->variantPath($relative, $width);
        if (! $force && $disk->exists($variant)) {
            $this->exists[$variant] = true;

            return $variant;
        }

        $source = $disk->path($relative);
        $info = @getimagesize($source);
        if (! $info) {
            return null;
        }

        [$srcW, $srcH, $type] = $info;
        if ($srcW < 1 || $srcH < 1 || $srcW * $srcH > self::MAX_PIXELS) {
            return null;
        }
        if ($srcW <= $width && (int) @filesize($source) <= self::SMALL_FILE_BYTES) {
            return null;
        }

        $image = match ($type) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($source),
            IMAGETYPE_PNG  => @imagecreatefrompng($source),
            IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($source) : false,
            IMAGETYPE_GIF  => @imagecreatefromgif($source),
            default        => false,
        };
        if (! $image) {
            return null;
        }

        if ($type === IMAGETYPE_JPEG) {
            $image = $this->applyExifOrientation($image, $source);
        }

        $sw = imagesx($image);
        $sh = imagesy($image);
        $tw = min($width, $sw);
        $th = max(1, (int) round($sh * $tw / $sw));

        $out = imagecreatetruecolor($tw, $th);
        // JPEG has no alpha: flatten transparent PNG/GIF onto white rather than black.
        imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));
        imagecopyresampled($out, $image, 0, 0, 0, 0, $tw, $th, $sw, $sh);
        imagedestroy($image);

        imageinterlace($out, true);
        ob_start();
        $ok = imagejpeg($out, null, self::JPEG_QUALITY);
        $bytes = (string) ob_get_clean();
        imagedestroy($out);

        if (! $ok || $bytes === '') {
            return null;
        }

        $disk->put($variant, $bytes);
        $this->exists[$variant] = true;

        return $variant;
    }

    /**
     * Where a stored value points on the public disk, or null when it is not ours.
     *
     * Accepts the three shapes the database holds — a full URL on our host, a
     * `/storage/...` path, or a disk-relative path — and refuses anything that
     * climbs out of the disk, is not an image, or is already a variant.
     */
    public function relativePath(string $original): ?string
    {
        $path = trim($original);
        if ($path === '') {
            return null;
        }

        if (preg_match('#^https?://#i', $path)) {
            $path = (string) (parse_url($path, PHP_URL_PATH) ?? '');
        }

        $path = rawurldecode($path);

        if (($pos = strpos($path, '/storage/')) !== false) {
            $path = substr($path, $pos + strlen('/storage/'));
        } elseif (str_starts_with($path, 'storage/')) {
            $path = substr($path, strlen('storage/'));
        } elseif (preg_match('#^https?://#i', $original)) {
            // A remote URL with no /storage/ segment is somebody else's file.
            return null;
        }

        $path = ltrim($path, '/');
        if ($path === '' || str_contains($path, '..') || str_starts_with($path, self::DIR.'/')) {
            return null;
        }

        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (! in_array($ext, self::EXTENSIONS, true)) {
            return null;
        }

        return $path;
    }

    /** Is this an image we would make a variant of? (Used by the sweep to pick files.) */
    public function isCandidate(string $relative): bool
    {
        return $this->relativePath($relative) !== null;
    }

    protected function variantPath(string $relative, int $width): string
    {
        return self::DIR.'/w'.$width.'/'.sha1($relative).'.jpg';
    }

    /** Phones store photos sideways with an EXIF flag; honour it or every portrait court comes out rotated. */
    protected function applyExifOrientation(\GdImage $image, string $source): \GdImage
    {
        if (! function_exists('exif_read_data')) {
            return $image;
        }

        $exif = @exif_read_data($source);
        $orientation = (int) ($exif['Orientation'] ?? 1);

        $rotated = match ($orientation) {
            3 => imagerotate($image, 180, 0),
            6 => imagerotate($image, -90, 0),
            8 => imagerotate($image, 90, 0),
            default => null,
        };

        if ($rotated) {
            imagedestroy($image);

            return $rotated;
        }

        return $image;
    }
}
