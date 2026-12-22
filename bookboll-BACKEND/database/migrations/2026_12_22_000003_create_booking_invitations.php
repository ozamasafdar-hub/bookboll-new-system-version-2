<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A free link has no player limit. Paid inventory is a separate draft.
        Schema::create('booking_invitations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('owner_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('anchor_booking_id')->unique()->constrained('bookings')->cascadeOnDelete();
            $table->unsignedSmallInteger('policy_version');
            $table->json('schedule');
            $table->unsignedInteger('paid_places')->nullable();
            $table->unsignedInteger('claimed')->default(0);
            $table->unsignedInteger('version')->default(1);
            $table->boolean('paused')->default(false);
            $table->char('token_hash', 64)->unique();
            $table->text('token');
            $table->timestamps();
        });

        Schema::create('booking_invitation_guests', function (Blueprint $table) {
            $table->foreignId('invitation_id')->constrained('booking_invitations')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamp('joined_at');
            $table->primary(['invitation_id', 'user_id']);
        });

        // Only store identifiers on retries. Never cache a shareable URL or
        // return credentials that have since been replaced or paused.
        Schema::create('booking_invitation_requests', function (Blueprint $table) {
            $table->foreignId('owner_id')->constrained('users')->cascadeOnDelete();
            $table->uuid('retry_key');
            $table->primary(['owner_id', 'retry_key']);
            $table->foreignId('invitation_id')->constrained('booking_invitations')->cascadeOnDelete();
            $table->char('fingerprint', 64);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('booking_invitation_requests');
        Schema::dropIfExists('booking_invitation_guests');
        Schema::dropIfExists('booking_invitations');
    }
};
