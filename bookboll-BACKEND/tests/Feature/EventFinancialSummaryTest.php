<?php

use App\Services\EventFinancialSummary;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Http, Schema};

beforeEach(function () {
    // This suite creates only these temporary tables, never a shared database.
    config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array']);
    DB::purge('sqlite');
    Http::preventStrayRequests();
    Schema::create('payments', function (Blueprint $table) {
        $table->id(); $table->string('source_type'); $table->decimal('amount', 12, 3);
        $table->string('currency'); $table->string('status'); $table->json('financial_context');
        $table->unsignedBigInteger('payment_refund_id')->nullable(); $table->json('processor_adjustment')->nullable();
    });
    Schema::create('payment_refunds', function (Blueprint $table) {
        $table->id(); $table->string('status');
    });
    Schema::create('hosted_games', function (Blueprint $table) {
        $table->id(); $table->string('status'); $table->string('moderation_status');
        $table->timestamp('published_at')->nullable();
    });
    DB::table('hosted_games')->insert([
        ['id'=>1,'status'=>'open','moderation_status'=>'active','published_at'=>now()],
        ['id'=>2,'status'=>'cancelled','moderation_status'=>'removed','published_at'=>now()],
    ]);
});

afterEach(fn () => DB::disconnect('sqlite'));

it('loads only the requested event receipts and reserves cancelled-event cash until refunds succeed', function () {
    foreach ([1,2] as $id) DB::table('payments')->insert([
        'id'=>$id,'source_type'=>'event_join','status'=>'paid','amount'=>100,'currency'=>'QAR',
        'financial_context'=>json_encode(['hosted_game_id'=>$id,'platform_fee_minor'=>2000,'host_credit_minor'=>8000,'arrival_due_minor'=>0]),
    ]);
    $summary=app(EventFinancialSummary::class)->forGames([2]);
    expect(array_keys($summary))->toBe([2]);
    expect($summary[2][0])->toMatchArray(['online_net_minor'=>10000,'refund_pending_minor'=>10000,'host_credit_minor'=>0,'platform_fee_minor'=>0]);
    DB::table('payment_refunds')->insert(['id'=>1,'status'=>'succeeded']);
    DB::table('payments')->where('id',2)->update(['payment_refund_id'=>1]);
    expect(app(EventFinancialSummary::class)->forGames([2])[2][0])->toMatchArray(['online_net_minor'=>0,'online_refunded_minor'=>10000,'refund_pending_minor'=>0]);
});

it('does not recognize pending refund allocations as retained fees or host credit', function () {
    DB::table('payment_refunds')->insert(['id'=>1,'status'=>'unknown']);
    DB::table('payments')->insert(['source_type'=>'event_join','status'=>'paid','amount'=>100,'currency'=>'QAR','payment_refund_id'=>1,
        'financial_context'=>json_encode(['hosted_game_id'=>1,'platform_fee_minor'=>2000,'host_credit_minor'=>8000])]);
    expect(app(EventFinancialSummary::class)->forGames([1])[1][0])->toMatchArray(['refund_pending_minor'=>10000,'host_credit_minor'=>0,'platform_fee_minor'=>0]);
});
