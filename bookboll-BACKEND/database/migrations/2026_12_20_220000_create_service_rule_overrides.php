<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_rule_overrides', function (Blueprint $table) {
            $table->id();
            $table->string('scope', 12);
            $table->unsignedBigInteger('target_id');
            $table->string('rule_key', 64);
            $table->text('value');
            // All timestamps here are UTC. Keep expired and withdrawn approvals for the audit trail.
            $table->dateTime('starts_at');
            $table->dateTime('ends_at')->nullable();
            $table->dateTime('approved_at');
            $table->unsignedBigInteger('approved_by');
            $table->dateTime('revoked_at')->nullable();
            $table->unsignedBigInteger('revoked_by')->nullable();
            $table->index(['scope', 'target_id', 'revoked_at', 'starts_at'], 'service_rule_target');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_rule_overrides');
    }
};
