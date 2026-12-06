<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('financial_handover_lots',function(Blueprint $t){
            $t->id();$t->unsignedBigInteger('handover_id')->index();$t->unsignedBigInteger('contract_id')->index();$t->unsignedBigInteger('payment_id')->unique();
            $t->unsignedBigInteger('source_business_id')->nullable()->index();$t->unsignedBigInteger('target_business_id')->nullable()->index();
            $t->string('cost_responsibility',24);$t->string('currency',3)->default('AUD');$t->json('evidence');
            $t->bigInteger('amount_minor')->default(0);$t->unsignedInteger('revision')->default(0);$t->timestamps();
        });
    }
    public function down(): void {Schema::dropIfExists('financial_handover_lots');}
};
