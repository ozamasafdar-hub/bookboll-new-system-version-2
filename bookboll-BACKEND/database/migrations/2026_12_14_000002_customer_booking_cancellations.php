<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('customer_booking_cancellations', function (Blueprint $table) {
            $table->unsignedBigInteger('booking_id')->primary();
            $table->json('decision');
            $table->string('state', 20);
            $table->timestamp('next_attempt_at')->nullable()->index();
            $table->timestamps();
        });
        Schema::table('payment_refunds', function (Blueprint $table) {
            // Zero denotes the existing whole-charge operation.
            $table->unsignedBigInteger('booking_scope')->default(0);
            $table->unique(['charge_id', 'booking_scope'], 'refund_charge_scope_unique');
        });
        Schema::table('payment_refunds', fn (Blueprint $table) => $table->dropUnique(['charge_id']));
    }

    public function down(): void
    {
        // Restoring the old unique constraint must succeed before removing any data.
        Schema::table('payment_refunds', fn (Blueprint $table) => $table->unique('charge_id'));
        Schema::table('payment_refunds', function (Blueprint $table) {
            $table->dropUnique('refund_charge_scope_unique');
            $table->dropColumn('booking_scope');
        });
        Schema::dropIfExists('customer_booking_cancellations');
    }
};
