<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::create('booking_payment_links', function (Blueprint $t) {
            $t->id();
            $t->string('token_hash',64)->unique();
            $t->text('token_encrypted');
            $t->unsignedBigInteger('actor_id');
            $t->json('collection_ids');
            $t->boolean('requires_account')->default(false);
            $t->unsignedBigInteger('claimed_by')->nullable();
            $t->string('status')->default('offered');
            $t->string('session_id')->nullable()->unique();
            $t->text('checkout_url')->nullable();
            $t->dateTime('expires_at');
            $t->timestamps();
        });
        Schema::table('booking_online_collections', function (Blueprint $t) {
            $t->unsignedBigInteger('booking_payment_link_id')->nullable()->index();
            // Legacy MySQL can auto-update the first TIMESTAMP on every row update.
            $t->dateTime('expires_at')->change();
            $t->dropUnique('booking_online_collections_session_id_unique');
            $t->index('session_id');
        });
    }
    public function down(): void {
        Schema::table('booking_online_collections', function (Blueprint $t) {
            $t->dropColumn('booking_payment_link_id');
            $t->dropIndex(['session_id']);
            // Grouped historical sessions must remain readable after rollback.
        });
        Schema::dropIfExists('booking_payment_links');
    }
};
