<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('payment_reconciliation_log', function (Blueprint $table) {
            $table->id();
            $table->char('plan_sha256', 64);
            $table->unsignedBigInteger('booking_id');
            $table->string('action', 12);
            $table->string('actor');
            $table->longText('receipt');
            $table->timestamp('created_at');
            $table->unique(['plan_sha256', 'booking_id', 'action'], 'payment_reconciliation_checkpoint');
        });
    }

    public function down(): void
    {
        if (DB::table('payment_reconciliation_log')->exists()) {
            throw new RuntimeException('Preserve the reconciliation audit. Use the signed reversal command.');
        }
        Schema::dropIfExists('payment_reconciliation_log');
    }
};
