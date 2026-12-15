<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('hosted_games', function (Blueprint $table) {
            $table->unsignedInteger('player_link_version')->default(1);
            $table->boolean('player_link_auto_approve')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('hosted_games', function (Blueprint $table) {
            $table->dropColumn(['player_link_version', 'player_link_auto_approve']);
        });
    }
};
