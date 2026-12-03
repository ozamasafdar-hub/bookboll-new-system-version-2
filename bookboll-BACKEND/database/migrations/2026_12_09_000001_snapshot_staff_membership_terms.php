<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('provider_members', function (Blueprint $table) {
            $table->json('offline_listing_terms')->nullable();
            $table->uuid('enrolment_reference')->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('provider_members', function (Blueprint $table) {
            $table->dropUnique(['enrolment_reference']);
            $table->dropColumn(['offline_listing_terms','enrolment_reference']);
        });
    }
};
