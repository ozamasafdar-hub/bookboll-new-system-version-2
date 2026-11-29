<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('bookboll_treasury_accounts', function (Blueprint $t) {
            $t->id();
            $t->string('mode', 24)->unique();
            $t->char('currency', 3)->default('AUD');
            $t->bigInteger('reserve_minor')->default(0);
            $t->text('bank')->nullable();
            $t->timestamp('synced_at')->nullable();
            $t->timestamps();
        });
        Schema::create('bookboll_treasury_transfers', function (Blueprint $t) {
            $t->id();
            $t->foreignId('account_id')->constrained('bookboll_treasury_accounts');
            $t->uuid('request_key')->unique();
            $t->string('status', 32)->default('quoted');
            $t->string('external_id')->nullable()->unique();
            $t->string('quote_id');
            $t->bigInteger('debit_minor');
            $t->bigInteger('fee_minor');
            $t->bigInteger('target_minor');
            $t->char('target_currency', 3);
            $t->decimal('exchange_rate', 20, 10)->default(1);
            $t->timestamp('expires_at');
            $t->text('bank_snapshot');
            $t->text('notes')->nullable();
            $t->json('quote');
            $t->json('history')->nullable();
            $t->foreignId('created_by')->constrained('users');
            $t->timestamp('sent_at')->nullable();
            $t->bigInteger('returned_minor')->default(0);
            $t->timestamps();
        });
        Schema::create('bookboll_treasury_entries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('account_id')->constrained('bookboll_treasury_accounts');
            $t->string('event_key', 190)->unique();
            $t->string('type', 32);
            $t->bigInteger('amount_minor');
            $t->string('description');
            $t->foreignId('transfer_id')->nullable()->constrained('bookboll_treasury_transfers');
            $t->foreignId('payment_id')->nullable()->constrained('payments');
            $t->foreignId('booking_id')->nullable()->constrained('bookings');
            $t->json('metadata')->nullable();
            $t->timestamps();
        });
    }
    public function down(): void
    {
        Schema::dropIfExists('bookboll_treasury_entries');
        Schema::dropIfExists('bookboll_treasury_transfers');
        Schema::dropIfExists('bookboll_treasury_accounts');
    }
};
