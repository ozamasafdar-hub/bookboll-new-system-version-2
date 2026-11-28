<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::create('provider_member_plans', function (Blueprint $t) {
            $t->id(); $t->foreignId('program_id')->constrained('class_programs')->restrictOnDelete();
            $t->string('name',120); $t->string('interval',20); $t->decimal('amount',12,2); $t->string('currency',3);
            $t->boolean('active')->default(true); $t->text('description')->nullable(); $t->unsignedBigInteger('created_by'); $t->timestamps();
        });
        Schema::table('provider_members', function (Blueprint $t) {
            $t->foreignId('plan_id')->nullable()->constrained('provider_member_plans')->restrictOnDelete();
            $t->string('billing_interval',20)->default('once'); $t->string('plan_name',120)->nullable();
            $t->date('billing_anchor')->nullable(); $t->date('next_due_on')->nullable(); $t->boolean('billing_initialized')->default(false);
        });
        Schema::create('provider_member_charges', function (Blueprint $t) {
            $t->id(); $t->foreignId('member_id')->constrained('provider_members')->restrictOnDelete();
            $t->date('period_start'); $t->date('period_end')->nullable(); $t->date('due_on');
            $t->decimal('amount',12,2); $t->string('currency',3); $t->timestamps();
            $t->unique(['member_id','period_start']); $t->index('due_on');
        });
        Schema::table('provider_member_payments', function (Blueprint $t) {
            $t->foreignId('charge_id')->nullable()->constrained('provider_member_charges')->restrictOnDelete();
        });
        Schema::create('provider_member_classes', function (Blueprint $t) {
            $t->id(); $t->foreignId('program_id')->constrained('class_programs')->restrictOnDelete();
            $t->foreignId('plan_id')->nullable()->constrained('provider_member_plans')->restrictOnDelete();
            $t->string('name',120); $t->string('coach',120)->nullable(); $t->date('starts_on'); $t->date('ends_on')->nullable();
            $t->json('weekdays'); $t->time('starts_at'); $t->time('ends_at'); $t->boolean('active')->default(true); $t->date('stopped_on')->nullable();
            $t->unsignedBigInteger('created_by'); $t->timestamps();
        });
        Schema::create('provider_member_class_dates', function (Blueprint $t) {
            $t->id(); $t->foreignId('class_id')->constrained('provider_member_classes')->restrictOnDelete(); $t->date('held_on');
            $t->boolean('cancelled')->default(false); $t->string('reason',500)->nullable(); $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps(); $t->unique(['class_id','held_on']);
        });
        Schema::table('provider_member_attendance', function (Blueprint $t) {
            $t->foreignId('class_date_id')->nullable()->constrained('provider_member_class_dates')->restrictOnDelete();
            $t->unique(['member_id','class_date_id']);
        });
    }
    public function down(): void {
        Schema::table('provider_member_attendance', function (Blueprint $t) { $t->dropUnique(['member_id','class_date_id']); $t->dropConstrainedForeignId('class_date_id'); });
        Schema::dropIfExists('provider_member_class_dates'); Schema::dropIfExists('provider_member_classes');
        Schema::table('provider_member_payments', fn(Blueprint $t) => $t->dropConstrainedForeignId('charge_id'));
        Schema::dropIfExists('provider_member_charges');
        Schema::table('provider_members', function (Blueprint $t) { $t->dropConstrainedForeignId('plan_id'); $t->dropColumn(['billing_interval','plan_name','billing_anchor','next_due_on','billing_initialized']); });
        Schema::dropIfExists('provider_member_plans');
    }
};
