<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void { Schema::table('payment_refund_reviews',fn(Blueprint $t)=>$t->unsignedBigInteger('business_id')->nullable()->change()); }
    public function down(): void { /* Review history must remain available. */ }
};
