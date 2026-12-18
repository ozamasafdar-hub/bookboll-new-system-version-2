<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('provider_tax_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            // No row means inherit. A row with no group explicitly stops inheritance.
            $table->foreignId('group_id')->nullable()->constrained('provider_tax_groups')->restrictOnDelete();
            foreach (['venue_id' => 'venues', 'listing_id' => 'listings', 'program_id' => 'class_programs',
                'addon_link_id' => 'add_on_listing'] as $key => $target) {
                $table->foreignId($key)->nullable()->constrained($target)->cascadeOnDelete();
                $table->unique(['business_id', $key]);
            }
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('provider_tax_assignments');
    }
};
