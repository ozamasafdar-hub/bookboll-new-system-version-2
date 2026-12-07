<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void { Schema::create('payment_refund_reviews',function(Blueprint $t){
        $t->id();$t->unsignedBigInteger('payment_id')->unique();$t->unsignedBigInteger('business_id')->index();
        $t->unsignedBigInteger('requested_by');$t->string('reason',1000);$t->string('status')->default('pending');
        $t->unsignedBigInteger('resolved_by')->nullable();$t->unsignedBigInteger('refund_id')->nullable();$t->timestamps();
    }); }
    public function down(): void { Schema::dropIfExists('payment_refund_reviews'); }
};
