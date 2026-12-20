<?php

use App\Models\Setting;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{Cache, DB, Schema};

it('refreshes marketplace metadata after commit and keeps the prior cache on rollback', function () {
    config(['database.default'=>'sqlite', 'database.connections.sqlite.database'=>':memory:',
        'activitylog.enabled'=>false, 'cache.default'=>'array']);
    DB::purge('sqlite');
    Schema::create('settings', function (Blueprint $t) {
        $t->id();
        $t->string('key');
        $t->string('value')->nullable();
        $t->timestamps();
    });
    $row = Setting::forceCreate(['key'=>'brand_tagline','value'=>'Original']);
    $cache = 'mp:platform-brand';
    Cache::put($cache, 'Original', 120);
    DB::beginTransaction();
    $row->forceFill(['value'=>'Discard'])->save();
    DB::rollBack();
    expect(Cache::get($cache))->toBe('Original');
    DB::transaction(function () use ($row, $cache) {
        $row->fresh()->forceFill(['value'=>'New'])->save();
        expect(Cache::get($cache))->toBe('Original');
    });
    expect(Cache::has($cache))->toBeFalse();
    Cache::put($cache, 'New', 120);
    $row->fresh()->forceFill(['value'=>null])->save();
    expect(Cache::has($cache))->toBeFalse();
    DB::disconnect('sqlite');
});
