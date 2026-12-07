<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('payment_refunds', function (Blueprint $t) {
            $t->string('delivery_method', 24)->default('online');
            $t->json('credit_context')->nullable();
        });
        Schema::table('customer_booking_credits', function (Blueprint $t) {
            $t->dropUnique(['payment_id']);
            $t->string('source_type', 24)->default('event_earnings');
            $t->unsignedBigInteger('refund_id')->nullable()->index();
            $t->unsignedBigInteger('game_id')->nullable()->change();
            $t->unsignedBigInteger('request_id')->nullable()->change();
            $t->unique(['payment_id', 'source_type'], 'customer_credit_source_unique');
        });
    }

    public function down(): void
    {
        // Issued money cannot be erased or merged into an event lot by rollback.
        throw new RuntimeException('Credit refund records require a reconciled forward migration.');
    }
};
