<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('provider_tax_groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('registration_number', 64)->nullable();
            $table->string('pricing', 12);
            $table->json('components');
            $table->date('effective_from');
            $table->boolean('active')->default(false);
            $table->timestamps();
            $table->unique(['business_id', 'name']);
        });

        Schema::create('provider_tax_settings', function (Blueprint $table) {
            $table->foreignId('business_id')->primary()->constrained()->cascadeOnDelete();
            $table->foreignId('default_group_id')->nullable()->constrained('provider_tax_groups')->nullOnDelete();
            $table->unsignedInteger('revision');
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('provider_tax_settings');
        Schema::dropIfExists('provider_tax_groups');
    }
};
