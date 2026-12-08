<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void { Schema::table('payment_refunds',fn(Blueprint $t)=>$t->json('booking_actions')->nullable()); }
    public function down(): void { Schema::table('payment_refunds',fn(Blueprint $t)=>$t->dropColumn('booking_actions')); }
};
