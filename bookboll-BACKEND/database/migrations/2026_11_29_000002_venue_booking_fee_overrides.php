<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('venues', function (Blueprint $table) {
            $table->decimal('marketplace_commission_rate', 5, 2)->nullable();
            $table->decimal('website_commission_rate', 5, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('venues', fn (Blueprint $table) => $table->dropColumn(['marketplace_commission_rate', 'website_commission_rate']));
    }
};
