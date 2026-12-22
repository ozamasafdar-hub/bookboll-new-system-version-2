<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_booking_attempts', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id');
            $table->uuid('request_id');
            $table->primary(['user_id', 'request_id']);
            $table->char('fingerprint', 64);
            // Only null inside the transaction that is building the order.
            $table->foreignId('booking_id')->nullable()->constrained('bookings')->cascadeOnDelete();
            $table->unsignedSmallInteger('units')->nullable();
            $table->string('session_id')->nullable();
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_booking_attempts');
    }
};
