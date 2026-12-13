<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('bookboll_treasury_accounts', function (Blueprint $table) {
            $table->unsignedTinyInteger('credit_reserve_percent')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('bookboll_treasury_accounts', function (Blueprint $table) {
            $table->dropColumn('credit_reserve_percent');
        });
    }
};
