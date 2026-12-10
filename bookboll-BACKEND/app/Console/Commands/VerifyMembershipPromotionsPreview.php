<?php
namespace App\Console\Commands;

use App\Models\{Business,BusinessWalletEntry,ClassProgram,MembershipCollection,Payment,Promocode,ProviderMember,User,Venue};
use App\Services\{AutomaticMembershipBilling,MembershipCheckoutGateway,MembershipCollections,MembershipWalletLedger,ProviderMemberLedger};
use App\Support\{MembershipBillingQuote,MembershipPromotion};
use Illuminate\Console\Command;
use Illuminate\Support\Facades\{DB,Http};
use Illuminate\Support\Str;
use Stripe\ApiRequestor;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** No processor requests and no committed writes: exercises deployed membership accounting. */
class VerifyMembershipPromotionsPreview extends Command
{
    protected $signature='preview:verify-promotion-funding';
    protected $description='Verify membership promo funding, renewals, refunds and usage with rollback fixtures';
    private int $checks=0;
    private function same($actual,$expected,string $label):void {
        if($actual!==$expected) throw new \RuntimeException($label.': '.json_encode([$actual,$expected]));
        $this->checks++;
    }
    public function handle():int
    {
        $testing=app()->runningUnitTests() && in_array(DB::connection()->getDatabaseName(),['bookboll_test','bookboll_performance_test'],true);
        if(!$testing && (!config('preview.enabled') || !config('preview.workspace') || DB::connection()->getDatabaseName()!=='bookboll_preview')) return self::FAILURE;
        $level=DB::transactionLevel();$http=ApiRequestor::httpClient();$oldGateway=app(MembershipCheckoutGateway::class);
        Http::preventStrayRequests();
        ApiRequestor::setHttpClient(new class implements \Stripe\HttpClient\ClientInterface {
            public function request($method,$url,$headers,$params,$hasFile,$apiMode='v1') { throw new \RuntimeException('External Stripe calls are forbidden in this verifier.'); }
        });
        $gateway=new class extends MembershipCheckoutGateway {
            public array $sessions=[],$invoices=[],$subscriptions=[];
            public function create(MembershipCollection $o):array { return ['id'=>'cs_verify_'.$o->id,'url'=>'https://checkout.stripe.com/verify-'.$o->id]; }
            public function retrieve(string $id):array { return $this->sessions[$id] ?? throw new \RuntimeException('Missing local checkout evidence'); }
            public function invoice(string $id):array { return $this->invoices[$id] ?? throw new \RuntimeException('Missing local invoice evidence'); }
            public function subscription(string $id):array { return $this->subscriptions[$id] ?? throw new \RuntimeException('Missing local subscription evidence'); }
        };
        app()->instance(MembershipCheckoutGateway::class,$gateway);
        DB::beginTransaction();
        try {
            $this->bookings();
            foreach(['marketplace','provider_site'] as $channel) foreach(['provider','bookboll'] as $payer) {
                [$program,$buyer,$promo]=$this->fixture($payer);
                $q=MembershipPromotion::quote($program,MembershipBillingQuote::for($program,null,false),$buyer,$promo->code,$channel);
                $service=app(MembershipCollections::class);$ref=(string)Str::uuid();$brand=$channel==='provider_site'?(string)$program->owner_user_id:null;
                $consent=['accepted_terms'=>true,'terms_fingerprint'=>$q['fingerprint'],'promocode'=>$promo->code];
                $service->purchase($program,$buyer,$brand,$ref,null,$consent);
                $o=MembershipCollection::where('reference',$ref)->firstOrFail();
                $gateway->sessions[$o->session_id]=$this->session($o,false);
                $service->purchase($program,$buyer,$brand,$ref,null,$consent);
                $this->same((int)$promo->fresh()->used_count,1,'Checkout retry uses one reservation');
                $blocked=false;
                try { MembershipPromotion::quote($program,MembershipBillingQuote::for($program,null,false),$buyer,$promo->code,$channel==='marketplace'?'provider_site':'marketplace'); }
                catch(HttpException $e) { $blocked=$e->getStatusCode()===422; }
                $this->same($blocked,true,'A second channel cannot borrow the first checkout hold');
                $gateway->sessions[$o->session_id]=$this->session($o,true);
                $service->refresh($o);$service->refresh($o);
                $p=Payment::findOrFail($o->fresh()->payment_id);$fee=$payer==='provider'?800:0;
                $this->same($o->amount_minor,$payer==='provider'?8000:9000,'Customer discount');
                $this->same((int)$p->financial_context['net_fee_minor'],$fee,'Saved funded fee');
                $this->same((int)$p->ownedAllocations()->sum('amount_minor'),$o->amount_minor,'Receipt allocations conserve paid amount');
                $this->same((int)BusinessWalletEntry::where('payment_id',$p->id)->sum('amount_minor'),3987-($payer==='provider'?420:0),'Actual AUD provider share');
                $member=ProviderMember::findOrFail($o->fresh()->member_id);
                $this->same((float)$member->agreed_fee,100.0,'Future manual renewals retain regular rate');
                $charge=$gateway->sessions[$o->session_id]['payment_intent']['latest_charge']+['amount'=>$o->amount_minor];
                $charge['amount_refunded']=$o->amount_minor;$charge['refunds']['data']=[['id'=>'re_verify_'.$p->id,'amount'=>$o->amount_minor,'status'=>'succeeded']];
                app(MembershipWalletLedger::class)->reconcile($p,$charge);app(MembershipWalletLedger::class)->reconcile($p,$charge);
                $this->same((int)BusinessWalletEntry::where('payment_id',$p->id)->sum('amount_minor'),-213,'Full refund retains original gateway cost once');
                $this->same((int)$promo->fresh()->used_count,1,'Refund does not recreate spent discount');
            }
            [$program,$buyer,$promo]=$this->fixture('bookboll',true);
            $q=MembershipPromotion::quote($program,MembershipBillingQuote::for($program,null,false),$buyer,$promo->code,'marketplace');
            $this->same($q['promotion_snapshot']['provider_minor'],0,'Owned membership has no provider allocation');
            $this->same($q['promotion_snapshot']['owner']['business_id'],null,'Independent membership operator controls ownership');
            $service=app(MembershipCollections::class);$ref=(string)Str::uuid();
            $service->purchase($program,$buyer,null,$ref,null,['accepted_terms'=>true,'terms_fingerprint'=>$q['fingerprint'],'promocode'=>$promo->code]);
            $o=MembershipCollection::where('reference',$ref)->firstOrFail();$gateway->sessions[$o->session_id]=$this->session($o,true);$service->refresh($o);
            $p=Payment::findOrFail($o->fresh()->payment_id);
            $this->same($p->financial_context['operator'],'bookboll','Owned payment routed to Bookboll');
            $this->same(BusinessWalletEntry::where('payment_id',$p->id)->count(),0,'Owned income never credits external wallet');
            $this->same($p->processing_cost['payer'],'bookboll','Owned processing cost belongs to Bookboll');
            [$program,$buyer,$promo]=$this->fixture('provider');
            $q=MembershipPromotion::quote($program,MembershipBillingQuote::for($program,null,false),$buyer,$promo->code,'marketplace');$ref=(string)Str::uuid();
            $service->purchase($program,$buyer,null,$ref,null,['accepted_terms'=>true,'terms_fingerprint'=>$q['fingerprint'],'promocode'=>$promo->code]);
            $o=MembershipCollection::where('reference',$ref)->firstOrFail();$session=$this->session($o,false);$session['status']='expired';$gateway->sessions[$o->session_id]=$session;
            $service->refresh($o);$service->refresh($o);
            $this->same((int)$promo->fresh()->used_count,0,'Confirmed expiry releases usage exactly once');
            $this->automatic($gateway);
            $this->offlineOwnership();
            $this->info(json_encode(['promotion_funding'=>'passed','assertions'=>$this->checks,'rolled_back'=>true,'external_calls'=>false]));
            return self::SUCCESS;
        } catch(\Throwable $e) { $this->error('Membership promotion verification failed: '.$e->getMessage());return self::FAILURE; }
        finally { while(DB::transactionLevel()>$level) DB::rollBack();app()->instance(MembershipCheckoutGateway::class,$oldGateway);ApiRequestor::setHttpClient($http); }
    }
    private function fixture(string $payer,bool $owned=false):array
    {
        $makeUser=fn()=>User::withoutEvents(fn()=>User::create(['name'=>'QA membership promo','email'=>'qa-membership-promo-'.Str::uuid().'@example.com','password'=>bcrypt(Str::random(40)),'status'=>'active']));
        $owner=$makeUser();$buyer=$makeUser();
        $business=Business::withoutEvents(fn()=>Business::create(['name'=>'QA membership promo','username'=>'qa-mem-'.Str::lower(Str::random(16)),'owner_id'=>$owner->id,'status'=>'active']));
        $venue=Venue::withoutEvents(fn()=>Venue::forceCreate(['name'=>'QA membership promo','business_id'=>$business->id,'owner_user_id'=>$owner->id,'status'=>'active','operator_type'=>'provider','currency_override'=>'QAR']));
        $program=ClassProgram::withoutEvents(fn()=>ClassProgram::forceCreate(['uuid'=>(string)Str::uuid(),'name'=>'QA membership promo','venue_id'=>$venue->id,'owner_user_id'=>(string)$owner->id,'mapped_owner_user_id'=>$owner->id,
            'operator_type'=>$owned?'bookboll':'provider','operating_business_id'=>$owned?null:$business->id,'status'=>'active','currency'=>'QAR','monthly_price'=>100,'billing_interval'=>'monthly','is_draft'=>false,
            'approval_status'=>'approved','show_on_marketplace'=>true,'show_on_provider_site'=>true,'contact_phone'=>'+97440000000','marketplace_commission_rate'=>10,'website_commission_rate'=>10]));
        $promo=Promocode::withoutEvents(fn()=>Promocode::create(['code'=>strtoupper('QAM'.Str::random(15)),'description'=>'Rollback verification','status'=>'active','applicable_to'=>'program','program_ids'=>[$program->id],
            'discount_type'=>'percentage','discount_value'=>20,'recipient'=>$payer,'owner_user_id'=>$payer==='provider'?$owner->id:null,'payment_methods'=>'online_only','currency'=>'QAR','usage_limit'=>1,'per_user_limit'=>1,'channels'=>['marketplace','site']]));
        return [$program,$buyer,$promo];
    }
    private function session(MembershipCollection $o,bool $paid):array
    {
        return ['id'=>$o->session_id,'status'=>$paid?'complete':'open','payment_status'=>$paid?'paid':'unpaid','currency'=>'qar','amount_total'=>$o->amount_minor,
            'metadata'=>['source'=>'member_dues','reference'=>$o->reference,'terms_fingerprint'=>$o->terms['sale_quote']['fingerprint']],
            'payment_intent'=>['id'=>'pi_verify_'.$o->id,'status'=>'succeeded','latest_charge'=>['id'=>'ch_verify_'.$o->id,'created'=>now()->timestamp,'currency'=>'qar','amount_captured'=>$o->amount_minor,'paid'=>true,'captured'=>true,
                'balance_transaction'=>['id'=>'txn_verify_'.$o->id,'currency'=>'aud','amount'=>4200,'fee'=>213,'net'=>3987]]]];
    }
    private function automatic(MembershipCheckoutGateway $gateway):void
    {
        [$program,$buyer,$promo]=$this->fixture('provider');$program->update(['listing_details'=>['billing_mode'=>'automatic']]);
        $q=MembershipPromotion::quote($program,MembershipBillingQuote::for($program,null,false),$buyer,$promo->code,'marketplace');$ref=(string)Str::uuid();
        app(MembershipCollections::class)->purchase($program,$buyer,null,$ref,null,['accepted_terms'=>true,'terms_fingerprint'=>$q['fingerprint'],'promocode'=>$promo->code]);
        $contract=MembershipCollection::where('reference',$ref)->firstOrFail();$sub='sub_verify_'.$contract->id;$first='in_verify_'.$contract->id;
        $start=now()->timestamp;$end=now()->addMonthNoOverflow()->timestamp;
        $gateway->subscriptions[$sub]=['id'=>$sub,'status'=>'active','start_date'=>$start,'current_period_end'=>$end,'latest_invoice'=>$first,
            'metadata'=>['source'=>'member_subscription','reference'=>$ref,'terms_fingerprint'=>$q['fingerprint']],'items'=>['data'=>[['price'=>['currency'=>'qar','unit_amount'=>10000]]]]];
        $invoice=['id'=>$first,'subscription'=>$sub,'currency'=>'qar','status'=>'paid','amount_due'=>8000,'amount_paid'=>8000,'billing_reason'=>'subscription_create',
            'lines'=>['data'=>[['type'=>'subscription','period'=>['start'=>$start,'end'=>$end]]]],'payment_intent'=>$this->session($contract,true)['payment_intent']];
        $gateway->invoices[$first]=$invoice;$billing=app(AutomaticMembershipBilling::class);$billing->invoice($first);$billing->invoice($first);
        $p=Payment::findOrFail(MembershipCollection::where('stripe_invoice_id',$first)->value('payment_id'));
        $this->same((int)$p->financial_context['net_fee_minor'],800,'First invoice receives discounted fee');
        $second=$first.'_renewal';$gateway->subscriptions[$sub]['latest_invoice']=$second;$gateway->subscriptions[$sub]['current_period_end']=now()->addMonthsNoOverflow(2)->timestamp;
        $invoice['id']=$second;$invoice['billing_reason']='subscription_cycle';$invoice['amount_due']=$invoice['amount_paid']=10000;
        $invoice['lines']['data'][0]['period']=['start'=>$end,'end'=>$gateway->subscriptions[$sub]['current_period_end']];
        $invoice['payment_intent']['id'].='_renewal';$invoice['payment_intent']['latest_charge']['id'].='_renewal';$invoice['payment_intent']['latest_charge']['amount_captured']=10000;
        $invoice['payment_intent']['latest_charge']['balance_transaction']['id'].='_renewal';$gateway->invoices[$second]=$invoice;$billing->invoice($second);$billing->invoice($second);
        $p=Payment::findOrFail(MembershipCollection::where('stripe_invoice_id',$second)->value('payment_id'));
        $this->same((float)$p->amount,100.0,'Recurring invoice retains full price');
        $this->same((int)$p->financial_context['net_fee_minor'],1000,'Recurring invoice retains full fee');
        $this->same(isset($p->financial_context['promotion_snapshot']),false,'Discount never repeats on later invoice');
        $this->same((int)$promo->fresh()->used_count,1,'Invoice replay never duplicates redemption');
    }
    private function bookings():void
    {
        [$program,$buyer,$promo]=$this->fixture('provider');
        $listing=\App\Models\Listing::withoutEvents(fn()=>\App\Models\Listing::forceCreate(['name'=>'QA booking promo','venue_id'=>$program->venue_id,
            'status'=>'active','base_price'=>100,'capacity'=>10,'slot_duration'=>60,'commission_rate'=>20,'website_commission_rate'=>20,
            'payment_options'=>['deposit'=>['percentage'=>20],'site_deposit_enabled'=>true]]))->fresh('venue');
        foreach(['marketplace','site'] as $surface) foreach(['online_payment','deposit_remaining_on_arrival'] as $method) foreach(['provider','bookboll'] as $payer) {
            $promo->forceFill(['discount_value'=>10,'recipient'=>$payer]);
            $parts=\App\Support\BookingPromotion::breakdown($promo,$listing,[100],$surface,$method);
            $this->same((float)$parts['discount'],10.0,'Booking discount on both channels');
            $this->same((float)$parts['fee'],$payer==='provider'?18.0:10.0,'Booking funded fee basis');
            $this->same((float)(100-$parts['discount']-$parts['fee']),$payer==='provider'?72.0:80.0,'Booking provider share conserves paid amount');
        }
        $promo->forceFill(['recipient'=>'bookboll','discount_value'=>50]);
        $parts=\App\Support\BookingPromotion::breakdown($promo,$listing,[100],'marketplace','online_payment');
        $this->same((float)$parts['discount'],20.0,'External platform discount cannot exceed earned fee');
        $this->same((float)$parts['fee'],0.0,'Capped platform discount cannot create a negative fee');
        $promo->forceFill(['recipient'=>'provider','discount_type'=>'fixed','discount_value'=>15,'max_discount_amount'=>5]);
        $this->same((float)\App\Support\BookingPromotion::breakdown($promo,$listing,[100],'marketplace','online_payment')['discount'],5.0,'Fixed promo cap');
        $promo->currency='AUD';$blocked=false;
        try { \App\Support\BookingPromotion::breakdown($promo,$listing,[100],'marketplace','online_payment'); }
        catch(\Illuminate\Validation\ValidationException $e) { $blocked=true; }
        $this->same($blocked,true,'A fixed amount cannot cross currencies');
        $promo->forceFill(['currency'=>'QAR','discount_type'=>'percentage','discount_value'=>50,'max_discount_amount'=>null,'recipient'=>'bookboll']);
        $listing->venue->forceFill(['operator_type'=>'bookboll'])->saveQuietly();$listing->load('venue');
        foreach(['marketplace','site'] as $surface) {
            $parts=\App\Support\BookingPromotion::breakdown($promo,$listing,[100],$surface,'online_payment');
            $this->same((float)$parts['discount'],50.0,'Owned venue discount uses company income, not external fee cap');
            $this->same((float)$parts['fee'],10.0,'Owned venue records its 20% internal commission on the discounted QAR 50; company entitlement remains QAR 50');
        }
    }
    private function offlineOwnership():void
    {
        [$program]=$this->fixture('provider');
        $program->update(['offline_commission_rate'=>4]);
        $originalBusiness=$program->operating_business_id;
        $member=ProviderMember::create(['program_id'=>$program->id,'name'=>'QA offline ownership','starts_on'=>now()->toDateString(),
            'ends_on'=>now()->addMonthNoOverflow()->toDateString(),'agreed_fee'=>100,'currency'=>'QAR','billing_interval'=>'once','status'=>'active','created_by'=>$program->mapped_owner_user_id]);
        $member=app(ProviderMemberLedger::class)->sync($member);$charge=$member->charges()->firstOrFail();
        $makeReceipt=fn()=>\App\Models\ProviderMemberPayment::create(['member_id'=>$member->id,'charge_id'=>$charge->id,'request_id'=>(string)Str::uuid(),
            'amount'=>40,'method'=>'cash','paid_on'=>now()->toDateString(),'recorded_by'=>$program->mapped_owner_user_id]);
        $fees=app(\App\Services\MembershipOfflineFees::class);$first=$makeReceipt();$fees->record($member,$first);
        \App\Support\MembershipContractOwner::capture($member);
        [$newProgram]=$this->fixture('provider');
        $program->forceFill(['operating_business_id'=>$newProgram->operating_business_id,'mapped_owner_user_id'=>$newProgram->mapped_owner_user_id,
            'owner_user_id'=>$newProgram->owner_user_id,'offline_commission_rate'=>12])->save();
        $second=$makeReceipt();$fees->record($member->fresh(),$second);$fees->record($member->fresh(),$second);
        foreach([$first,$second] as $receipt) {
            $receipt->refresh();$debt=\App\Models\BusinessWalletDebt::where('event_key','member-offline:'.$receipt->id)->sole();
            $this->same($receipt->financial_context['business_id'],(int)$originalBusiness,'Offline receipt retains original contract business');
            $this->same($receipt->platform_fee_minor,160,'Offline receipt retains agreed fee after operator change');
            $this->same($debt->business_id,(int)$originalBusiness,'System fee debt belongs to original recipient');
            $this->same($debt->amount_minor,160,'System fee is assessed exactly once');
        }
    }
}
