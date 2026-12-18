<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('provider_reward_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained('businesses');
            $table->char('currency', 3);
            $table->unsignedInteger('revision');
            $table->json('rules');
            $table->foreignId('created_by')->constrained('users');
            $table->timestamp('created_at');
            $table->unique(['business_id', 'currency', 'revision']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('provider_reward_rules');
    }
};
