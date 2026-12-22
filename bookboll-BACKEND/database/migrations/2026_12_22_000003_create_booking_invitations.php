<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A limit belongs to a host and time window, never to a credential or
        // an individual court. Two links can refer to the same saved limit.
        Schema::create('booking_invitation_windows', function (Blueprint $table) {
            $table->char('window_key', 64)->primary();
            $table->foreignId('owner_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('anchor_booking_id')->constrained('bookings')->cascadeOnDelete();
            $table->unsignedInteger('places');
            $table->unsignedInteger('claimed')->default(0);
        });

        Schema::create('booking_invitations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('owner_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('anchor_booking_id')->constrained('bookings')->cascadeOnDelete();
            $table->string('label', 128);
            $table->string('approval', 16);
            $table->unsignedSmallInteger('policy_version');
            $table->json('schedule');
            $table->unsignedInteger('places');
            $table->unsignedInteger('version')->default(1);
            $table->boolean('paused')->default(false);
            $table->char('token_hash', 64)->unique();
            $table->text('token');
            $table->timestamps();
        });

        // Only store identifiers on retries. Never cache a shareable URL or
        // return credentials that have since been replaced or paused.
        Schema::create('booking_invitation_requests', function (Blueprint $table) {
            $table->foreignId('owner_id')->constrained('users')->cascadeOnDelete();
            $table->uuid('retry_key');
            $table->primary(['owner_id', 'retry_key']);
            $table->foreignId('anchor_booking_id')->constrained('bookings')->cascadeOnDelete();
            $table->char('fingerprint', 64);
            $table->json('invitation_ids');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('booking_invitation_requests');
        Schema::dropIfExists('booking_invitations');
        Schema::dropIfExists('booking_invitation_windows');
    }
};
