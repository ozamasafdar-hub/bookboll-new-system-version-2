<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('booking_invitation_guests', function (Blueprint $table) {
            $table->uuid('visit_id')->nullable()->unique();
            $table->string('admission', 16)->default('free');
            $table->timestamp('left_at')->nullable();
            $table->index(['user_id', 'left_at']);
        });

        // Preserve existing visits and issue each participant a private handle.
        DB::table('booking_invitation_guests')->select('invitation_id', 'user_id')
            ->orderBy('invitation_id')->orderBy('user_id')->each(function ($guest) {
                DB::table('booking_invitation_guests')->where((array) $guest)
                    ->whereNull('visit_id')->update(['visit_id' => (string) Str::uuid()]);
            });
    }

    public function down(): void
    {
        Schema::table('booking_invitation_guests', function (Blueprint $table) {
            $table->dropUnique(['visit_id']);
            $table->dropIndex(['user_id', 'left_at']);
            $table->dropColumn(['visit_id', 'admission', 'left_at']);
        });
    }
};
