<?php
use App\Models\{User,ClassProgram,Payment,MembershipCollection as Orders,CustomerBookingCredit as Credit,PaymentRefund};
use App\Services\{CustomerBookingCredit,PayoutReconciliation,ProviderRewards,AutomaticMembershipBilling,PaymentRefundService,RefundDecisions,RefundCardDelivery};
use Illuminate\Support\Facades\{DB,Notification,Mail,Http};
use Illuminate\Support\Str;
use Illuminate\Support\Carbon;
function note($s){echo "BB26 $s\n";}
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
$socket=getenv('DB_SOCKET');
ok(preg_match('#^/tmp/bb-rehearse\.[a-zA-Z0-9]{8}/mysql.sock$#D',$socket) && config('database.connections.mysql.unix_socket')===$socket
 && DB::selectOne('select @@socket as sock')->sock===$socket,'private socket');
Notification::fake();Mail::fake();
ok(config('app.maintenance.driver')==='cache' && config('app.maintenance.store')==='array','isolated maintenance');
ok(DB::getDatabaseName()==='bookboll_preview' && DB::table('preview_import_marker')->exists(),'preview copy');
$original=fingerprint13();
try {
 $wise=app(App\Services\WiseTreasuryGateway::class);
 $transfer=App\Models\BookbollTreasuryTransfer::whereNotNull('external_id')->where('external_id','regexp','^[0-9]+$')->orderByDesc('id')->firstOrFail();
 $e=$wise->sandboxEvidence($transfer);
 note('Wise sandbox snapshot '.json_encode(['state'=>$e['status'],'quote'=>$e['matches_quote'],'issues'=>$e['has_active_issues'],'funding'=>count($e['payments']),'currency'=>$e['source_currency']]));
} catch(Throwable $e){note('Wise verification incomplete');err($e);}
try {
 Stripe\ApiRequestor::setHttpClient(new class implements Stripe\HttpClient\ClientInterface {
   public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1') {
     if(strtoupper($method)!=='GET' || parse_url($absUrl, PHP_URL_HOST)!=='api.stripe.com') throw new LogicException('sandbox read only');
     return Stripe\HttpClient\CurlClient::instance()->request($method,$absUrl,$headers,$params,$hasFile,$apiMode);
   }
 });
 $s=new Stripe\StripeClient(config('services.stripe.secret'));
 $ep=$s->webhookEndpoints->retrieve('we_1Ugxw9RNzQvTDvNUK3GhfAft');
 ok(!$ep->livemode && $ep->status==='enabled' && $ep->url==='https://bookboll-admin-preview.up.railway.app/stripe/bookboll-webhook','destination');
 $row=DB::table('customer_credit_bank_refunds as r')->join('customer_booking_credits as c','r.credit_id','=','c.id')->join('refund_deliveries as d','d.refund_id','=','r.stripe_refund_id')
  ->whereIn('c.payment_id',[32813,32814,32815,32816,32817,32818,32821,32825])
  ->where('r.status','succeeded')->where('d.event_type','refund.created')
  ->orderByDesc('r.id')->select('d.event_id','c.payment_id as source_payment_id','r.charge_id','r.stripe_refund_id','r.amount_minor','r.currency')->first();
 ok((bool)$row,'QA receipt');
 $event=$s->events->retrieve($row->event_id);
 $obj=$event->data->object;
 ok($event->livemode===false && !$obj->livemode && $obj->status==='succeeded' && $obj->charge===$row->charge_id
  && $obj->id===$row->stripe_refund_id && $event->type==='refund.created' && $obj->amount==(int)$row->amount_minor && strtoupper($obj->currency)===strtoupper($row->currency),'settled refund');
 ok((int)$event->pending_webhooks===0,'no pending webhook delivery');
 $charge=$s->charges->retrieve($row->charge_id,['expand'=>['balance_transaction']]);
 ok(!$charge->livemode && $charge->paid && $charge->amount_refunded >= $obj->amount && $charge->currency===$obj->currency,'Stripe charge amount and currency');
 $tx=$charge->balance_transaction;
 ok($tx && $tx->amount===$tx->net+$tx->fee,'Stripe gross fee net');
 note('Stripe settlement '.json_encode(['currency'=>$tx->currency,'status'=>$tx->status]));
 $count=fn()=>DB::table('refund_deliveries')->where('event_id',$event->id)->count();
 ok($count()===1,'existing delivery');
 $secret='whsec_'.bin2hex(random_bytes(24));
 config(['services.stripe.webhook_secret'=>$secret]);
 $body=$event->toJSON();
 $timestamp=time();
 $valid='t='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$body, $secret);
 $handler=app(App\Http\Controllers\StripeWebhookController::class);
 foreach([400,200,200] as $i=>$expected) {
     $request=Illuminate\Http\Request::create('/stripe/bookboll-webhook','POST',[],[],[],['HTTP_STRIPE_SIGNATURE'=>$i===0?$valid.'0':$valid,'CONTENT_TYPE'=>'application/json'],$body);
     $actual=$handler->handle($request)->getStatusCode();
     ok($actual===$expected && $count()===1 && fingerprint13()===$original,"webhook copy attempt $i HTTP $actual single receipt stable balances");
 }
} catch(Throwable $e){note('Stripe verification incomplete');err($e);}
Http::preventStrayRequests();
$app->maintenanceMode()->activate([]);
$r=new App\Services\ProductionPaymentReconciliation;
$source=['identity'=>$gate->identity(),'environment'=>app()->environment(),'timezone'=>config('app.timezone'),
 'batch'=>'preview-check','policy_version'=>json_decode(file_get_contents(config('payment_release.policy_file')),true)['policy_version'],'as_of'=>gmdate('c'),'cutoff'=>'2026-11-04','cohort'=>[]];
