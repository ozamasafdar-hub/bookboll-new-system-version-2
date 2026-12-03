<?php

namespace App\Models;


use App\Traits\GeneratesUuid;
use App\Traits\LogsModelActivity;
use Illuminate\Database\Eloquent\Model;

class CustomType extends Model
{
    use GeneratesUuid, LogsModelActivity;

    protected $table = 'custom_types';

    public const STATUS_PENDING  = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const DOMAIN_VENUE   = 'venue';

    public const DOMAIN_PROGRAM = 'program';

    protected $fillable = [
        'uuid',
        'domain',
        'name',
        'category',
        'status',
        'created_by',
        'approved_at',
    ];

    protected $casts = [
        'approved_at' => 'datetime',
    ];

    public static function approveForListing(string $domain, ?string $name, ?string $category): void
    {
        $clean = trim((string) $name);
        $cat = trim((string) $category);
        if ($clean === '' || $cat === '') {
            return;
        }

        self::query()
            ->where('domain', $domain)
            ->where('category', $cat)
            ->where('status', CustomType::STATUS_PENDING)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($clean)])
            ->update([
                'status'      => CustomType::STATUS_APPROVED,
                'approved_at' => now(),
            ]);
    }

    protected function activityLogName(): string
    {
        return 'custom_type';
    }

    protected function activityLogAttributes(): array
    {
        return [
            'id',
            'uuid',
            'domain',
            'name',
            'category',
            'status',
            'created_by',
            'approved_at',
        ];
    }
}
