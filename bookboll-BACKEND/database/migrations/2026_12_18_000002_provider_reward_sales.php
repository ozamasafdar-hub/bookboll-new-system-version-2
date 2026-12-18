<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('provider_reward_rules', function (Blueprint $table) {
            // Existing drafts must never go live during deployment.
            $table->boolean('published')->default(false);
        });
        Schema::create('provider_reward_sales', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rule_id')->constrained('provider_reward_rules');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('business_id');
            $table->char('currency', 3);
            $table->string('kind', 16);
            $table->unsignedBigInteger('source_id');
            $table->unique(['kind', 'source_id']);
            $table->json('items');
            $table->unsignedBigInteger('net_minor');
            $table->unsignedBigInteger('discount_minor');
            $table->unsignedBigInteger('points_used');
            $table->json('lots');
            $table->timestamp('created_at');
            $table->index(['user_id', 'business_id', 'currency'], 'reward_account');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('provider_reward_sales');
        Schema::table('provider_reward_rules', fn (Blueprint $table) => $table->dropColumn('published'));
    }
};
