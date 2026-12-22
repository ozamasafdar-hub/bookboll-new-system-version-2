<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Additive only. Historical orders and their original terms stay untouched.
        Schema::create('booking_event_schedules', function (Blueprint $table) {
            $table->char('revision', 64)->primary();
            $table->unsignedBigInteger('owner_id')->index();
            $table->string('checkout_reference', 64)->nullable()->index();
            $table->unsignedSmallInteger('policy_version');
            $table->json('snapshot');
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('booking_event_schedules');
    }
};
