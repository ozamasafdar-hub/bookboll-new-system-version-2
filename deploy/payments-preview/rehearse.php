<?php
use App\Models\{User,ClassProgram,Payment,MembershipCollection as Orders,CustomerBookingCredit as Credit,PaymentRefund};
use App\Services\{CustomerBookingCredit,PayoutReconciliation,ProviderRewards,AutomaticMembershipBilling,PaymentRefundService,RefundDecisions,RefundCardDelivery};
use Illuminate\Support\Facades\{DB,Notification,Mail,Http};
use Illuminate\Support\Str;
use Illuminate\Support\Carbon;
function note($s){echo "BB12 $s\n";}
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
$socket=getenv('DB_SOCKET');
ok(PHP_SAPI==='cli' && preg_match('#^/tmp/bb-rehearse\.[a-zA-Z0-9]{8}/mysql.sock$#D',$socket)
 && config('database.connections.mysql.unix_socket')===$socket && DB::selectOne('select @@socket as sock')->sock===$socket
 && App\Support\WorkspaceStripeSandbox::enabled(),'isolated sandbox');
Notification::fake();Mail::fake();
config(['queue.default'=>'sync','cache.default'=>'array']);
$admin=User::where('email',config('preview.admin_email'))->firstOrFail();
$payer=User::findOrFail(40071);
$program=ClassProgram::findOrFail(3943);
ok(str_starts_with($program->name,'QA release 11 ') && Payment::whereKey(32825)->exists(),'fresh snapshot');
$credits=app(CustomerBookingCredit::class);
$pool=$credits->protectedPool();
note('payments='.Payment::count().' invoices='.DB::table('invoices')->count().' credits='.Credit::count().' protected='.$pool['protected_minor'].' reserves_unknown='.$pool['unverified_reserves']);
if($argv[1]==='check')exit;
$payout=app(PayoutReconciliation::class);
function safety($pool){
 global $payout;
 $r=$payout->review(null);
 $need=$r['total_minor'];note("total_reserved=$need");
 ok($need>=$pool['protected_minor'] && $pool['protected_minor']>0 && !$pool['unverified_reserves'],'pool backed');
 $exact=$payout->requireCoverage($need+100,100);
 ok($exact['remaining_minor']===0,'exact coverage');
 foreach([[99,[]],[100,['customer_credit_pool'=>['unverified_reserves'=>1]]],[100,['customer_credit_pool'=>['protected_minor'=>$pool['protected_minor']+1]]]] as [$extra,$prior]){
  try{$payout->requireCoverage($need+$extra,100,409,$prior);throw new LogicException('invalid coverage allowed');}
  catch(Symfony\Component\HttpKernel\Exception\HttpException $e){ok($e->getStatusCode()===409,'denied unsafe payout');}
 }
}
safety($pool);
$rules=DB::table('provider_reward_rules')->where('business_id',24)->where('currency','QAR')->orderByDesc('revision')->first();
$rule=['bookings'=>true,'memberships'=>true,'earn_points'=>1,'spend_units'=>1,'redeem_points'=>50,'discount_units'=>20,'max_percent'=>20,'expiry_months'=>1];
DB::table('provider_reward_rules')->where('id',$rules->id)->update(['published'=>true,'rules'=>json_encode($rule)]);
$reward=app(ProviderRewards::class);
$points=fn()=>array_sum($reward->available($payer,24,'QAR'));
$initial=$points();note('points='.$initial);
ok($initial===280,'starting points');
$s=new Stripe\StripeClient(config('services.stripe.secret'));
$c=$s->testHelpers->testClocks;
$run=Str::uuid()->toString();
// Keep this clone's subscriptions outside the shared preview webhook namespace.
// Translate only this run's routing tag; all other Stripe evidence stays intact.
app()->instance(App\Services\MembershipCheckoutGateway::class,new class($run) extends App\Services\MembershipCheckoutGateway {
 public function __construct(private string $run){}
 public function subscription(string $id):array{
  $v=parent::subscription($id);
  if(!$v['livemode'] && ($v['metadata']['rehearsal']??null)===$this->run && $v['metadata']['source']==='bb12_isolated')$v['metadata']['source']='member_subscription';
  return $v;
 }
});
$billing=app(AutomaticMembershipBilling::class);
function advanceClock($id,$at){
 global $c;
 $c->advance($id,['frozen_time'=>$at]);
 for($n=0;$n<45;$n++){sleep(2);$clock=$c->retrieve($id);if($clock->status==='ready' && $clock->frozen_time===$at)return;}
 throw new LogicException('clock timeout');
}
function expireRefund($payment,$charge){
 global $admin,$payer,$pool,$credits,$s;
 ok($payment->charge_id===$charge && (int)$payment->user_id===40071,'same sandbox charge');
 config(['refund_decisions.fallback_days'=>7,'refund_decisions.deliver_cards'=>true]);
 $rf=app(PaymentRefundService::class);
 $preview=$rf->preview($admin,$payment->id);
 ok(!empty($preview['eligible'])&&!empty($preview['customer_choice']),'refund eligible');
 $rf->refund($admin,$payment->id,$preview['fingerprint'],'requested_by_customer','customer','bookboll_credit',true,null,[],'bookboll');
 $refund=$payment->fresh()->paymentRefund;
 $lot=Credit::where('payment_id',$payment->id)->firstOrFail();
 $due=$refund->credit_context['decision']['auto_card_at'];
 ok($due>time()+6*86400 && $credits->protectedPool()['awaiting_decision_minor']>0,'waiting for payer');
 $svc=app(RefundDecisions::class);
 try{
  Carbon::setTestNow(Carbon::createFromTimestamp($due-1)); $svc->queueExpired();
  ok($refund->fresh()->credit_context['decision']['state']==='awaiting_decision','before deadline');
  Carbon::setTestNow(Carbon::createFromTimestamp($due)); $svc->queueExpired(); $svc->queueExpired();
  $d=$refund->fresh()->credit_context['decision'];
  ok($d['state']==='card_requested'&&$d['decision_source']==='deadline'&&!isset($d['decided_by']),'deadline queued once');
  $hold=$credits->protectedPool();
  ok($hold['card_requested_minor']>0,'reserved during delivery');
  safety($hold);
  $out=app(RefundCardDelivery::class)->deliver($lot->id);
  ok($out->status==='succeeded' && $s->charges->retrieve($charge)->amount_refunded===10000,'deadline Stripe refund');
 }finally{Carbon::setTestNow();}
}
$errors=0;
foreach(['QAR','CAD'] as $ccy){
 $clock=$product=$sub=$price=null;$charges=[];
 try{
  $start=time();$clock=$c->create(['frozen_time'=>$start,'name'=>"Bookboll QA $ccy ".$run]);
  ok(!$clock->livemode,"$ccy sandbox clock");
  $customer=$s->customers->create(['test_clock'=>$clock->id,'name'=>'QA release rehearsal','payment_method'=>'pm_card_visa','metadata'=>['rehearsal'=>$run]]);
  $method=$s->paymentMethods->all(['customer'=>$customer->id,'type'=>'card'])->data[0];
  $product=$s->products->create(['name'=>"QA renewal $ccy ".$run]);
  $price=$s->prices->create(['unit_amount'=>10000,'currency'=>strtolower($ccy),'recurring'=>['interval'=>'month'],'product'=>$product->id]);
  $ref=(string)Str::uuid();
  $program->forceFill(['billing_interval'=>'monthly','currency'=>$ccy,'status'=>'active','listing_details'=>['billing_mode'=>'automatic','type'=>'membership','promotion'=>'none']])->saveQuietly();
  $quote=App\Support\MembershipBillingQuote::for($program,null,false);
  ok($quote['automatic'] && $quote['regular_amount']==100 && $quote['currency']===$ccy,"$ccy real billing quote");
  $meta=['source'=>'bb12_isolated','reference'=>$ref,'terms_fingerprint'=>$quote['fingerprint'],'rehearsal'=>$run];
  $terms=['platform_fee'=>App\Support\CommissionPolicy::membershipRate($program,'marketplace',App\Models\Business::findOrFail(24)),
    'stripe_terms_version'=>1,'sale_quote'=>$quote];
  $order=Orders::create(['business_id'=>24,'program_id'=>$program->id,'title'=>'QA release renewal','currency'=>$ccy,'amount_minor'=>10000,'interval'=>'monthly','status'=>'open','customer_id'=>$payer->id,'channel'=>'marketplace','reference'=>$ref,'terms'=>$terms]);
  $sub=$s->subscriptions->create(['customer'=>$customer->id,'items'=>[['price'=>$price->id]],'metadata'=>$meta,'default_payment_method'=>$method->id,'cancel_at'=>$start+100*86400,'proration_behavior'=>'none','payment_behavior'=>'error_if_incomplete']);
  ok(!$sub->livemode && $sub->status==='active',"$ccy active");
  $order->update(['stripe_subscription_id'=>$sub->id,'billing_state'=>['next_sync'=>now()->timestamp],'status'=>'subscribed']);
  $children=fn()=>Orders::where('contract_id',$order->id)->whereNotNull('payment_id')->orderBy('id')->get();
  foreach([1,2] as $round){
   if($round===2){
    $end=$sub->current_period_end??$sub->items->data[0]->current_period_end;
    advanceClock($clock->id,$end+60);
    advanceClock($clock->id,$end+4*86400);
   }
   $invoices=$s->invoices->all(['subscription'=>$sub->id,'limit'=>3],['stripe_version'=>'2025-02-24.acacia'])->data;
   note("$ccy invoices=".count($invoices)." last=".$invoices[0]->status." amount=".$invoices[0]->amount_paid);
   foreach($invoices as $inv)if($inv->charge)$charges[$inv->id]=$inv->charge;
   ok(count($invoices)===$round && $invoices[0]->status==='paid' && $invoices[0]->amount_paid===10000 && strtoupper($invoices[0]->currency)===$ccy,"$ccy invoice $round paid");
   $scopes=Orders::getAllGlobalScopes();
   Orders::addGlobalScope('rehearsal',function($q)use($order){$q->where(fn($x)=>$x->where('membership_collections.id',$order->id)->orWhere('membership_collections.contract_id',$order->id));});
   $due=$order->fresh()->billing_state['next_sync'];
   try{
    Carbon::setTestNow(Carbon::createFromTimestamp($due-1));
    Illuminate\Support\Facades\Artisan::call('memberships:sync-payments');
    ok($children()->count()===$round-1,"$ccy not settled early");
    Carbon::setTestNow(Carbon::createFromTimestamp($due+1));
    Illuminate\Support\Facades\Artisan::call('memberships:sync-payments');
    if($children()->count()!==$round){$billing->reconcile($order->fresh());throw new LogicException('scheduler skipped due contract');}
    ok($children()->count()===$round && $order->fresh()->billing_state['next_sync']>$due,"$ccy due scan settled");
   }finally{Carbon::setTestNow();Orders::setAllGlobalScopes($scopes);}
   $billing->reconcile($order->fresh());
   $billing->invoice($invoices[0]->id);
   $rows=$children();
   ok(count($rows)===$round && $rows->pluck('payment_id')->unique()->count()===$round,"$ccy invoice $round replay");
   $p=Payment::findOrFail($rows->last()->payment_id);
   ok($p->charge_id===$charges[$rows->last()->stripe_invoice_id] && strtoupper($p->currency)===$ccy,"$ccy receipt $round");
   $earn=$points();
   note("$ccy round=$round points=$earn");
   ok($earn===$initial+($ccy==='QAR'?100*$round:0),"$ccy points isolated");
  }
  if($ccy==='QAR'){
    $end=$reward->statement($payer,24,'QAR')['next_expiry']['date']??null;
    try{
      $base=now()->timestamp;
      $expiring=$reward->statement($payer,24,'QAR')['next_expiry'];
      $ts=strtotime($end);
      ok($ts>$base && $expiring['points']>=100,'expiry date displayed');
      Carbon::setTestNow(Carbon::createFromTimestamp($ts-1));
      ok($points()===$initial+200,'valid before expiry');
      Carbon::setTestNow(Carbon::createFromTimestamp($ts));
      ok($points()===$initial+200-$expiring['points'],'aged points expired exactly');
      Carbon::setTestNow(Carbon::createFromTimestamp($base+86400*75));
      ok($points()===$initial,'both expired without removing older long-lived lots');
    }finally{Carbon::setTestNow();}
    expireRefund($p,$p->charge_id);
    ok($points()===$initial+100,'renewal reversed');
  }
 }catch(Throwable $e){$errors++;err($e);}
 finally{
  try{
   if($sub){
    $s->subscriptions->cancel($sub->id,['invoice_now'=>false,'prorate'=>false]);
    foreach($s->invoices->all(['subscription'=>$sub->id,'limit'=>5],['stripe_version'=>'2025-02-24.acacia'])->data as $inv){
     if(!$inv->charge)continue;
     $ch=$s->charges->retrieve($inv->charge);
     if($ch->livemode || $ch->customer!==$customer->id)throw new LogicException('sandbox customer mismatch');
     if(!$ch->refunded)$s->refunds->create(['charge'=>$ch->id],['idempotency_key'=>'bb12-cleanup-'.$ch->id]);
     ok($s->charges->retrieve($ch->id)->refunded,"$ccy sandbox payment returned");
    }
   }
   if($price)$s->prices->update($price->id,['active'=>false]);
   if($product)$s->products->update($product->id,['active'=>false]);
   if($clock)$c->delete($clock->id,[]);
   note("$ccy sandbox cleanup");
  }catch(Throwable $e){$errors++;err($e);}
  $initial=$points();
 }
}
note("complete errors=$errors");
exit($errors?1:0);
}catch(Throwable $e){err($e);exit(1);}
