<?php
namespace App\Services;

use App\Models\{Booking,Business,ClassProgram,FinancialContract,MembershipCollection,ProviderMember,Venue,VenueBusinessTransfer};
use App\Support\{AccessScope,BusinessMembershipSync,MembershipContractOwner,MembershipListingPolicy};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Carbon\CarbonImmutable;

/** Operating-business changes are deliberately separate from financial handovers. */
class VenueReassignmentService
{
    private function venue(Request $r,int $id): Venue {
        abort_unless(AccessScope::isGlobal($r->user()),403,'A superadmin must review a business change.');
        return Venue::findOrFail($id);
    }
    public function options(Request $r,int $id){
        $v=$this->venue($r,$id);
        return sendSuccess('Business change options',['contract_version'=>2,'can_transfer'=>true,
            'businesses'=>Business::where('status',Business::STATUS_ACTIVE)->orderBy('name')->get(['id','name']),
            'programs'=>ClassProgram::where('venue_id',$id)->get()->map(fn($p)=>['id'=>$p->id,'name'=>$p->name,'business_name'=>MembershipListingPolicy::business($p)?->name??'Bookboll']),
            'timezone'=>$v->timezone_override?:config('app.timezone'),
            'transfers'=>VenueBusinessTransfer::where('venue_id',$id)->latest('id')->limit(10)->get()]);
    }
    public function preview(Request $r,int $id){
        $v=$this->venue($r,$id);
        $d=$r->validate(['business_id'=>'nullable|integer|exists:businesses,id','effective_at'=>'required|date','program_ids'=>'present|array','program_ids.*'=>'integer|distinct','arrival_collection'=>'required|in:original_business']);
        $at=CarbonImmutable::parse($d['effective_at']); abort_if($at->lt(now()->subMinutes(2)),422,'Choose now or a future time.');
        $scope=['program_ids'=>array_values($d['program_ids']),'arrival_collection'=>'original_business'];
        // Freeze contract ownership before any operator can change. This registry
        // adds provenance; it does not rewrite a payment or post wallet funds.
        DB::transaction(function()use($v){
            ClassProgram::where('venue_id',$v->id)->orderBy('id')->lockForUpdate()->get();
            $locked=Venue::whereKey($v->id)->lockForUpdate()->firstOrFail();
            $this->captureContracts($locked);
        });
        $impact=$this->impact($v,$d['business_id']??null,$scope);
        $t=VenueBusinessTransfer::create(['reference'=>(string)Str::uuid(),'venue_id'=>$id,'from_business_id'=>$v->business_id,'to_business_id'=>$d['business_id']??null,'from_operator'=>$v->operator_type?:($v->business_id?'provider':'bookboll'),'to_operator'=>empty($d['business_id'])?'bookboll':'provider','actor_id'=>$r->user()->id,'status'=>'review','effective_at'=>$at->utc(),'scope'=>$scope,'impact'=>$impact,'review_version'=>$impact['version']]);
        $contracts=$this->contracts($v->id);
        return sendSuccess('Review business change',['contract_version'=>2,'preview_token'=>$t->reference,'transfer'=>$t,'impact'=>$impact,'contracts'=>$contracts]);
    }
    private function contracts(int $venueId) {
        return FinancialContract::where('venue_id',$venueId)->get()->map(function($c){
            $payments=\App\Models\Payment::query();
            if($c->subject_type==='booking')$payments->where('booking_id',$c->subject_id);
            else $payments->where('financial_context->member_id',$c->subject_id);
            return ['id'=>$c->id,'subject_type'=>$c->subject_type,'subject_id'=>$c->subject_id,'owner'=>MembershipContractOwner::effective($c),'payments'=>$payments->orderBy('id')->get(['id','payment_id','amount','currency','status'])];
        });
    }
    public function show(Request $r,int $venueId,int $transferId) {
        $this->venue($r,$venueId);
        return $this->payload(VenueBusinessTransfer::whereKey($transferId)->where('venue_id',$venueId)->firstOrFail());
    }
    public function cancel(Request $r,int $venueId,int $transferId) {
        $this->venue($r,$venueId);
        return DB::transaction(function()use($venueId,$transferId){
            $t=VenueBusinessTransfer::whereKey($transferId)->where('venue_id',$venueId)->lockForUpdate()->firstOrFail();
            abort_unless(in_array($t->status,['review','scheduled','blocked'],true),409,'An active business change cannot be cancelled. Prepare a new change instead.');
            $t->update(['status'=>'cancelled']);
            return $this->payload($t);
        });
    }
    public function transfer(Request $r,int $id){
        $this->venue($r,$id);
        $d=$r->validate(['preview_token'=>'required|uuid','idempotency_key'=>'required|string|max:120']);
        return DB::transaction(function()use($r,$id,$d){
            $t=VenueBusinessTransfer::where('reference',$d['preview_token'])->where('venue_id',$id)->lockForUpdate()->firstOrFail();
            abort_unless((int)$t->actor_id===(int)$r->user()->id,403,'This review belongs to another reviewer.');
            if($t->idempotency_key===$d['idempotency_key']) return $this->payload($t);
            abort_unless($t->status==='review',409,'This review has already been confirmed.');
            abort_if($t->updated_at->lt(now()->subMinutes(20)),409,'The review expired. Review the change again.');
            ClassProgram::where('venue_id',$id)->orderBy('id')->lockForUpdate()->get();
            $v=Venue::whereKey($id)->lockForUpdate()->firstOrFail();
            $impact=$this->impact($v,$t->to_business_id,$t->scope);
            abort_unless(hash_equals($t->review_version,$impact['version']),409,'The venue or affected contracts changed. Review again.');
            abort_if($impact['blockers'],409,implode(' ',$impact['blockers']));
            abort_if(VenueBusinessTransfer::where('venue_id',$id)->where('status','scheduled')->exists(),409,'A business change is already scheduled.');
            $t->update(['status'=>'scheduled','approved_at'=>now(),'idempotency_key'=>$d['idempotency_key']]);
            if($t->effective_at->lte(now())) $this->activate($t);
            return $this->payload($t->fresh());
        },3);
    }
    public function activate(VenueBusinessTransfer $t): void {
        DB::transaction(function()use($t){
            $t=VenueBusinessTransfer::whereKey($t->id)->lockForUpdate()->firstOrFail();
            if($t->status!=='scheduled'||$t->effective_at->gt(now()))return;
            $programs=ClassProgram::where('venue_id',$t->venue_id)->orderBy('id')->lockForUpdate()->get();
            $v=Venue::whereKey($t->venue_id)->lockForUpdate()->firstOrFail();
            $impact=$this->impact($v,$t->to_business_id,$t->scope);
            if($impact['blockers']||!hash_equals($t->review_version,$impact['version'])){$t->update(['status'=>'blocked','error'=>$impact['blockers']?implode(' ',$impact['blockers']):'New or changed contracts require another impact review.']);return;}
            foreach(Booking::where('venue_id',$v->id)->orderBy('id')->lockForUpdate()->get() as $booking){
                $snapshot=$booking->financial_context?:['business_id'=>$v->business_id,'operator'=>$v->operator_type?:($v->business_id?'provider':'bookboll'),'source'=>'venue_at_review'];
                FinancialContract::firstOrCreate(['subject_type'=>'booking','subject_id'=>$booking->id],['venue_id'=>$v->id,'original_business_id'=>$snapshot['business_id']??null,'original_operator'=>$snapshot['operator']??'bookboll','snapshot'=>$snapshot,'created_at'=>now()]);
            }
            foreach($programs as $program){
                foreach(ProviderMember::where('program_id',$program->id)->orderBy('id')->lockForUpdate()->get() as $member) MembershipContractOwner::capture($member);
                $moves=in_array((int)$program->id,array_map('intval',$t->scope['program_ids']),true);
                $business=$moves?($t->to_business_id?Business::findOrFail($t->to_business_id):null):MembershipListingPolicy::business($program);
                $attrs=['operating_business_id'=>$business?->id,'operator_type'=>$business?'provider':'bookboll'];
                if($moves){$owner=$business?BusinessMembershipSync::ownerUserIdForBusiness($business->id):null;$attrs+=['mapped_owner_user_id'=>$owner,'owner_user_id'=>$owner?(string)$owner:null];}
                $program->forceFill($attrs)->save();
            }
            $owner=$t->to_business_id?BusinessMembershipSync::ownerUserIdForBusiness($t->to_business_id):null;
            foreach(FinancialContract::where('venue_id',$v->id)->orderBy('id')->lockForUpdate()->get() as $contract){
                if($contract->subject_type==='member'){
                    $member=ProviderMember::find($contract->subject_id);
                    if(!$member||!in_array((int)$member->program_id,array_map('intval',$t->scope['program_ids']),true))continue;
                }
                $previous=MembershipContractOwner::effective($contract);
                $contract->assignments()->create(['version'=>(int)$previous['ownership_version']+1,'business_id'=>$t->to_business_id,'operator'=>$t->to_operator,'effective_at'=>now(),
                    'terms'=>['scope'=>'future_obligations','venue_transfer_id'=>$t->id,'financial_snapshot'=>$previous,'service_from'=>now($v->timezone_override?:config('app.timezone'))->toDateString(),'historical_funds'=>'unchanged','arrival_collection'=>'original_business'],'created_at'=>now()]);
            }
            $v->forceFill(['business_id'=>$t->to_business_id,'owner_user_id'=>$owner,'operator_type'=>$t->to_operator])->save();
            $t->update(['status'=>'active','activated_at'=>now(),'error'=>null]);
        },3);
    }
    public function impact(Venue $v,?int $destination,array $scope): array {
        $blockers=[];$target=$destination?Business::find($destination):null;
        if($destination&&$target?->status!==Business::STATUS_ACTIVE)$blockers[]='Choose an active destination business.';
        if((int)$destination===(int)$v->business_id&&($destination||$v->operator_type==='bookboll'))$blockers[]='This business already operates the venue.';
        $programs=ClassProgram::where('venue_id',$v->id)->orderBy('id')->get();
        if(array_diff($scope['program_ids'],$programs->modelKeys()))$blockers[]='A selected membership listing does not belong to this venue.';
        $bookings=Booking::where('venue_id',$v->id)->orderBy('id')->get();
        $members=ProviderMember::whereIn('program_id',$programs->modelKeys())->orderBy('id')->get();
        $open=MembershipCollection::whereIn('program_id',$scope['program_ids'])->whereIn('status',['open','settling','invoice_due'])->count();
        foreach($bookings as $booking){$ctx=$booking->financial_context?:['operator'=>$v->operator_type,'business_id'=>$v->business_id];if(($ctx['operator']??null)==='provider'&&empty($ctx['business_id'])){$blockers[]='A historical booking has no verified financial business. Reconcile its ownership before transferring this venue.';break;}}
        $pending=$bookings->where('status','pending')->count();
        if($open||$pending)$blockers[]='Resolve pending checkouts before the operating business changes.';
        // Fulfillment access is not permission to access the old seller's finances.
        $active=$bookings->filter(fn($b)=>!in_array($b->status,['cancelled','completed'],true)&&$b->date>=now($v->timezone_override?:config('app.timezone'))->toDateString())->count();
        $activeMembers=$members->filter(fn($m)=>in_array($m->effectiveStatus(),['active','paused','upcoming'],true))->count();
        $arrival=$bookings->filter(fn($b)=>(float)$b->due_amount>0)->count();
        return ['bookings'=>$bookings->count(),'memberships'=>$members->count(),'future_bookings'=>$active,'active_memberships'=>$activeMembers,'arrival_balances'=>$arrival,'pending_checkouts'=>$open+$pending,'blockers'=>$blockers,
            'version'=>hash('sha256',json_encode([$v->getAttributes(),$target?->only(['id','status','owner_id','updated_at']),$target?BusinessMembershipSync::ownerUserIdForBusiness($target->id):null,$scope,$programs->map->getAttributes(),$bookings->map->getAttributes(),$members->map->getAttributes()])),
            'financial_effect'=>'Future service obligations go to the new business. Historical receipts, unpaid receivables and wallet money keep their saved owner unless separately reviewed.'];
    }
    private function payload(VenueBusinessTransfer $t){return sendSuccess('Business change '.$t->status,['contract_version'=>2,'preview_token'=>$t->reference,'transfer'=>$t,'impact'=>$t->impact,'venue'=>Venue::find($t->venue_id),'contracts'=>$this->contracts($t->venue_id),'handovers'=>\App\Models\VenueFinancialHandover::where('venue_transfer_id',$t->id)->latest('id')->get()]);}

    private function captureContracts(Venue $v): void {
        foreach(Booking::where('venue_id',$v->id)->orderBy('id')->lockForUpdate()->get() as $booking){
            $snapshot=$booking->financial_context?:['business_id'=>$v->business_id,'operator'=>$v->operator_type?:($v->business_id?'provider':'bookboll'),'source'=>'venue_at_review'];
            if(($snapshot['operator']??null)==='provider'&&empty($snapshot['business_id']))continue;
            FinancialContract::firstOrCreate(['subject_type'=>'booking','subject_id'=>$booking->id],['venue_id'=>$v->id,'original_business_id'=>$snapshot['business_id']??null,'original_operator'=>$snapshot['operator']??'bookboll','snapshot'=>$snapshot,'created_at'=>now()]);
        }
        foreach(ProviderMember::whereIn('program_id',ClassProgram::where('venue_id',$v->id)->select('id'))->orderBy('id')->lockForUpdate()->get() as $member)MembershipContractOwner::capture($member);
    }
}
