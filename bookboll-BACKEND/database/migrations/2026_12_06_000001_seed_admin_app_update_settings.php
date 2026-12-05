<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The rows behind the "Mobile app updates" section of the admin panel.
 *
 * The Bookboll Business app asks GET /api/admin-app/version on every launch
 * and these rows are the answer: which version may still run on each platform,
 * which is the newest, and where the store page is. Minimum versions start
 * blank on purpose — a blank minimum forces nothing, so seeding this cannot
 * lock anyone out before someone has set a number deliberately.
 */
return new class extends Migration
{
    private const ROWS = [
        [
            'key'         => 'admin_app_updates_enabled',
            'value'       => '1',
            'type'        => 'boolean',
            'description' => 'Whether the Bookboll Business app checks for and prompts about updates.',
        ],
        [
            'key'         => 'admin_app_android_min_version',
            'value'       => '',
            'type'        => 'string',
            'description' => 'Lowest Android version allowed to run. Older versions must update before they can be used. Blank forces nothing.',
        ],
        [
            'key'         => 'admin_app_android_latest_version',
            'value'       => '',
            'type'        => 'string',
            'description' => 'Newest Android version on Google Play. Older versions are offered an optional update.',
        ],
        [
            'key'         => 'admin_app_android_store_url',
            'value'       => 'https://play.google.com/store/apps/details?id=com.bookboll.bookbollAdminMobileApp',
            'type'        => 'string',
            'description' => 'Google Play page of the Bookboll Business app.',
        ],
        [
            'key'         => 'admin_app_ios_min_version',
            'value'       => '',
            'type'        => 'string',
            'description' => 'Lowest iOS version allowed to run. Older versions must update before they can be used. Blank forces nothing.',
        ],
        [
            'key'         => 'admin_app_ios_latest_version',
            'value'       => '',
            'type'        => 'string',
            'description' => 'Newest iOS version on the App Store. Older versions are offered an optional update.',
        ],
        [
            'key'         => 'admin_app_ios_store_url',
            'value'       => 'https://apps.apple.com/app/id6756806020',
            'type'        => 'string',
            'description' => 'App Store page of the Bookboll Business app.',
        ],
        [
            'key'         => 'admin_app_update_message',
            'value'       => '',
            'type'        => 'text',
            'description' => 'Shown on the update screen in the app. Blank uses the app\'s own wording.',
        ],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('settings')) {
            return;
        }

        $now = now();

        foreach (self::ROWS as $row) {
            if (DB::table('settings')->where('key', $row['key'])->exists()) {
                continue;
            }

            DB::table('settings')->insert($row + [
                'encrypted'  => false,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('settings')) {
            return;
        }

        DB::table('settings')->whereIn('key', array_column(self::ROWS, 'key'))->delete();
    }
};
