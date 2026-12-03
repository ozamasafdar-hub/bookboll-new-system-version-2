<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('provider_members', fn (Blueprint $table) => $table->json('package_terms')->nullable());
    }

    public function down(): void
    {
        Schema::table('provider_members', fn (Blueprint $table) => $table->dropColumn('package_terms'));
    }
};
