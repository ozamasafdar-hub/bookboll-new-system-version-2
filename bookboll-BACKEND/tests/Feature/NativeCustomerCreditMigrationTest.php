<?php
use Illuminate\Support\Facades\{DB,Schema};
beforeEach(function(){
 config(['database.default'=>'sqlite','database.connections.sqlite.database'=>':memory:']);DB::purge('sqlite');
 (require database_path('migrations/2026_12_10_000002_create_customer_booking_credits.php'))->up();
});
afterEach(fn()=>DB::disconnect('sqlite'));
it('migrates partial and returned uses without changing AUD amounts or allocating the same cent twice',function(){
 $id=DB::table('customer_booking_credits')->insertGetId(['user_id'=>1,'payment_id'=>1,'game_id'=>1,'request_id'=>1,'currency'=>'AUD','amount_minor'=>4173,'available_at'=>now(),'metadata'=>json_encode(['original_currency'=>'QAR','original_minor'=>10000])]);
 foreach([['spent',1000],['refund_pending',1000],['returned',4173],['reserved',1000]] as [$state,$amount])DB::table('customer_booking_credit_uses')->insert(['credit_id'=>$id,'booking_id'=>1,'payment_id'=>random_int(1,999999),'amount_minor'=>$amount,'fee_minor'=>0,'state'=>$state]);
 $before=DB::table('customer_booking_credit_uses')->sum('amount_minor');
 (require database_path('migrations/2026_12_12_000001_add_native_customer_credit.php'))->up();
 $lot=DB::table('customer_booking_credits')->first();$active=DB::table('customer_booking_credit_uses')->where('state','!=','returned')->sum('native_amount_minor');
 expect($lot->currency)->toBe('AUD')->and($lot->amount_minor)->toBe(4173)->and($lot->native_currency)->toBe('QAR')->and($lot->native_amount_minor)->toBe(10000)
 ->and((int)$active)->toBe(intdiv(3000*10000,4173))->and(DB::table('customer_booking_credit_uses')->sum('amount_minor'))->toBe($before);
 expect(DB::table('customer_booking_credit_uses')->where('state','returned')->value('native_amount_minor'))->toBe(10000);
});
it('preserves native minor units and pending zero-AUD event entitlements',function(){
 foreach([['JPY',123,500],['KWD',12345,0]] as $i=>[$currency,$native,$aud])DB::table('customer_booking_credits')->insert(['user_id'=>1,'payment_id'=>$i+1,'game_id'=>1,'request_id'=>1,'currency'=>'AUD','amount_minor'=>$aud,'available_at'=>now(),'metadata'=>json_encode(['original_currency'=>$currency,'original_minor'=>$native])]);
 (require database_path('migrations/2026_12_12_000001_add_native_customer_credit.php'))->up();
 expect(DB::table('customer_booking_credits')->orderBy('id')->pluck('native_amount_minor')->all())->toBe([123,12345]);
 expect(DB::table('customer_booking_credits')->orderBy('id')->pluck('amount_minor')->all())->toBe([500,0]);
});
