<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->decimal('marketplace_commission_rate', 5, 2)->nullable();
            $table->decimal('website_commission_rate', 5, 2)->nullable();
            $table->date('plan_override_expires_on')->nullable();
        });
        Schema::table('listings', fn (Blueprint $table) => $table->decimal('website_commission_rate', 5, 2)->nullable());
        Schema::table('bookings', function (Blueprint $table) {
            $table->string('commission_rate_source', 16)->nullable();
            $table->string('commission_fee_type', 24)->nullable();
        });
    }
    public function down(): void
    {
        Schema::table('bookings', fn (Blueprint $table) => $table->dropColumn(['commission_rate_source', 'commission_fee_type']));
        Schema::table('listings', fn (Blueprint $table) => $table->dropColumn('website_commission_rate'));
        Schema::table('businesses', fn (Blueprint $table) => $table->dropColumn(['marketplace_commission_rate', 'website_commission_rate', 'plan_override_expires_on']));
    }
};
