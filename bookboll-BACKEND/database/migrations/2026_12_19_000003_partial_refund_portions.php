<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const KEYS = [
        'payment_refunds' => ['refund_charge_scope_unique', ['charge_id', 'booking_scope']],
        'customer_booking_credits' => ['customer_credit_source_unique', ['payment_id', 'source_type']],
    ];

    public function up(): void
    {
        foreach (self::KEYS as $table => [$name, $columns]) {
            Schema::table($table, function (Blueprint $t) use ($columns, $name) {
                // Zero preserves the original whole-receipt uniqueness constraint.
                $t->unsignedBigInteger('portion')->default(0);
                $t->unique([...$columns, 'portion'], $name.'_part');
            });
            Schema::table($table, fn(Blueprint $t) => $t->dropUnique($name));
        }
    }

    public function down(): void
    {
        foreach (self::KEYS as $table => $_) {
            if (\Illuminate\Support\Facades\DB::table($table)->where('portion','>',0)->exists()) {
                throw new RuntimeException('Preserve the refund history before rolling back partial refunds.');
            }
        }
        foreach (self::KEYS as $table => [$name, $columns]) {
            Schema::table($table, fn(Blueprint $t) => $t->unique($columns, $name));
            Schema::table($table, function (Blueprint $t) use ($name) {
                $t->dropUnique($name.'_part');
                $t->dropColumn('portion');
            });
        }
    }
};
