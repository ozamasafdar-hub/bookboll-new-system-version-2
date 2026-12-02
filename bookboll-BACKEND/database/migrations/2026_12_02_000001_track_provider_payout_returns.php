<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('provider_wise_transfers', function (Blueprint $t) {
            $t->timestamp('cancel_requested_at')->nullable();
            $t->unsignedBigInteger('cancel_requested_by')->nullable();
            $t->text('cancel_reason')->nullable();
            $t->timestamp('resolved_at')->nullable();
            $t->unsignedBigInteger('returned_minor')->default(0);
            $t->json('return_evidence')->nullable();
        });
        Schema::table('business_wallet_payouts', function (Blueprint $t) {
            $t->foreignId('replacement_of')->nullable()->unique()->constrained('business_wallet_payouts');
        });
    }
    public function down(): void
    {
        Schema::table('business_wallet_payouts', fn (Blueprint $t) => $t->dropConstrainedForeignId('replacement_of'));
        Schema::table('provider_wise_transfers', fn (Blueprint $t) => $t->dropColumn(['cancel_requested_at','cancel_requested_by','cancel_reason','resolved_at','returned_minor','return_evidence']));
    }
};
