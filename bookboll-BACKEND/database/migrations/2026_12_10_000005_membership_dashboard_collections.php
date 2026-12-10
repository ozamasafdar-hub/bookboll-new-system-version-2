<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        foreach (['businesses','venues','class_programs'] as $name) Schema::table($name, function (Blueprint $table) {
            $table->decimal('membership_collection_commission_rate',5,2)->nullable();
        });
        Schema::table('provider_members', fn (Blueprint $table) => $table->boolean('access_payment_pending')->default(false)->index());
    }
    public function down(): void {
        Schema::table('provider_members', fn (Blueprint $table) => $table->dropColumn('access_payment_pending'));
        foreach (['businesses','venues','class_programs'] as $name) Schema::table($name, fn (Blueprint $table) => $table->dropColumn('membership_collection_commission_rate'));
    }
};
