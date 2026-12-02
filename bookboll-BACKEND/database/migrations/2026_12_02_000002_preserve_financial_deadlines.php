<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // On MariaDB installations without explicit_defaults_for_timestamp, the
        // first non-null TIMESTAMP implicitly becomes ON UPDATE CURRENT_TIMESTAMP.
        // Financial deadlines must remain fixed when metadata or status changes.
        // DATETIME preserves the stored values and has no implicit update clause.
        Schema::table('business_wallet_entries', fn (Blueprint $t) => $t->dateTime('available_at')->change());
        Schema::table('bookboll_treasury_transfers', fn (Blueprint $t) => $t->dateTime('expires_at')->change());
    }

    public function down(): void
    {
        // Explicit defaults also prevent implicit ON UPDATE on older MariaDB.
        Schema::table('business_wallet_entries', fn (Blueprint $t) => $t->timestamp('available_at')->useCurrent()->change());
        Schema::table('bookboll_treasury_transfers', fn (Blueprint $t) => $t->timestamp('expires_at')->useCurrent()->change());
    }
};
