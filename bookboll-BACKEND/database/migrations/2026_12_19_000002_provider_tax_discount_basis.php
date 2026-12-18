<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('provider_tax_groups', function (Blueprint $table) {
            $table->string('discount_basis', 16)->default('after');
        });
    }

    public function down(): void
    {
        Schema::table('provider_tax_groups', function (Blueprint $table) {
            $table->dropColumn('discount_basis');
        });
    }
};
