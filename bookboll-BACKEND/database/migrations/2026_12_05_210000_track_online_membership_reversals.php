<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::table('provider_member_payments', function (Blueprint $table) {
            $table->decimal('reversed_amount', 12, 2)->default(0);
        });
    }
    public function down(): void {
        Schema::table('provider_member_payments', fn (Blueprint $table) => $table->dropColumn('reversed_amount'));
    }
};
