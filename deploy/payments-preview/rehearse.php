<?php
use App\Models\{User,ClassProgram,Payment,MembershipCollection as Orders,CustomerBookingCredit as Credit,PaymentRefund};
use App\Services\{CustomerBookingCredit,PayoutReconciliation,ProviderRewards,AutomaticMembershipBilling,PaymentRefundService,RefundDecisions,RefundCardDelivery};
use Illuminate\Support\Facades\{DB,Notification,Mail,Http};
use Illuminate\Support\Str;
use Illuminate\Support\Carbon;
function note($s){echo "BB13 $s\n";}
function ok($v,$s){if(!$v)throw new LogicException($s);note($s.' OK');}
function err($e){
 $msg=$e instanceof LogicException && get_class($e)==='LogicException' ? $e->getMessage() : '';
 if($e instanceof \Stripe\Exception\ApiErrorException)$msg=$e->getStripeCode().' '.$e->getHttpStatus();
 if(preg_match('/^Undefined array key "([a-z_]+)"$/',$e->getMessage(),$m))$msg=$m[1];
 if($e instanceof Symfony\Component\HttpKernel\Exception\HttpException && preg_match('/^[a-zA-Z .,\x27]{1,120}$/',$e->getMessage()))$msg=$e->getMessage();
 if($e instanceof \Illuminate\Database\QueryException)$msg=implode(' ',array_slice($e->errorInfo??[],0,2));
 note('FAIL '.get_class($e).' '.basename($e->getFile()).':'.$e->getLine().' '.$msg);
 foreach(array_slice($e->getTrace(),0,6) as $f)if(isset($f['file']))note(basename($f['file']).':'.$f['line']);
}
try{
chdir('/app');require 'vendor/autoload.php';
$app=require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();


function fingerprint13(){
 $h=hash_init('sha256');
 foreach(['payment_refunds','business_wallet_entries','bookboll_treasury_entries','customer_booking_credits','customer_booking_credit_uses'] as $table){
  $fields=array_filter(\Illuminate\Support\Facades\Schema::getColumnListing($table),fn($f)=>preg_match('/^id$|amount|currency|balance|minor|^status$|^stripe_refund_id$/',$f));
  foreach(DB::table($table)->select(array_values($fields))->lazyById(500) as $row)hash_update($h,json_encode($row)."\n");
 }
 return hash_final($h);
}
$gate=app(App\Support\PaymentReleaseGate::class);
ok(PHP_SAPI==='cli' && App\Support\WorkspaceStripeSandbox::enabled() && getenv('RAILWAY_PROJECT_ID')==='b06ae313-6155-4840-8d56-eb85b129dea3','sandbox');
if($argv[1]==='resend'){
 ok(str_ends_with(config('database.connections.mysql.host'),'.railway.internal'),'preview only');
 foreach($gate->identity() as $k=>$v)note("preview $k=$v");
 $s=new Stripe\StripeClient(config('services.stripe.secret'));
 $ep=$s->webhookEndpoints->retrieve('we_1Ugxw9RNzQvTDvNUK3GhfAft');
 ok(!$ep->livemode && $ep->status==='enabled' && $ep->url==='https://bookboll-admin-preview.up.railway.app/stripe/bookboll-webhook','destination');
 $row=DB::table('customer_credit_bank_refunds as r')->join('customer_booking_credits as c','r.credit_id','=','c.id')->join('refund_deliveries as d','d.refund_id','=','r.stripe_refund_id')
  ->whereIn('c.payment_id',[32813,32814,32815,32816,32817,32818,32821,32825])
  ->where('r.status','succeeded')->where('d.event_type','refund.created')
  ->orderByDesc('r.id')->select('d.event_id','c.payment_id as source_payment_id','r.charge_id','r.stripe_refund_id','r.amount_minor','r.currency')->first();
 if(!$row)note("card reference counts=".DB::table('customer_credit_bank_refunds as r')->join('customer_booking_credits as c','r.credit_id','=','c.id')->whereBetween('c.payment_id',[32813,32825])->count());
 ok((bool)$row,'QA receipt');
 $event=$s->events->retrieve($row->event_id);
 $obj=$event->data->object;
 ok($event->livemode===false && !$obj->livemode && $obj->status==='succeeded' && $obj->charge===$row->charge_id
  && $obj->id===$row->stripe_refund_id && $event->type==='refund.created' && $obj->amount==(int)$row->amount_minor && strtoupper($obj->currency)===strtoupper($row->currency),'settled refund');
 note("event=$event->id payment=$row->source_payment_id");
 $count=fn()=>DB::table('refund_deliveries')->where('event_id',$event->id)->count();
 ok($count()===1,'existing delivery');
 $before=fingerprint13();note("before=$before");
 for($i=1;$i<=2;$i++){
  $p=new Symfony\Component\Process\Process(['/usr/local/bin/stripe','events','resend',$event->id,'--webhook-endpoint='.$ep->id],'/tmp',
    ['STRIPE_API_KEY'=>config('services.stripe.secret'),'STRIPE_CLI_TELEMETRY_OPTOUT'=>'1','HOME'=>'/tmp']);
  $p->setTimeout(40);$p->run();
  if(!$p->isSuccessful())note("cli error=".$p->getExitCode()." ".(str_contains($p->getErrorOutput(),'key')?'auth':'other'));
  ok($p->isSuccessful(),"resend=$i");
  sleep(8);
  $after=fingerprint13();note("after$i=$after");
  ok($count()===1 && $after===$before && (int)$s->events->retrieve($event->id)->pending_webhooks===0,"one delivery stable balances $i");
 }
 exit;
}
$socket=getenv('DB_SOCKET');
ok(preg_match('#^/tmp/bb-rehearse\.[a-zA-Z0-9]{8}/mysql.sock$#D',$socket) && config('database.connections.mysql.unix_socket')===$socket
 && DB::selectOne('select @@socket as sock')->sock===$socket,'private socket');
Notification::fake();Mail::fake();
ok(config('app.maintenance.driver')==='cache' && config('app.maintenance.store')==='array','isolated maintenance');
$app->maintenanceMode()->activate([]);
$r=new App\Services\ProductionPaymentReconciliation;
$source=['identity'=>$gate->identity(),'environment'=>app()->environment(),'timezone'=>config('app.timezone'),
 'batch'=>'preview-check','policy_version'=>'bookboll-payments-pooled-aud-v2','as_of'=>gmdate('c'),'cutoff'=>'2026-11-04','cohort'=>[]];
$inventory=$r->plan($source)['inventory'];note('inventory='.json_encode($inventory));
$checked=0;
        $invalid = 0;
        $groups = DB::table('payment_allocations')->select('payment_id')
            ->selectRaw('SUM(amount_minor) AS allocated_minor, MIN(currency) AS min_currency, MAX(currency) AS max_currency, COUNT(*) AS allocation_count, COUNT(DISTINCT bucket) AS bucket_count')
            ->selectRaw("SUM(CASE WHEN bucket NOT IN ('platform','venue') OR amount_minor < 0 THEN 1 ELSE 0 END) AS invalid_rows")
            ->selectRaw("SUM(CASE WHEN bucket = 'platform' THEN amount_minor ELSE 0 END) AS platform_minor")
            ->groupBy('payment_id');
        DB::query()->fromSub($groups, 'a')->leftJoin('payments as p','p.id','=','a.payment_id')
            ->leftJoin('bookings as b','b.id','=','p.booking_id')
            ->select('a.*','p.id as receipt_id','p.amount','p.currency','p.source_type','p.method')
            ->selectRaw("EXISTS (
                SELECT 1 FROM membership_collections mc
                JOIN provider_member_payments r ON r.request_id = mc.reference AND r.member_id = mc.member_id AND r.charge_id = mc.charge_id
                WHERE mc.payment_id = p.id AND mc.stripe_charge = p.charge_id AND mc.currency = p.currency
                  AND mc.amount_minor = a.allocated_minor AND r.method = 'stripe' AND r.platform_fee_minor = a.platform_minor
            ) AS matches_member_collection")
            ->selectRaw("JSON_UNQUOTE(JSON_EXTRACT(b.creation_context, '$.channel')) AS creator_channel")
            ->selectRaw("JSON_UNQUOTE(JSON_EXTRACT(p.financial_context, '$.channel')) AS payment_channel")
            ->orderBy('a.payment_id')->chunk(1000, function ($rows) use (&$checked, &$invalid) {
                foreach ($rows as $row) {
                    $checked++;
                    $manual = $row->creator_channel === 'admin' || $row->payment_channel === 'admin';
                    $onlineMembership = $row->source_type === 'membership' && $row->method === 'online';
                    $feeValid = $onlineMembership ? (bool) $row->matches_member_collection : (!$manual || (int) $row->platform_minor === 0);
                    $valid = $row->receipt_id && $row->currency && $row->amount >= 0
                        && (int) $row->invalid_rows === 0 && (int) $row->allocation_count === (int) $row->bucket_count
                        && $row->min_currency === $row->currency && $row->max_currency === $row->currency
                        && (int) $row->allocated_minor === \App\Support\Money::toMinor($row->amount, $row->currency)
                        && $feeValid;
                    if (!$valid && ++$invalid<=10) {
 $p=DB::table('payments')->where('id',$row->receipt_id)->first();
 $m=DB::table('membership_collections')->where('payment_id',$row->receipt_id)->first();
 note('invalid='.json_encode([$row->receipt_id,$row->currency,$row->source_type,$row->method,$manual,$onlineMembership,$feeValid,$row->allocated_minor,$row->platform_minor,$m?->amount_minor,($m->platform_fee_minor??null)]));
 if($m)note('receipts='.json_encode(DB::table('provider_member_payments')->where('member_id',$m->member_id)->where(fn($q)=>$q->where('request_id',$m->reference)->orWhere('collection_reference',$m->reference))->get(['method','amount','platform_fee_minor'])->all()));
 }
                }
            });
        note("baseline checked=$checked invalid=$invalid");
$key=openssl_pkey_new(['private_key_bits'=>2048,'private_key_type'=>OPENSSL_KEYTYPE_RSA]);
$pub=dirname($socket).'/demo.pem';file_put_contents($pub,openssl_pkey_get_details($key)['key']);
config(['payment_release.public_key_file'=>$pub]);
$venue=DB::table('venues')->whereNotNull('name')->first();
$uid=DB::table('users')->value('id');
$context=json_encode(['operator'=>'bookboll','channel'=>'marketplace']);
$created='2026-01-01 09:00:00';
$bid=DB::table('bookings')->insertGetId(['venue_id'=>$venue->id,'user_id'=>$uid,'date'=>'2026-01-01','start_time'=>'10:00','end_time'=>'11:00','subtotal'=>100,'total_price'=>100,'currency'=>'QAR',
 'payment_method'=>'online_payment','origin'=>'bookboll_web','status'=>'confirmed','payment_status'=>'fully_paid','created_at'=>$created,'financial_context'=>$context,
 'creation_context'=>json_encode(['version'=>1,'channel'=>'marketplace','actor_kind'=>'customer'])]);
$ref='test-'.bin2hex(random_bytes(5));
DB::table('payments')->insert(['booking_id'=>$bid,'user_id'=>$uid,'payment_id'=>$ref,'amount'=>100,'currency'=>'QAR','method'=>'online','type'=>'full','status'=>'paid','recipient'=>'@bookboll','created_at'=>$created,'date'=>'2026-01-01','financial_context'=>$context]);
$source['cohort'][]=['booking_id'=>$bid,'venue_id'=>$venue->id,'venue_name'=>$venue->name,'operator'=>'bookboll','business_id'=>null,'channel'=>'marketplace',
 'references'=>[$ref],'rule'=>'P10_MISSING_HISTORICAL_OWN_FEE','evidence_sha256'=>hash('sha256','isolated synthetic booking')];
$plan=$r->plan($source);
ok(!$plan['exceptions'] && $r->plan($source)===$plan,'deterministic plan');
$hash=$r::digest($plan);note("fixture plan=$hash");
$auth=function($action)use($source,$key,$hash,$inventory){
 $payload=json_encode(['purpose'=>'bookboll.reconciliation.v1','action'=>$action,'identity'=>$source['identity'],'actor'=>'isolated-test',
 'plan_sha256'=>$hash,'issued_at'=>time()-1,'expires_at'=>time()+600,'restore_evidence_sha256'=>$inventory['sha256']]);
 openssl_sign($payload,$sig,$key,OPENSSL_ALGO_SHA256);
 return ['payload'=>base64_encode($payload),'signature'=>base64_encode($sig)];
};
$a=$auth('apply');$v=$r->apply($plan,$a);
ok($r->apply($plan,$a)===$v && $r->verify($plan)===$v,'apply replay verify');note('ledger='.json_encode($v['ledger']));
$u=$auth('reverse');$v=$r->reverse($plan,$u);
ok($r->reverse($plan,$u)===$v && $r->verify($plan,true)===$v && $r->plan($source)===$plan,'reverse replay verify');
}catch(Throwable $e){err($e);exit(1);}
