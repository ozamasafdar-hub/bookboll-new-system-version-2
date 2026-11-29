<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['businesses', 'venues', 'listings'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->decimal('offline_commission_rate', 5, 2)->nullable());
        }
        Schema::create('business_wallets', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained();
            $t->string('currency', 3);
            $t->boolean('auto_payout')->default(true);
            $t->string('timezone')->default('Asia/Qatar');
            $t->text('bank_details')->nullable();
            $t->string('bank_last4', 4)->nullable();
            $t->string('bank_country', 2)->nullable();
            $t->foreignId('bank_updated_by')->nullable()->constrained('users');
            $t->timestamp('bank_updated_at')->nullable();
            $t->timestamps();
            $t->unique(['business_id', 'currency']);
        });
        Schema::create('business_wallet_payouts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('wallet_id')->constrained('business_wallets');
            $t->string('cycle', 7);
            $t->bigInteger('amount_minor');
            $t->string('status')->default('pending');
            $t->text('bank_snapshot');
            $t->text('notes')->nullable();
            $t->string('receipt_path')->nullable();
            $t->foreignId('paid_by')->nullable()->constrained('users');
            $t->timestamp('paid_at')->nullable();
            $t->timestamps();
            $t->index(['wallet_id', 'cycle']);
        });
        Schema::create('business_wallet_entries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('wallet_id')->constrained('business_wallets');
            $t->string('event_key', 190)->unique();
            $t->string('type', 40);
            $t->bigInteger('amount_minor');
            $t->foreignId('booking_id')->nullable()->constrained();
            $t->foreignId('payment_id')->nullable()->constrained();
            $t->foreignId('payout_id')->nullable()->constrained('business_wallet_payouts');
            $t->timestamp('available_at')->index();
            $t->string('channel', 20)->nullable();
            $t->text('description');
            $t->json('metadata')->nullable();
            $t->timestamps();
            $t->index(['wallet_id', 'available_at']);
        });
        Schema::table('payment_refunds', fn (Blueprint $t) => $t->string('requested_for', 20)->default('bookboll'));
        Schema::table('payments', fn (Blueprint $t) => $t->json('processor_adjustment')->nullable());
        // Business wallet charges are not customer receipts or Stripe charges.
        DB::statement("ALTER TABLE payments MODIFY COLUMN type VARCHAR(40) NOT NULL DEFAULT 'full', MODIFY COLUMN method VARCHAR(32) NOT NULL DEFAULT 'cash'");
        // Change global defaults only. Preserve every country/city/business/venue/listing exception.
        $row = DB::table('market_settings')->where('scope', 'global')->where('scope_id', 0)->first();
        $values = $row ? json_decode($row->values, true) : [];
        $values['facility'] = 10;
        $values['site'] = 10;
        DB::table('market_settings')->updateOrInsert(['scope' => 'global', 'scope_id' => 0], ['values' => json_encode($values), 'updated_at' => now(), 'created_at' => $row->created_at ?? now()]);
    }

    public function down(): void
    {
        Schema::table('payment_refunds', fn (Blueprint $t) => $t->dropColumn('requested_for'));
        Schema::table('payments', fn (Blueprint $t) => $t->dropColumn('processor_adjustment'));
        Schema::dropIfExists('business_wallet_entries');
        Schema::dropIfExists('business_wallet_payouts');
        Schema::dropIfExists('business_wallets');
        foreach (['businesses', 'venues', 'listings'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn('offline_commission_rate'));
        }
    }
};
