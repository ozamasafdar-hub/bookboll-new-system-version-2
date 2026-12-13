<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('provider_payout_schedules', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('business_id'); // 0 is the platform default.
            $t->char('effective_month', 7);
            $t->string('frequency', 16)->nullable(); // Null restores inheritance.
            $t->unsignedBigInteger('minimum_minor')->default(0);
            $t->boolean('paused')->default(false);
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->unique(['business_id','effective_month']);
        });
        $start = CarbonImmutable::now('Asia/Qatar')->startOfMonth()->addMonth();
        DB::table('provider_payout_schedules')->insert([
            'business_id'=>0, 'effective_month'=>$start->format('Y-m'), 'frequency'=>'twice_monthly',
            'created_at'=>now(), 'updated_at'=>now(),
        ]);
        Schema::table('business_wallet_payouts', function (Blueprint $t) {
            $t->date('period_start')->nullable();
            $t->date('period_end')->nullable();
            // Only automatic requests get a key. Explicit replacements retain the original dates.
            $t->string('automatic_period', 40)->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('business_wallet_payouts', function (Blueprint $t) {
            $t->dropUnique(['automatic_period']);
            $t->dropColumn(['automatic_period','period_start','period_end']);
        });
        Schema::dropIfExists('provider_payout_schedules');
    }
};
