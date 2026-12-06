<?php
namespace App\Console\Commands;
use App\Models\{Booking,Business,ClassProgram,FinancialContract,Listing,ProviderMember,User,Venue};
use App\Services\{ApprovalsDashboardService,VenueReassignmentService};
use App\Support\{AccessScope,ApprovalReview,BookingFulfillment,MembershipContractOwner,MembershipFinancialAccess,MembershipListingPolicy};
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Auth,DB,Http,Notification};
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

/** Preview-only rollback rehearsal: no real operator changes, messages or money. */
class VerifyVenueTransferPreview extends Command
{
    protected $signature='preview:verify-venue-transfers';
    protected $description='Verify operating cutovers, retained historical finance, privacy and approval versions using rollback fixtures';
    private int $checks=0;
    private function same($actual,$expected,string $label):void {if($actual!==$expected)throw new \RuntimeException($label.': '.json_encode([$actual,$expected]));$this->checks++;}
    public function handle():int {
        if(!config('preview.enabled')||!config('preview.workspace')||config('database.connections.mysql.database')!=='bookboll_preview')return self::FAILURE;
        Http::preventStrayRequests();Notification::fake();$level=DB::transactionLevel();$previous=Auth::user();DB::beginTransaction();
        try {
            $actors=[];$businesses=[];
            foreach(['admin'=>'super_admin','old'=>'provider_admin','new'=>'provider_admin'] as $key=>$role){
                Role::findOrCreate($role,'web');
                $u=User::withoutEvents(fn()=>User::create(['name'=>'QA venue '.$key,'email'=>'qa-venue-'.Str::uuid().'@example.com','password'=>bcrypt(Str::random(40)),'status'=>'active']));$u->assignRole($role);$actors[$key]=$u;
                if($key!=='admin')$businesses[$key]=Business::withoutEvents(fn()=>Business::create(['name'=>'QA operator '.$key,'username'=>'qa-venue-'.Str::lower(Str::random(10)),'owner_id'=>$u->id,'status'=>'active']));
            }
            Auth::setUser($actors['admin']);
            $v=Venue::withoutEvents(fn()=>Venue::forceCreate(['name'=>'QA cutover court','status'=>'active','approval_status'=>'approved','business_id'=>$businesses['old']->id,'owner_user_id'=>$actors['old']->id,'operator_type'=>'provider','currency_override'=>'QAR','timezone_override'=>'Asia/Qatar']));
            $b=Booking::withoutEvents(fn()=>Booking::forceCreate(['user_id'=>$actors['old']->id,'venue_id'=>$v->id,'date'=>now()->addWeek()->toDateString(),'start_time'=>'10:00','end_time'=>'11:00','status'=>'confirmed','subtotal'=>100,'total_price'=>100,'currency'=>'QAR','financial_context'=>['operator'=>'provider','business_id'=>$businesses['old']->id,'fee_rate'=>10]]));
            $p=ClassProgram::withoutEvents(fn()=>ClassProgram::forceCreate(['uuid'=>(string)Str::uuid(),'name'=>'QA transferred class','venue_id'=>$v->id,'mapped_owner_user_id'=>$actors['old']->id,'owner_user_id'=>(string)$actors['old']->id,'currency'=>'QAR','monthly_price'=>100]));
            $m=ProviderMember::create(['program_id'=>$p->id,'name'=>'QA continuing member','starts_on'=>now()->subDay()->toDateString(),'currency'=>'QAR','created_by'=>$actors['admin']->id,'status'=>'active','agreed_fee'=>100,'billing_interval'=>'once']);
            $original=$b->fresh()->getAttributes();$postings=DB::table('business_wallet_entries')->count();
            $request=fn($data)=>Request::create('/','POST',$data)->setUserResolver(fn()=>$actors['admin']);
            $service=app(VenueReassignmentService::class);
            $review=$service->preview($request(['business_id'=>$businesses['new']->id,'effective_at'=>now()->toIso8601String(),'program_ids'=>[$p->id],'arrival_collection'=>'original_business']),$v->id)->getData(true)['data'];
            $service->transfer($request(['preview_token'=>$review['preview_token'],'idempotency_key'=>(string)Str::uuid()]),$v->id);
            $this->same((int)$v->fresh()->business_id,$businesses['new']->id,'New business operates venue');
            $this->same($b->fresh()->getAttributes(),$original,'Original receipt/refund ownership stays unchanged');
            $this->same(DB::table('business_wallet_entries')->count(),$postings,'Operating change creates no wallet money');
            $this->same(AccessScope::canReadBooking($actors['old'],$b),true,'Original owner retains source history');
            $this->same(AccessScope::canAccessBooking($actors['old'],$b),false,'Original owner cannot alter future operations');
            $this->same(AccessScope::canCollectBooking($actors['old'],$b),true,'Original arrival receivable retained');
            $this->same(AccessScope::canCollectBooking($actors['new'],$b),false,'New operator cannot collect old seller receivable');
            $this->same(BookingFulfillment::allowed($actors['new'],$b),true,'New operator receives fulfillment access');
            $this->same(array_key_exists('total_price',BookingFulfillment::summary($b)),false,'Fulfillment omits historical amounts');
            $this->same((int)MembershipContractOwner::snapshot($m)['business_id'],$businesses['old']->id,'Committed member collections retain financial owner');
            $this->same(MembershipFinancialAccess::canReadMoney($actors['new'],$m),false,'New operator cannot read old membership amounts');
            $this->same((int)MembershipListingPolicy::business($p->fresh())->id,$businesses['new']->id,'New enrolments use new operator');
            $li=Listing::withoutEvents(fn()=>Listing::create(['venue_id'=>$v->id,'name'=>'QA pending listing','base_price'=>100,'capacity'=>1,'slot_duration'=>60,'payment_options'=>[],'status'=>'active','approval_status'=>'pending','eligibility_status'=>'eligible']));
            $version=ApprovalReview::version($li->fresh());$li->update(['name'=>'QA changed listing']);$rejected=false;
            try{app(ApprovalsDashboardService::class)->approve($request(['review_version'=>$version]),'listing',(string)$li->id);}catch(\Symfony\Component\HttpKernel\Exception\HttpException $e){$rejected=$e->getStatusCode()===409;}
            $this->same($rejected,true,'Stale approval is rejected');
            $this->info(json_encode(['venue_transfers'=>'passed','assertions'=>$this->checks,'rolled_back'=>true,'external_calls'=>false]));return self::SUCCESS;
        }catch(\Throwable $e){$this->error('Venue transfer verification failed: '.$e->getMessage());return self::FAILURE;}
        finally{while(DB::transactionLevel()>$level)DB::rollBack();if($previous)Auth::setUser($previous);else Auth::forgetGuards();}
    }
}
