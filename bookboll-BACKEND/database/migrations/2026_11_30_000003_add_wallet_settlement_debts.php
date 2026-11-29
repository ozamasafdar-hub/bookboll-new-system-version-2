<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->text('wallet_bank_profile')->nullable();
        });
        Schema::create('business_wallet_debts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('business_id')->index();
            $table->unsignedBigInteger('booking_id')->index();
            $table->string('event_key')->unique();
            $table->string('type', 40);
            $table->char('currency', 3);
            $table->bigInteger('amount_minor');
            $table->unsignedBigInteger('wallet_entry_id')->nullable();
            $table->unsignedBigInteger('charge_record_id')->nullable();
            $table->json('conversion')->nullable();
            $table->timestamp('converted_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('business_wallet_debts');
        Schema::table('businesses', fn (Blueprint $table) => $table->dropColumn('wallet_bank_profile'));
    }
};
