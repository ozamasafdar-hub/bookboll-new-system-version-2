<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('businesses', fn (Blueprint $table) => $table->boolean('allow_optional_online_payment')->default(false));
        foreach (['listings', 'class_programs'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->string('offline_payment_authority', 32)->nullable());
        }
    }

    public function down(): void
    {
        foreach (['listings', 'class_programs'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn('offline_payment_authority'));
        }
        Schema::table('businesses', fn (Blueprint $table) => $table->dropColumn('allow_optional_online_payment'));
    }
};
