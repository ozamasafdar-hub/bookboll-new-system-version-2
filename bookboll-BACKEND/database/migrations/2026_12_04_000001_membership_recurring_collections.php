<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('membership_collections', function (Blueprint $table) {
            $table->string('stripe_subscription_id')->nullable()->unique();
            $table->string('stripe_invoice_id')->nullable()->unique();
            $table->unsignedBigInteger('contract_id')->nullable()->index();
            $table->json('billing_state')->nullable();
        });
        Schema::table('provider_members', fn (Blueprint $table) => $table->unsignedBigInteger('automatic_contract_id')->nullable()->unique());
    }

    public function down(): void
    {
        Schema::table('provider_members', fn (Blueprint $table) => $table->dropColumn('automatic_contract_id'));
        Schema::table('membership_collections', fn (Blueprint $table) => $table->dropColumn(['stripe_subscription_id','stripe_invoice_id','contract_id','billing_state']));
    }
};
