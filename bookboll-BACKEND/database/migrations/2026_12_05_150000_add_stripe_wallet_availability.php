<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // Status evidence only. Provider amounts remain in the append-only wallet ledger.
        Schema::create('stripe_wallet_charges', function (Blueprint $t) {
            $t->string('charge_id')->primary();
            $t->string('balance_transaction_id')->nullable()->unique();
            $t->string('currency', 3)->nullable();
            $t->string('status', 20)->default('unknown');
            $t->dateTime('available_on')->nullable();
            $t->dateTime('checked_at')->nullable();
            $t->dateTime('next_check_at')->nullable()->index();
            $t->string('error_code', 60)->nullable();
            $t->timestamps();
        });
        Schema::create('stripe_wallet_payouts', function (Blueprint $t) {
            $t->string('payout_id')->primary();
            $t->boolean('automatic');
            $t->string('currency', 3);
            $t->string('status', 20);
            $t->string('reconciliation_status', 30);
            $t->dateTime('payout_created_at');
            $t->dateTime('arrival_at')->nullable();
            $t->dateTime('paid_at')->nullable();
            $t->dateTime('checked_at');
            $t->dateTime('transactions_synced_at')->nullable();
            $t->timestamps();
        });
        Schema::create('stripe_wallet_payout_items', function (Blueprint $t) {
            $t->string('payout_id');
            $t->string('balance_transaction_id');
            $t->string('charge_id')->index();
            $t->string('currency', 3);
            $t->primary(['payout_id', 'balance_transaction_id'], 'stripe_wallet_payout_item_pk');
            $t->foreign('payout_id')->references('payout_id')->on('stripe_wallet_payouts')->cascadeOnDelete();
        });
        Schema::table('business_wallet_entries', function (Blueprint $t) {
            $t->boolean('stripe_settlement_required')->default(false)->index();
        });
        $this->backfill();
    }

    public function backfill(): void
    {
        // Keep historical amounts, dates, event keys and payout debits intact.
        // Original credits and their held reversals share the original maturity timestamp.
        DB::statement("UPDATE business_wallet_entries e
            JOIN business_wallet_entries credit ON credit.wallet_id=e.wallet_id
                AND credit.payment_id=e.payment_id AND credit.type='online_payment'
            SET e.stripe_settlement_required=1
            WHERE e.payment_id IS NOT NULL AND (
                e.type IN ('online_payment','platform_fee')
                OR e.event_key LIKE 'membership:%:refund:%'
                OR (e.available_at=credit.available_at AND e.type IN
                    ('processing_fee','refund','fee_reversal','refund_failed','processor_reversal','processor_recovery')
                    AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(e.metadata,'$.timing')),'held') <> 'immediate'
                    AND e.event_key NOT LIKE 'settlement-cost:%:immediate:%'
                    AND e.event_key NOT LIKE '%:retained%'
                    AND e.event_key NOT LIKE 'membership:%:cost-immediate')
            )");
    }

    public function down(): void
    {
        Schema::table('business_wallet_entries', fn (Blueprint $t) => $t->dropColumn('stripe_settlement_required'));
        Schema::dropIfExists('stripe_wallet_payout_items');
        Schema::dropIfExists('stripe_wallet_payouts');
        Schema::dropIfExists('stripe_wallet_charges');
    }
};
