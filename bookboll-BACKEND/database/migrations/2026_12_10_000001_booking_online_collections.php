<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        foreach (['businesses','venues','listings'] as $name) Schema::table($name, function (Blueprint $table) {
            $table->decimal('collection_commission_rate',5,2)->nullable();
        });
        Schema::create('booking_online_collections', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('booking_id')->constrained();
            $table->foreignId('source_payment_id')->constrained('payments');
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->unsignedBigInteger('payment_id')->nullable()->unique();
            $table->string('session_id')->nullable()->unique();
            $table->text('checkout_url')->nullable();
            $table->string('status')->default('creating');
            $table->string('currency',3);
            $table->unsignedBigInteger('amount_minor');
            $table->unsignedBigInteger('outstanding_minor');
            $table->unsignedBigInteger('fee_minor');
            $table->decimal('fee_rate',5,2);
            $table->string('fee_source');
            $table->json('context');
            $table->timestamp('expires_at');
            $table->timestamps();
            $table->index(['booking_id','status']);
        });
    }
    public function down(): void
    {
        Schema::dropIfExists('booking_online_collections');
        foreach (['businesses','venues','listings'] as $name) Schema::table($name, fn (Blueprint $table) => $table->dropColumn('collection_commission_rate'));
    }
};
