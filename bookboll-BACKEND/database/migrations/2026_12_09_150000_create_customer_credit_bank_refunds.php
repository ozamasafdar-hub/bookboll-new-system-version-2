<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void { Schema::create('customer_credit_bank_refunds', function(Blueprint $t) {
        $t->id(); $t->unsignedBigInteger('credit_id')->index(); $t->unsignedBigInteger('requested_by');
        $t->string('idempotency_key',100)->unique(); $t->string('charge_id')->index();
        $t->string('stripe_refund_id')->nullable()->unique(); $t->string('currency',3);
        $t->unsignedBigInteger('amount_minor'); $t->unsignedBigInteger('backing_minor');
        $t->string('status',30); $t->string('reason'); $t->json('processor')->nullable(); $t->timestamps();
    }); }
    public function down(): void { Schema::dropIfExists('customer_credit_bank_refunds'); }
};
