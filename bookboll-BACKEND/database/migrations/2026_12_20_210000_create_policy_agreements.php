<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('policy_agreements', function (Blueprint $table) {
            $table->id();
            // The release contains the immutable bilingual text. The only deletable
            // releases are disposable test versions in the preview workspace.
            $table->foreignId('policy_id')->constrained('platform_policies')->cascadeOnDelete();
            $table->unsignedBigInteger('user_id')->index();
            $table->unsignedBigInteger('business_id')->nullable()->index();
            $table->unsignedBigInteger('subject_id');
            $table->string('role', 40);
            $table->string('locale', 5);
            $table->string('surface', 24);
            $table->dateTime('accepted_at');
            $table->unique(['policy_id','subject_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('policy_agreements');
    }
};
