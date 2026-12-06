<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up():void { Schema::table('provider_member_payments',fn(Blueprint $table)=>$table->json('financial_context')->nullable()); }
    public function down():void { Schema::table('provider_member_payments',fn(Blueprint $table)=>$table->dropColumn('financial_context')); }
};
