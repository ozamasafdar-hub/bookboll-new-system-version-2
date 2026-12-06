<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accounting_scopes', function (Blueprint $t) {
            $t->id();
            $t->char('scope_key', 64)->unique();
            $t->string('environment', 32);
            $t->string('entity', 100);
            $t->string('processor_account', 100);
            $t->string('namespace', 100);
            $t->dateTime('created_at');
        });
        Schema::create('accounting_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('scope_id')->constrained('accounting_scopes')->restrictOnDelete();
            $t->char('event_key', 64)->unique();
            $t->string('movement_id', 160);
            $t->string('purpose', 80);
            $t->string('allocation_id', 120);
            $t->string('actor', 160);
            $t->string('reason', 500);
            $t->string('policy_version', 80);
            $t->dateTime('occurred_at');
            $t->dateTime('recorded_at');
            $t->char('payload_hash', 64);
            $t->json('source');
            $t->foreignId('reversal_of')->nullable()->unique()->constrained('accounting_events')->restrictOnDelete();
            $t->index(['scope_id', 'purpose']);
        });
        Schema::create('accounting_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('event_id')->constrained('accounting_events')->restrictOnDelete();
            $t->string('account', 40);
            $t->string('owner', 100);
            $t->char('currency', 3);
            $t->string('location', 100);
            $t->string('lot', 120)->default('');
            $t->string('side', 6);
            $t->bigInteger('amount_minor');
            $t->index(['owner', 'currency', 'account']);
        });
        Schema::create('accounting_evidence', function (Blueprint $t) {
            $t->id();
            $t->foreignId('scope_id')->constrained('accounting_scopes')->restrictOnDelete();
            $t->string('source_id', 160);
            $t->char('payload_hash', 64);
            $t->json('payload');
            $t->dateTime('observed_at');
            $t->unique(['scope_id', 'source_id', 'payload_hash'], 'accounting_evidence_version');
        });
        Schema::create('accounting_debts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('scope_id')->constrained('accounting_scopes')->restrictOnDelete();
            $t->string('debt_key', 120);
            $t->string('owner', 100);
            $t->char('currency', 3);
            $t->bigInteger('amount_minor');
            $t->boolean('provisional')->default(false);
            $t->dateTime('due_at');
            $t->foreignId('event_id')->unique()->constrained('accounting_events')->restrictOnDelete();
            $t->unique(['scope_id', 'debt_key']);
        });
        Schema::create('accounting_debt_collections', function (Blueprint $t) {
            $t->id();
            $t->foreignId('debt_id')->constrained('accounting_debts')->restrictOnDelete();
            $t->string('funding_key', 120);
            $t->bigInteger('original_minor');
            $t->bigInteger('settlement_minor');
            $t->foreignId('event_id')->unique()->constrained('accounting_events')->restrictOnDelete();
            $t->json('conversion');
        });
        Schema::create('accounting_debt_reductions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('debt_id')->constrained('accounting_debts')->restrictOnDelete();
            $t->foreignId('event_id')->constrained('accounting_events')->restrictOnDelete();
            $t->bigInteger('amount_minor');
            $t->unique(['debt_id', 'event_id']);
        });
        // Triggers protect against query-builder updates/deletes too. The production
        // DB role must separately deny DDL/TRUNCATE; triggers cannot police a DBA.
        foreach (['accounting_events', 'accounting_lines', 'accounting_evidence', 'accounting_debts', 'accounting_debt_collections', 'accounting_debt_reductions'] as $table) {
            foreach (['UPDATE', 'DELETE'] as $operation) {
                $name = $table.'_no_'.strtolower($operation);
                if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
                    DB::unprepared("CREATE TRIGGER $name BEFORE $operation ON $table FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Accounting records are append-only'");
                } elseif (DB::getDriverName() === 'sqlite') {
                    DB::unprepared("CREATE TRIGGER $name BEFORE $operation ON $table BEGIN SELECT RAISE(ABORT, 'Accounting records are append-only'); END");
                } else {
                    throw new RuntimeException('Journal immutability must be configured for this database driver.');
                }
            }
        }
    }

    public function down(): void
    {
        // A deployed journal must be archived/reconciled, never silently dropped.
        if (DB::table('accounting_events')->exists() || DB::table('accounting_evidence')->exists()) {
            throw new RuntimeException('Cannot roll back a populated accounting journal.');
        }
        foreach (['accounting_debt_reductions', 'accounting_debt_collections', 'accounting_debts', 'accounting_evidence', 'accounting_lines', 'accounting_events', 'accounting_scopes'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
