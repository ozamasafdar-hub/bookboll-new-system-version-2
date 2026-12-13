<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('customer_documents',function(Blueprint $t){
            $t->id();
            $t->string('kind',20);
            $t->unsignedBigInteger('source_id');
            $t->unique(['kind','source_id']);
            $t->unsignedBigInteger('customer_id')->nullable();
            $t->index(['customer_id','id']);
            $t->string('reference',128);
            $t->json('snapshot');
            $t->unsignedInteger('generation')->default(1);
            $t->timestamp('emailed_at')->nullable();
            $t->timestamps();
        });
    }
    public function down(): void { Schema::dropIfExists('customer_documents'); }
};
