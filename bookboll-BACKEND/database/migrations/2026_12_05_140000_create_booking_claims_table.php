<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('booking_claims', function (Blueprint $t) {
            $t->id();
            $t->foreignId('booking_id')->unique()->constrained()->cascadeOnDelete();
            $t->string('channel', 10);
            $t->string('contact', 191);
            $t->string('token_hash', 64)->unique();
            $t->dateTime('expires_at');
            $t->timestamp('claimed_at')->nullable();
            $t->foreignId('claimed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->string('delivery_status', 20)->default('pending');
            $t->timestamps();
        });
    }
    public function down(): void { Schema::dropIfExists('booking_claims'); }
};
