<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('hosted_games', function (Blueprint $table) {
            $table->unsignedTinyInteger('payment_model_version')->default(1);
            $table->string('payment_mode', 24)->nullable();
            $table->json('payment_policy')->nullable();
        });
        Schema::table('game_join_requests', function (Blueprint $table) {
            $table->unsignedBigInteger('payment_id')->nullable()->index();
            $table->string('payment_status', 24)->nullable()->index();
            $table->json('payment_snapshot')->nullable();
            $table->timestamp('accepted_policy_at')->nullable();
            $table->timestamp('seat_reserved_until')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('game_join_requests', fn (Blueprint $table) => $table->dropColumn(['payment_id','payment_status','payment_snapshot','accepted_policy_at','seat_reserved_until']));
        Schema::table('hosted_games', fn (Blueprint $table) => $table->dropColumn(['payment_model_version','payment_mode','payment_policy']));
    }
};
