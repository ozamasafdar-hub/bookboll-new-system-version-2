<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('membership_card_setups', function (Blueprint $table) {
            $table->id();
            $table->uuid('reference')->unique();
            $table->foreignId('contract_id')->constrained('membership_collections');
            $table->foreignId('customer_id')->constrained('users');
            $table->string('stripe_customer_id');
            $table->string('stripe_subscription_id');
            $table->string('previous_method')->nullable();
            $table->text('return_url');
            $table->string('session_id')->nullable()->unique();
            $table->string('status')->default('open');
            $table->string('consent_version');
            $table->timestamp('consented_at');
            $table->timestamp('applied_at')->nullable();
            $table->string('card_brand')->nullable();
            $table->char('card_last4',4)->nullable();
            $table->timestamps();
            $table->index(['contract_id','status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('membership_card_setups');
    }
};

