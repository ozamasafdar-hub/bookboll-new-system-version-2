<?php
namespace App\Models;

use App\Traits\LogsModelActivity;
use App\Traits\TracksCreator;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class Setting extends Model
{
    use LogsModelActivity, TracksCreator;

    protected static function booted(): void
    {
        // Both settings editors write here. Keep readers on the saved brand until commit.
        $refreshBrand = static function (self $setting): void {
            if (!str_starts_with((string) $setting->key, 'brand_')
                && !in_array($setting->key, ['admin_logo_url', 'admin_primary', 'hero_banners',
                    'storefront_sort_space', 'storefront_sort_venue', 'tracking_meta_pixel',
                    'tracking_ga4', 'tracking_gtm', 'tracking_head'], true)) {
                return;
            }
            $setting->getConnection()->afterCommit(static fn () => Cache::forget('mp:platform-brand'));
        };
        static::saved($refreshBrand);
        static::deleted($refreshBrand);
    }

    protected $table = 'settings';

    protected $fillable = [
        'created_by',
        'key',
        'type',
        'value',
        'encrypted',
        'description',
    ];

    protected $guarded = ['id'];

    protected $casts = [
        'encrypted' => 'boolean',
        'value'     => 'string',
    ];

    public function scopeActive($query)
    {
        return $query->whereNotNull('value');
    }

    public static function exists(string $key): bool
    {
        return static::where('key', $key)->exists();
    }
    protected function activityLogName(): string
    {
        return 'setting';
    }

    protected function activityLogAttributes(): array
    {
        return [
            'key',
            'type',
            'value',
            'encrypted',
            'description',
        ];
    }

}
