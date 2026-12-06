<?php

use App\Console\Commands\BenchmarkTransactionsPreview as Benchmark;

it('refuses the transaction benchmark outside the isolated preview workspace and database',function(){
    config(['preview.enabled'=>false,'preview.workspace'=>false]);
    $this->artisan('preview:benchmark-transactions')->expectsOutputToContain('Requires the isolated preview workspace')->assertFailed();
    config(['preview.enabled'=>true,'preview.workspace'=>true]);
    $this->artisan('preview:benchmark-transactions')->expectsOutputToContain('Requires the isolated bookboll_preview database')->assertFailed();
});

it('blocks business writes before execution while allowing only configured cache writes',function(){
    expect(Benchmark::isReadOrCacheStatement('select * from payments'))->toBeTrue()
        ->and(Benchmark::isReadOrCacheStatement('show full columns from payments'))->toBeTrue()
        ->and(Benchmark::isReadOrCacheStatement('update payments set amount = ?', ['cache','cache_locks']))->toBeFalse()
        ->and(Benchmark::isReadOrCacheStatement('delete from cache', ['cache']))->toBeTrue()
        ->and(Benchmark::isReadOrCacheStatement('delete from cache'))->toBeFalse()
        ->and(Benchmark::isReadOrCacheStatement('truncate payments'))->toBeFalse()
        ->and(Benchmark::isReadOrCacheStatement('alter table payments add bad int'))->toBeFalse();
});

it('compares nested money ownership and references without volatile URLs or formatting',function(){
    $data=['report_version'=>2,'summary'=>[['currency'=>'AUD','collected_sales'=>'100.00']], 'payments'=>['total'=>1,'allocation_total'=>1,'current_page'=>1,'data'=>[
        ['id'=>'receipt:1','amount'=>'100.00','currency'=>'AUD','status'=>'paid','stripe_receipt_url'=>'https://example.com/one','source_receipt_ids'=>[2,1],
            'bookings'=>[['booking_id'=>3,'allocations'=>[['source_payment_id'=>1,'business_id'=>5,'amount'=>90]]]]],
    ]]];
    $same=$data; $same['summary'][0]['collected_sales']=100; $same['payments']['data'][0]['amount']=100.0;
    $same['payments']['data'][0]['stripe_receipt_url']='https://example.com/two';$same['payments']['data'][0]['source_receipt_ids']=[1,2];
    expect(Benchmark::signatureFor($same))->toBe(Benchmark::signatureFor($data))
        ->and(Benchmark::signatureFor($data)['reference_counts'])->toBe(['payment'=>1,'receipt'=>2,'booking'=>1,'member'=>0,'nested_allocations'=>1]);
    $same['payments']['data'][0]['bookings'][0]['allocations'][0]['business_id']=6;
    expect(Benchmark::signatureFor($same)['digest'])->not->toBe(Benchmark::signatureFor($data)['digest']);
    $same=$data;$same['payments']['data'][0]['bookings'][0]['allocations'][0]['amount']=91;
    expect(Benchmark::signatureFor($same)['digest'])->not->toBe(Benchmark::signatureFor($data)['digest']);
});
