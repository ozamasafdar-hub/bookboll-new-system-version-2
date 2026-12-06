<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accounting_processor_movements', function (Blueprint $t) {
            $t->id();
            $t->foreignId('scope_id')->constrained('accounting_scopes')->restrictOnDelete();
            $t->string('external_id', 120);
            $t->char('currency', 3);
            $t->bigInteger('net_minor');
            $t->char('facts_hash', 64);
            $t->json('facts');
            $t->boolean('unallocated');
            $t->dateTime('recorded_at');
            $t->unique(['scope_id', 'external_id'], 'accounting_processor_identity');
        });
        Schema::create('accounting_processor_links', function (Blueprint $t) {
            $t->id();
            $t->foreignId('movement_id')->constrained('accounting_processor_movements')->restrictOnDelete();
            // A journal event's cash can belong to only one external movement.
            $t->foreignId('event_id')->unique()->constrained('accounting_events')->restrictOnDelete();
        });
        foreach (['accounting_processor_movements', 'accounting_processor_links'] as $table) {
            foreach (['UPDATE', 'DELETE'] as $operation) {
                $name = $table.'_no_'.strtolower($operation);
                if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
                    DB::unprepared("CREATE TRIGGER $name BEFORE $operation ON $table FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Accounting records are append-only'");
                } elseif (DB::getDriverName() === 'sqlite') {
                    DB::unprepared("CREATE TRIGGER $name BEFORE $operation ON $table BEGIN SELECT RAISE(ABORT, 'Accounting records are append-only'); END");
                } else {
                    throw new RuntimeException('Processor reconciliation immutability requires a supported database.');
                }
            }
        }
    }

    public function down(): void
    {
        if (DB::table('accounting_processor_movements')->exists()) {
            throw new RuntimeException('Cannot roll back populated processor reconciliation.');
        }
        Schema::dropIfExists('accounting_processor_links');
        Schema::dropIfExists('accounting_processor_movements');
    }
};
