<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::create('approval_decisions', function (Blueprint $table) {
            $table->id();
            $table->string('entity_type', 32);
            $table->string('entity_id', 64);
            $table->string('review_version', 64);
            $table->string('decision', 32);
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->unsignedBigInteger('venue_id')->nullable()->index();
            $table->unsignedBigInteger('business_id')->nullable()->index();
            $table->text('reason')->nullable();
            $table->json('reviewed');
            $table->timestamp('created_at');
            $table->unique(['entity_type', 'entity_id', 'review_version']);
        });
    }
    public function down(): void { Schema::dropIfExists('approval_decisions'); }
};
