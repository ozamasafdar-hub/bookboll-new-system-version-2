<?php
use App\Support\PaymentReportCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('reuses normalized reports but invalidates committed writes and never caches a transaction', function () {
    // Leave the test wrapper to exercise real commit callbacks, then restore it.
    DB::commit();
    DB::connection()->setTransactionManager(new \Illuminate\Database\DatabaseTransactionsManager);
    try {
        $builds = 0;
        $build = function () use (&$builds) { return ['build'=>++$builds]; };
        expect(PaymentReportCache::remember('platform','rows',$build))->toBe(['build'=>1]);
        expect(PaymentReportCache::remember('platform','rows',$build))->toBe(['build'=>1]);
        expect(PaymentReportCache::remember('provider','rows',$build))->toBe(['build'=>2]);
        $version = PaymentReportCache::version();
        DB::beginTransaction();
        DB::table('payments')->where('id',-1)->update(['status'=>'paid']);
        expect(PaymentReportCache::version())->toBe($version);
        expect(PaymentReportCache::remember('platform','rows',$build))->toBe(['build'=>3]);
        DB::rollBack();
        expect(PaymentReportCache::version())->toBe($version);
        expect(PaymentReportCache::remember('platform','rows',$build))->toBe(['build'=>1]);
        DB::transaction(fn () => DB::table('payments')->where('id',-1)->update(['status'=>'paid']));
        expect(PaymentReportCache::version())->not->toBe($version);
        expect(PaymentReportCache::remember('platform','rows',$build))->toBe(['build'=>4]);
        expect(PaymentReportCache::remember('platform','rows',$build,true))->toBe(['build'=>5]);
        $version = PaymentReportCache::version();
        DB::table('users')->where('id',-1)->update(['last_login_at'=>now()]);
        expect(PaymentReportCache::version())->toBe($version);
        DB::table('users')->where('id',-1)->update(['name'=>'Renamed']);
        expect(PaymentReportCache::version())->not->toBe($version);
        foreach (['provider_members'=>['name'=>'Changed'], 'provider_member_payments'=>['amount'=>10],
            'business_wallet_debts'=>['amount_minor'=>100], 'permissions'=>['name'=>'Changed'],
            'financial_contracts'=>['original_operator'=>'provider'],
            'financial_contract_assignments'=>['operator'=>'provider'],
            'venue_business_transfers'=>['status'=>'review'],
            'venue_financial_handovers'=>['status'=>'proposed'],
            'financial_handover_lots'=>['amount_minor'=>100]] as $table=>$values) {
            $version = PaymentReportCache::version();
            DB::table($table)->where('id',-1)->update($values);
            expect(PaymentReportCache::version())->not->toBe($version);
        }
    } finally {
        while (DB::transactionLevel()) DB::rollBack();
        DB::beginTransaction();
    }
});

it('keeps binary report pages out of MySQL and coordinates rebuilds with shared short locks', function () {
    DB::commit();
    DB::connection()->setTransactionManager(new \Illuminate\Database\DatabaseTransactionsManager);
    $path = storage_path('framework/testing/reports-'.bin2hex(random_bytes(8)));
    config(['cache.default'=>'database','cache.stores.file.path'=>$path]);
    \Illuminate\Support\Facades\Cache::forgetDriver('file');
    try {
        $key = str_repeat('a',64);
        $scope = 'response:'.$key;
        $calls = 0;
        $build = function () use (&$calls) {
            $locks = DB::table('cache_locks')->where('key','like','%payment-report:%:build')->get();
            expect($locks)->toHaveCount(1)->and(strlen($locks->first()->key))->toBeLessThan(255);
            return [++$calls, "\xFF\0".gzcompress('row')];
        };
        $first = PaymentReportCache::remember($key, $scope, $build);
        expect(PaymentReportCache::remember($key, $scope, $build))->toBe($first);
        DB::table('users')->where('id',-1)->update(['name'=>'Invalidate']);
        expect(PaymentReportCache::remember($key, $scope, $build)[0])->toBe(2);
        expect(DB::table('cache_locks')->where('key','like','%payment-report:%:build')->exists())->toBeFalse();
    } finally {
        \Illuminate\Support\Facades\Cache::forgetDriver('file');
        \Illuminate\Support\Facades\File::deleteDirectory($path);
        DB::beginTransaction();
    }
});
