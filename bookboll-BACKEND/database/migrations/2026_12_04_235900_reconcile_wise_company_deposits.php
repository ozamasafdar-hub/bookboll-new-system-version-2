<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('bookboll_wise_deposits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained('bookboll_treasury_accounts');
            $table->string('wise_reference', 160)->unique();
            $table->string('stripe_payout', 160)->unique();
            $table->string('wise_balance');
            $table->bigInteger('received_minor');
            $table->bigInteger('company_minor');
            $table->timestamp('received_at');
            $table->timestamps();
        });
        Schema::table('bookboll_treasury_entries', function (Blueprint $table) {
            $table->foreignId('wise_deposit_id')->nullable()->constrained('bookboll_wise_deposits');
        });
    }

    public function down(): void
    {
        Schema::table('bookboll_treasury_entries', fn (Blueprint $table) => $table->dropConstrainedForeignId('wise_deposit_id'));
        Schema::dropIfExists('bookboll_wise_deposits');
    }
};
