<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('stripe_fee_reports', function (Blueprint $table) {
            $table->id();
            $table->string('charge_id')->unique();
            $table->string('fingerprint', 64);
            $table->string('status')->default('pending');
            $table->string('report_id')->nullable();
            $table->boolean('livemode')->nullable();
            $table->json('extracted_rows')->nullable();
            $table->string('message', 500)->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamps();
        });
    }
    public function down(): void { Schema::dropIfExists('stripe_fee_reports'); }
};
