<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('business_wallet_payouts', fn (Blueprint $t) => $t->boolean('sandbox_only')->default(false));
        Schema::create('provider_wise_transfers', function (Blueprint $t) {
            $t->id();
            $t->foreignId('payout_id')->unique()->constrained('business_wallet_payouts');
            $t->uuid('request_key')->unique();
            $t->string('status')->default('quoted')->index();
            $t->string('external_id')->nullable()->unique();
            $t->string('quote_id')->nullable();
            $t->text('bank_snapshot');
            $t->unsignedBigInteger('profile_id');
            $t->unsignedBigInteger('balance_id');
            $t->unsignedBigInteger('recipient_id')->nullable();
            $t->unsignedBigInteger('debit_minor');
            $t->unsignedBigInteger('fee_minor')->default(0);
            $t->unsignedBigInteger('target_minor')->default(0);
            $t->timestamp('expires_at')->nullable();
            $t->timestamp('submitted_at')->nullable();
            $t->timestamp('funding_attempted_at')->nullable();
            $t->timestamp('sent_at')->nullable();
            $t->timestamp('synced_at')->nullable();
            $t->string('wise_status')->nullable();
            $t->text('last_error')->nullable();
            $t->json('quote')->nullable();
            $t->json('history')->nullable();
            $t->unsignedBigInteger('created_by');
            $t->timestamps();
        });
    }
    public function down(): void
    {
        Schema::dropIfExists('provider_wise_transfers');
        Schema::table('business_wallet_payouts', fn (Blueprint $t) => $t->dropColumn('sandbox_only'));
    }
};
