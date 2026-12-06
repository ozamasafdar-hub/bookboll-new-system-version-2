<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::table('class_programs',function(Blueprint $t){$t->unsignedBigInteger('operating_business_id')->nullable()->index();$t->string('operator_type',20)->nullable();});
        Schema::create('financial_contracts',function(Blueprint $t){
            $t->id(); $t->string('subject_type',20); $t->unsignedBigInteger('subject_id');
            $t->unsignedBigInteger('venue_id')->nullable()->index();
            $t->unsignedBigInteger('original_business_id')->nullable()->index(); $t->string('original_operator',20);
            $t->json('snapshot'); $t->timestamp('created_at')->useCurrent(); $t->unique(['subject_type','subject_id']);
        });
        Schema::create('venue_business_transfers',function(Blueprint $t){
            $t->id(); $t->uuid('reference')->unique(); $t->unsignedBigInteger('venue_id')->index();
            $t->unsignedBigInteger('from_business_id')->nullable(); $t->unsignedBigInteger('to_business_id')->nullable();
            $t->string('from_operator',20); $t->string('to_operator',20); $t->unsignedBigInteger('actor_id');
            $t->string('status',24)->default('review'); $t->timestamp('effective_at');
            $t->json('scope'); $t->json('impact'); $t->string('review_version',64); $t->string('idempotency_key',120)->nullable()->unique();
            $t->timestamp('approved_at')->nullable(); $t->timestamp('activated_at')->nullable(); $t->text('error')->nullable(); $t->timestamps();
        });
        Schema::create('venue_financial_handovers',function(Blueprint $t){
            $t->id(); $t->uuid('reference')->unique(); $t->unsignedBigInteger('venue_transfer_id')->index();
            $t->unsignedBigInteger('from_business_id')->nullable(); $t->unsignedBigInteger('to_business_id')->nullable();
            $t->string('status',24)->default('proposed'); $t->json('candidate'); $t->string('review_version',64);
            $t->unsignedBigInteger('created_by'); $t->unsignedBigInteger('reviewed_by')->nullable();
            $t->timestamp('approved_at')->nullable(); $t->timestamp('activated_at')->nullable(); $t->text('error')->nullable(); $t->timestamps();
        });
        Schema::create('financial_contract_assignments',function(Blueprint $t){
            $t->id(); $t->unsignedBigInteger('contract_id')->index(); $t->unsignedInteger('version');
            $t->unsignedBigInteger('business_id')->nullable()->index(); $t->string('operator',20); $t->timestamp('effective_at');
            $t->unsignedBigInteger('handover_id')->nullable()->index(); $t->json('terms'); $t->timestamp('created_at')->useCurrent();
            $t->unique(['contract_id','version']);
        });
    }
    public function down(): void {foreach(['financial_contract_assignments','venue_financial_handovers','venue_business_transfers','financial_contracts'] as $table) Schema::dropIfExists($table);Schema::table('class_programs',fn(Blueprint $t)=>$t->dropColumn(['operating_business_id','operator_type']));}
};
