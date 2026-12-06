<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('membership_promotion_reservations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('promocode_id')->constrained('promocodes')->restrictOnDelete();
            $table->foreignId('collection_id')->unique()->constrained('membership_collections')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('status',20)->default('held');
            $table->unsignedBigInteger('payment_id')->nullable();
            $table->timestamps();
            $table->index(['promocode_id','user_id','status'],'member_promo_usage');
        });
    }
    public function down(): void { Schema::dropIfExists('membership_promotion_reservations'); }
};
