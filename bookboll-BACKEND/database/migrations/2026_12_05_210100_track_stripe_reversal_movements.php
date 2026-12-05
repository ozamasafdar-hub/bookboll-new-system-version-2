<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('stripe_reversal_movements', function (Blueprint $t) {
            $t->bigIncrements('sequence');
            $t->string('id')->unique();
            $t->string('charge_id')->index();
            $t->string('source_id')->index();
            $t->string('kind');
            $t->bigInteger('original_minor');
            $t->string('currency',3)->nullable();
            $t->bigInteger('amount_minor')->nullable();
            $t->bigInteger('fee_minor')->nullable();
            $t->bigInteger('net_minor')->nullable();
            $t->json('payment_ids');
            $t->json('allocations')->nullable();
            $t->unsignedBigInteger('wise_deposit_id')->nullable()->index();
            $t->timestamps();
        });
    }
    public function down(): void { Schema::dropIfExists('stripe_reversal_movements'); }
};
