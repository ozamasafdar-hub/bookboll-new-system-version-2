<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('class_programs', function (Blueprint $table) {
            foreach (['marketplace', 'website', 'offline'] as $channel) {
                $column = $channel.'_commission_rate';
                if (!Schema::hasColumn('class_programs', $column)) $table->decimal($column, 5, 2)->nullable();
            }
        });
        Schema::table('provider_member_payments', function (Blueprint $table) {
            if (!Schema::hasColumn('provider_member_payments','platform_fee_rate')) $table->decimal('platform_fee_rate', 5, 2)->nullable();
            if (!Schema::hasColumn('provider_member_payments','platform_fee_source')) $table->string('platform_fee_source', 20)->nullable();
        });
        // The initial market settings migration seeded a 15% global program rate.
        // Keep every geographical exception and any other configured global rate.
        DB::transaction(function () {
            $row = DB::table('market_settings')->where('scope', 'global')->where('scope_id', 0)->lockForUpdate()->first();
            if (!$row) return;
            $values = json_decode($row->values, true, 512, JSON_THROW_ON_ERROR);
            if ((float) ($values['program'] ?? 0) === 15.0) {
                $values['program'] = 10;
                DB::table('market_settings')->where('id', $row->id)->update(['values' => json_encode($values), 'updated_at' => now()]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('provider_member_payments', fn (Blueprint $t) => $t->dropColumn(['platform_fee_rate', 'platform_fee_source']));
        Schema::table('class_programs', fn (Blueprint $t) => $t->dropColumn(['marketplace_commission_rate', 'website_commission_rate', 'offline_commission_rate']));
    }
};
