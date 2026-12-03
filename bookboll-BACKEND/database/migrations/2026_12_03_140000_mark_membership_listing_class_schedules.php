<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('provider_member_classes', function (Blueprint $table) {
            $table->boolean('from_listing')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('provider_member_classes', function (Blueprint $table) {
            $table->dropColumn('from_listing');
        });
    }
};
