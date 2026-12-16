<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('refund_deliveries', function (Blueprint $t) {
            $t->string('event_id')->primary();
            $t->string('charge_id')->index();
            $t->string('refund_id')->nullable();
            $t->string('event_type');
            $t->timestamp('received_at');
        });
        Schema::create('refund_rechecks', function (Blueprint $t) {
            $t->id();
            $t->string('charge_id')->index();
            $t->unsignedBigInteger('actor_id');
            $t->string('fingerprint',64);
            $t->string('issue')->nullable();
            $t->timestamp('checked_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('refund_rechecks');
        Schema::dropIfExists('refund_deliveries');
    }
};
