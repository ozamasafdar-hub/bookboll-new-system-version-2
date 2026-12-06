<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('listings', fn (Blueprint $t) => $t->json('comeback_offer')->nullable());
        Schema::table('promocodes', function (Blueprint $t) {
            $t->string('currency', 3)->nullable();
            $t->json('funding_snapshot')->nullable();
            $t->json('channels')->nullable();
        });
        Schema::table('booking_comeback_offers', function (Blueprint $t) {
            $t->unsignedBigInteger('listing_id')->nullable();
            $t->dropUnique(['user_id', 'venue_id']);
            $t->unique(['user_id', 'listing_id']);
        });
    }

    public function down(): void
    {
        // Issued listing offers cannot be collapsed back into a user/venue unique key.
        // Preserve their audit records when rolling back application code.
    }
};
