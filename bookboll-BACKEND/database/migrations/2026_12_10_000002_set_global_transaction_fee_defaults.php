<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        DB::transaction(function () {
            $marker = 'global_transaction_fee_defaults_20261210';
            $now = now();
            $claimed = DB::table('settings')->insertOrIgnore([
                'key' => $marker, 'type' => 'json', 'value' => '{}',
                'description' => 'Global transaction fee rollout and previous rates.',
                'created_at' => $now, 'updated_at' => $now,
            ]);
            if (!$claimed) return;

            $global = ['scope' => 'global', 'scope_id' => 0];
            $row = DB::table('market_settings')->where($global)->lockForUpdate()->first();
            $previous = $row ? json_decode($row->values, true, 512, JSON_THROW_ON_ERROR) : [];
            $defaults = ['facility' => 10, 'program' => 10, 'site' => 10, 'booking_offline' => 4];
            DB::table('market_settings')->updateOrInsert($global, [
                'values' => json_encode(array_replace($previous, $defaults), JSON_THROW_ON_ERROR),
                'created_at' => $row?->created_at ?? $now, 'updated_at' => $now,
            ]);
            DB::table('settings')->where('key', $marker)->update([
                'value' => json_encode(['previous' => array_intersect_key($previous, $defaults), 'applied' => $defaults], JSON_THROW_ON_ERROR),
            ]);
        }, 3);
    }

    public function down(): void
    {
        // Rates can be changed by administrators after rollout. Retain their decisions and the audit marker.
    }
};
