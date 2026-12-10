<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::table('membership_collections', fn(Blueprint $t) => $t->timestamp('expires_at')->nullable()->index());
        Schema::table('provider_member_payments', fn(Blueprint $t) => $t->uuid('collection_reference')->nullable()->index());
    }
    public function down(): void {
        Schema::table('provider_member_payments', fn(Blueprint $t) => $t->dropColumn('collection_reference'));
        Schema::table('membership_collections', fn(Blueprint $t) => $t->dropColumn('expires_at'));
    }
};
