<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Isolated, non-redeemable fixture funds. No FK to real wallet balances or payments.
        Schema::create('invitation_test_funds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invitation_id')->constrained('booking_invitations')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedInteger('issued_minor');
            $table->unsignedInteger('balance_minor');
            $table->string('currency', 3);
            $table->unique(['invitation_id', 'user_id']);
        });
        Schema::create('invitation_test_receipts', function (Blueprint $table) {
            $table->uuid('receipt')->primary();
            $table->foreignId('fund_id')->unique()->constrained('invitation_test_funds')->cascadeOnDelete();
            $table->unsignedInteger('paid_minor');
            $table->unsignedInteger('policy_version');
            $table->timestamp('accepted_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invitation_test_receipts');
        Schema::dropIfExists('invitation_test_funds');
    }
};
