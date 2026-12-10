<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::table('booking_payment_links', function (Blueprint $t) {
            $t->dateTime('cancel_unpaid_at')->nullable()->index();
            $t->dateTime('deadline_processed_at')->nullable();
            $t->unsignedSmallInteger('cancel_after_minutes')->nullable();
        });
    }
    public function down(): void {
        Schema::table('booking_payment_links', fn (Blueprint $t) => $t->dropColumn(['cancel_unpaid_at','deadline_processed_at','cancel_after_minutes']));
    }
};
