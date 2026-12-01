<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('payment_refunds', fn (Blueprint $table) => $table->unsignedTinyInteger('policy_version')->default(1));
    }
    public function down(): void
    {
        Schema::table('payment_refunds', fn (Blueprint $table) => $table->dropColumn('policy_version'));
    }
};
