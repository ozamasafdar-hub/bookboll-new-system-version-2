<?php

use App\Models\PaymentRefund;
use App\Support\PaymentReportCache;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{Cache,DB,Http,Schema};

beforeEach(function () {
    // An in-memory schema keeps this cache test independent of shared MySQL.
    config(['database.default'=>'sqlite', 'database.connections.sqlite.database'=>':memory:', 'cache.default'=>'array']);
    DB::purge('sqlite');
    // Completing a refund queues a receipt. Its migration also adds a booking revision.
    Schema::create('bookings', fn (Blueprint $table) => $table->id());
    (require database_path('migrations/2026_12_19_000004_create_notification_deliveries.php'))->up();
    Cache::flush();
    Http::preventStrayRequests();
    Schema::create('payment_refunds', function (Blueprint $table) {
        $table->id();
        $table->string('stripe_refund_id');
        $table->string('status');
        $table->text('processor')->nullable();
        $table->string('receipt_url')->nullable();
        $table->unsignedInteger('amount_minor')->default(1000);
        $table->timestamp('synced_at')->nullable();
        $table->timestamps();
    });
    $this->travelTo(now()->startOfSecond());
    // Keep this partial schema out of Eloquent's shared guardable-column cache.
    $this->refund = PaymentRefund::forceCreate(['stripe_refund_id'=>'re_cache', 'status'=>'pending',
        'processor'=>['id'=>'re_cache','status'=>'pending'], 'synced_at'=>now()])->fresh();
});

afterEach(function () {
    $this->travelBack();
    DB::disconnect('sqlite');
});

it('keeps replayed refund checks fresh without discarding cached reports', function () {
    $builds = 0;
    $build = function () use (&$builds) { return ['build'=>++$builds]; };
    expect(PaymentReportCache::remember('platform','rows',$build))->toBe(['build'=>1]);
    $version = PaymentReportCache::version();
    $previousCheck = $this->refund->synced_at->toIso8601String();
    for ($i=0; $i<3; $i++) {
        $this->travel(1)->minutes();
        DB::transaction(fn () => $this->refund->forceFill(['stripe_refund_id'=>'re_cache', 'status'=>'pending',
            'processor'=>['id'=>'re_cache','status'=>'pending'], 'receipt_url'=>null, 'synced_at'=>now()])->save());
        expect(PaymentReportCache::version())->toBe($version);
        expect(PaymentReportCache::remember('platform','rows',$build))->toBe(['build'=>1]);
    }
    expect($this->refund->fresh()->synced_at->toIso8601String())->not->toBe($previousCheck);
    expect($this->refund->fresh()->synced_at->equalTo(now()))->toBeTrue();
});

it('invalidates a changed refund status only after commit and ignores rolled back changes', function () {
    $version = PaymentReportCache::version();
    DB::beginTransaction();
    $this->refund->forceFill(['status'=>'succeeded','synced_at'=>now()])->save();
    expect(PaymentReportCache::version())->toBe($version);
    DB::rollBack();
    expect(PaymentReportCache::version())->toBe($version);
    DB::beginTransaction();
    $this->refund->fresh()->forceFill(['status'=>'succeeded','synced_at'=>now()])->save();
    expect(PaymentReportCache::version())->toBe($version);
    DB::commit();
    expect(PaymentReportCache::version())->not->toBe($version);
});

it('invalidates changed processor evidence and receipt or amount facts after commit', function () {
    foreach ([['processor'=>['id'=>'re_cache','status'=>'pending','pending_reason'=>'processing']],
        ['receipt_url'=>'https://pay.stripe.com/receipts/verified'], ['amount_minor'=>1200],
        ['stripe_refund_id'=>'re_verified']] as $facts) {
        $version = PaymentReportCache::version();
        DB::beginTransaction();
        $this->refund->fresh()->forceFill($facts+['synced_at'=>now()])->save();
        expect(PaymentReportCache::version())->toBe($version);
        DB::commit();
        expect(PaymentReportCache::version())->not->toBe($version);
    }
});

it('recognizes qualified MySQL timestamp assignments without accepting other writes', function () {
    $connection = DB::connection();
    $version = PaymentReportCache::version();
    PaymentReportCache::written(new QueryExecuted('update `payment_refunds` set `synced_at` = ?, `payment_refunds`.`updated_at` = ? where `id` = ?', [], 0, $connection));
    expect(PaymentReportCache::version())->toBe($version);
    foreach (['update `payment_refunds` set `synced_at` = ?, `status` = ?, `updated_at` = ? where `id` = ?',
        'update `payment_refunds` set `processor` = ?, `synced_at` = ? where `id` = ?',
        'insert into `payment_refunds` (`synced_at`, `updated_at`) values (?, ?)',
        'delete from `payment_refunds` where `id` = ?'] as $sql) {
        $version = PaymentReportCache::version();
        PaymentReportCache::written(new QueryExecuted($sql, [], 0, $connection));
        expect(PaymentReportCache::version())->not->toBe($version);
    }
});
