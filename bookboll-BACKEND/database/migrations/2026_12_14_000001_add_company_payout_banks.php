<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('bookboll_treasury_accounts', function (Blueprint $table) {
            $table->longText('payout_banks')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('bookboll_treasury_accounts', function (Blueprint $table) {
            $table->dropColumn('payout_banks');
        });
    }
};
