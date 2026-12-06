<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('customer_booking_credits', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('user_id')->index();
            $t->unsignedBigInteger('payment_id')->unique();
            $t->unsignedBigInteger('game_id')->index(); $t->unsignedBigInteger('request_id');
            $t->string('currency', 3); $t->bigInteger('amount_minor');
            $t->timestamp('available_at'); $t->timestamp('revoked_at')->nullable();
            $t->timestamp('blocked_at')->nullable(); $t->unsignedBigInteger('blocked_by')->nullable(); $t->string('blocked_reason')->nullable();
            $t->json('metadata')->nullable(); $t->timestamps();
        });
        Schema::create('customer_booking_credit_uses', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('credit_id')->index();
            $t->unsignedBigInteger('booking_id')->index(); $t->unsignedBigInteger('payment_id')->index();
            $t->bigInteger('amount_minor'); $t->bigInteger('fee_minor');
            $t->bigInteger('settlement_minor')->nullable(); $t->bigInteger('settlement_fee_minor')->nullable();
            $t->string('state', 20)->default('reserved')->index();
            $t->json('metadata')->nullable();
            $t->timestamps(); $t->unique(['credit_id', 'payment_id']);
        });
        Schema::create('customer_credit_quotes', function (Blueprint $t) {
            $t->uuid('id')->primary(); $t->unsignedBigInteger('user_id')->index();
            $t->string('currency',3); $t->bigInteger('due_minor'); $t->bigInteger('native_minor'); $t->bigInteger('aud_minor');
            $t->json('rate'); $t->timestamp('expires_at'); $t->timestamp('reserved_at')->nullable(); $t->timestamps();
        });
    }
    public function down(): void
    {
        Schema::dropIfExists('customer_credit_quotes');
        Schema::dropIfExists('customer_booking_credit_uses');
        Schema::dropIfExists('customer_booking_credits');
    }
};
