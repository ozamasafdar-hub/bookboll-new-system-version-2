<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('notification_deliveries', function (Blueprint $t) {
            $t->id();
            $t->char('dedupe_key', 64)->unique();
            $t->string('event', 48);
            $t->string('source', 24);
            $t->unsignedBigInteger('source_id');
            $t->string('revision', 64);
            $t->string('audience', 16);
            $t->unsignedBigInteger('recipient_id')->nullable();
            $t->unsignedBigInteger('business_id')->nullable();
            $t->string('channel', 16);
            $t->string('state', 16)->default('pending');
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->unsignedBigInteger('due_at');
            $t->unsignedBigInteger('lease_until')->nullable();
            $t->uuid('lease')->nullable();
            $t->string('reason', 64)->nullable();
            $t->timestamps();
            $t->index(['state','due_at']);
            $t->index(['state','lease_until']);
            $t->index(['source','source_id','event']);
        });
        Schema::table('bookings', function (Blueprint $t) {
            $t->uuid('notification_revision')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('bookings', fn (Blueprint $t) => $t->dropColumn('notification_revision'));
        Schema::dropIfExists('notification_deliveries');
    }
};
