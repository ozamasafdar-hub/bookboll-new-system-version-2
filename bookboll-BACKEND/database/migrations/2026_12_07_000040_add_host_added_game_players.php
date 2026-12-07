<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void { Schema::table('game_join_requests', function (Blueprint $t) {
        $t->boolean('host_added')->default(false);
        $t->string('joiner_email',191)->nullable();
        $t->text('invitation_token')->nullable();
        $t->timestamp('invitation_claimed_at')->nullable();
        $t->json('invitation_delivery')->nullable();
    }); }
    public function down(): void { Schema::table('game_join_requests', fn(Blueprint $t) => $t->dropColumn(['host_added','joiner_email','invitation_token','invitation_claimed_at','invitation_delivery'])); }
};
