<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('business_wallet_payouts', fn (Blueprint $table) => $table->json('statement_snapshot')->nullable());
    }

    public function down(): void
    {
        Schema::table('business_wallet_payouts', fn (Blueprint $table) => $table->dropColumn('statement_snapshot'));
    }
};
