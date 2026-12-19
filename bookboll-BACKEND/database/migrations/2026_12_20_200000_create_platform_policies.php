<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('platform_policies', function (Blueprint $table) {
            $table->id();
            $table->string('workspace', 64);
            $table->string('document', 24);
            // One mutable draft (zero) serializes the append-only releases for each document.
            $table->unsignedInteger('version');
            $table->unsignedInteger('revision')->default(0);
            $table->unsignedBigInteger('editor_id')->nullable();
            $table->unsignedBigInteger('publisher_id')->nullable();
            $table->longText('content')->nullable();
            $table->longText('snapshot')->nullable();
            $table->dateTime('effective_at')->nullable();
            $table->timestamps();
            $table->unique(['workspace','document','version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_policies');
    }
};
