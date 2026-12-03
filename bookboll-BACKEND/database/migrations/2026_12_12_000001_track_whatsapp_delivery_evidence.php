<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_outbound', function (Blueprint $table) {
            $table->unsignedInteger('error_code')->nullable();
            $table->boolean('accepted_by_meta')->nullable();
            $table->string('sender_phone_number_id', 64)->nullable();
        });
        Schema::table('whatsapp_inbound', function (Blueprint $table) {
            $table->string('signature_scope', 32)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_inbound', fn (Blueprint $table) => $table->dropColumn('signature_scope'));
        Schema::table('whatsapp_outbound', fn (Blueprint $table) => $table->dropColumn(['error_code', 'accepted_by_meta', 'sender_phone_number_id']));
    }
};