$inventory=$r->plan($source)['inventory'];note('inventory='.json_encode($inventory));
$ledger=App\Support\StoredPaymentAllocationCheck::inspect();
note('original ledger='.json_encode($ledger));
ok(!$ledger['invalid_receipts'] && $inventory['unclassified']===0,'full ledger');
ok($original===fingerprint13(),'financial snapshots unchanged');
$key=openssl_pkey_new(['private_key_bits'=>2048,'private_key_type'=>OPENSSL_KEYTYPE_RSA]);
$pub=dirname($socket).'/demo.pem';file_put_contents($pub,openssl_pkey_get_details($key)['key']);
config(['payment_release.public_key_file'=>$pub]);
$venue=DB::table('venues')->whereNotNull('name')->first();
$uid=DB::table('users')->value('id');
$context=json_encode(['operator'=>'bookboll','channel'=>'marketplace']);
$created='2026-01-01 09:00:00';
foreach ([1,2] as $case) {
$bid=DB::table('bookings')->insertGetId(['venue_id'=>$venue->id,'user_id'=>$uid,'date'=>'2026-01-01','start_time'=>'10:00','end_time'=>'11:00','subtotal'=>100,'total_price'=>100,'currency'=>'QAR',
 'payment_method'=>'online_payment','origin'=>'bookboll_web','status'=>'confirmed','payment_status'=>'fully_paid','created_at'=>$created,'financial_context'=>$context,
 'creation_context'=>json_encode(['version'=>1,'channel'=>'marketplace','actor_kind'=>'customer'])]);
$ref='test-'.bin2hex(random_bytes(5));
DB::table('payments')->insert(['booking_id'=>$bid,'user_id'=>$uid,'payment_id'=>$ref,'amount'=>100,'currency'=>'QAR','method'=>'online','type'=>'full','status'=>'paid','recipient'=>'@bookboll','created_at'=>$created,'date'=>'2026-01-01','financial_context'=>$context]);
$source['cohort'][]=['booking_id'=>$bid,'venue_id'=>$venue->id,'venue_name'=>$venue->name,'operator'=>'bookboll','business_id'=>null,'channel'=>'marketplace',
 'references'=>[$ref],'rule'=>'P10_MISSING_HISTORICAL_OWN_FEE','evidence_sha256'=>hash('sha256','isolated synthetic booking')];
}
$plan=$r->plan($source);
ok(count($plan['operations'])===2 && !$plan['exceptions'] && $r->plan($source)===$plan,'deterministic plan');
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
note('reversed ledger='.json_encode($v['ledger']));
ok(fingerprint13()===$original && $v['ledger']===$ledger,'reversed financial snapshots');
ok($r->reverse($plan,$u)===$v && $r->verify($plan,true)===$v && $r->plan($source)===$plan,'reverse replay verify');
}catch(Throwable $e){err($e);exit(1);}
