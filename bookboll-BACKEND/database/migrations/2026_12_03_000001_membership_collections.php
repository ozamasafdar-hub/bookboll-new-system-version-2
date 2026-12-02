<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('provider_member_plans', fn (Blueprint $t) => $t->boolean('public_sale')->default(false));
        Schema::create('membership_collections', function (Blueprint $t) {
            $t->id();
            $t->uuid('reference')->unique();
            $t->foreignId('program_id')->constrained('class_programs')->restrictOnDelete();
            $t->unsignedBigInteger('business_id')->nullable();
            $t->unsignedBigInteger('plan_id')->nullable();
            $t->unsignedBigInteger('customer_id')->nullable()->index();
            $t->unsignedBigInteger('member_id')->nullable();
            $t->unsignedBigInteger('charge_id')->nullable()->index();
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->string('channel', 24);
            $t->string('title');
            $t->string('plan_name', 120)->nullable();
            $t->string('interval', 24);
            $t->char('currency', 3);
            $t->unsignedBigInteger('amount_minor');
            $t->string('status', 20)->default('open')->index();
            $t->string('session_id')->nullable()->unique();
            $t->text('url')->nullable();
            $t->string('stripe_charge')->nullable()->unique();
            $t->unsignedBigInteger('payment_id')->nullable();
            $t->timestamps();
        });
        Schema::table('provider_member_payments', function (Blueprint $t) {
            $t->unsignedBigInteger('platform_fee_minor')->nullable();
        });
        Schema::table('business_wallet_debts', function (Blueprint $t) {
            $t->unsignedBigInteger('booking_id')->nullable()->change();
            $t->timestamp('voided_at')->nullable();
        });
    }

    public function down(): void
    {
        // Membership debts have no booking. Preserve that nullable association on rollback.
        Schema::table('business_wallet_debts', fn (Blueprint $t) => $t->dropColumn('voided_at'));
        Schema::table('provider_member_payments', fn (Blueprint $t) => $t->dropColumn('platform_fee_minor'));
        Schema::dropIfExists('membership_collections');
        Schema::table('provider_member_plans', fn (Blueprint $t) => $t->dropColumn('public_sale'));
    }
};
