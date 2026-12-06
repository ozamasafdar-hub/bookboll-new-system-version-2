<?php
namespace App\Services;
use App\Models\{FinancialContract,Payment,VenueBusinessTransfer,VenueFinancialHandover};
use App\Support\{AccessScope,MembershipContractOwner};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Records the accepted scope; economic activation belongs to the accounting service. */
class VenueFinancialHandoverService
{
    private function authorize(Request $r): void {abort_unless(AccessScope::isGlobal($r->user()),403,'A superadmin must review a financial handover.');}
    public function create(Request $r,int $venueId){
        $this->authorize($r);
        $d=$r->validate(['transfer_id'=>'required|integer','contracts'=>'required|array|min:1','contracts.*.contract_id'=>'required|integer|distinct','contracts.*.expected_version'=>'required|integer|min:1','contracts.*.payment_ids'=>'present|array','contracts.*.payment_ids.*'=>'integer|distinct','contracts.*.cost_responsibility'=>'required|in:original_party,assignee','contracts.*.obligations.refunds'=>'required|boolean','contracts.*.obligations.disputes'=>'required|boolean','contracts.*.obligations.future_collections'=>'required|boolean','contracts.*.obligations.arrival_collection'=>'required|in:original_business','acceptance.from_name'=>'required|string|max:200','acceptance.to_name'=>'required|string|max:200','acceptance.reference'=>'required|string|max:2000','compensation.amount_minor'=>'required|integer|min:0','compensation.currency'=>'required|in:AUD']);
        return DB::transaction(function()use($r,$venueId,$d){
            $transfer=VenueBusinessTransfer::whereKey($d['transfer_id'])->where('venue_id',$venueId)->lockForUpdate()->firstOrFail();
            $candidate=['contracts'=>$d['contracts'],'acceptance'=>$d['acceptance'],'compensation'=>$d['compensation'],'effective_at'=>$transfer->effective_at->toIso8601String()];
            $evidence=$this->evidence($venueId,$transfer->from_business_id,$candidate);
            $candidate['reviewed_evidence']=$evidence;
            $proposal=VenueFinancialHandover::create(['reference'=>(string)Str::uuid(),'venue_transfer_id'=>$transfer->id,'from_business_id'=>$transfer->from_business_id,'to_business_id'=>$transfer->to_business_id,'candidate'=>$candidate,'review_version'=>hash('sha256',json_encode($candidate)),'created_by'=>$r->user()->id]);
            $candidate['economic_review']=app(FinancialHandoverAccounting::class)->preview($proposal);
            $proposal->update(['candidate'=>$candidate,'review_version'=>hash('sha256',json_encode($candidate))]);
            return sendSuccess('Financial handover ready for review',['handover'=>$proposal]);
        });
    }
    public function show(Request $r,int $venueId,int $id){$this->authorize($r);return sendSuccess('Financial handover',['handover'=>$this->proposal($venueId,$id)]);}
    private function proposal(int $venueId,int $id): VenueFinancialHandover {
        return VenueFinancialHandover::whereKey($id)->whereIn('venue_transfer_id',VenueBusinessTransfer::where('venue_id',$venueId)->select('id'))->firstOrFail();
    }
    public function approve(Request $r,int $venueId,int $id){
        $this->authorize($r);$d=$r->validate(['review_version'=>'required|string|size:64']);
        return DB::transaction(function()use($r,$venueId,$id,$d){
            $p=$this->proposal($venueId,$id);$p=VenueFinancialHandover::whereKey($p->id)->lockForUpdate()->firstOrFail();
            abort_unless($p->status==='proposed'&&hash_equals($p->review_version,$d['review_version']),409,'This proposal changed or was already reviewed.');
            $current=$this->evidence($venueId,$p->from_business_id,$p->candidate);
            abort_unless(hash_equals(hash('sha256',json_encode($current)),hash('sha256',json_encode($p->candidate['reviewed_evidence']))),409,'The selected contracts or receipts changed. Create a fresh handover review.');
            $economics=app(FinancialHandoverAccounting::class)->preview($p);
            abort_unless(($economics['fingerprint']??null)===($p->candidate['economic_review']['fingerprint']??null),409,'The financial position changed. Prepare a fresh review.');
            $p->update(['status'=>'approved','reviewed_by'=>$r->user()->id,'approved_at'=>now()]);
            return sendSuccess('Financial handover approved',['handover'=>$p]);
        });
    }
    public function activate(Request $r,int $venueId,int $id){
        $this->authorize($r);$p=$this->proposal($venueId,$id);
        abort_unless(in_array($p->status,['approved','active'],true),409,'Review and approve this handover before activation.');
        $result=app(FinancialHandoverAccounting::class)->activate($p);
        return sendSuccess('Financial handover activation',['handover'=>$p->fresh(),'result'=>$result]);
    }
    private function evidence(int $venueId,?int $fromBusiness,array $candidate): array {
        $evidence=[];
        foreach($candidate['contracts'] as $selected){
            $c=FinancialContract::whereKey($selected['contract_id'])->where('venue_id',$venueId)->lockForUpdate()->firstOrFail();
            abort_if($c->subject_type!=='member' && ($selected['obligations']['future_collections']??false),422,'Existing booking arrival balances remain with the original business.');
            $owner=MembershipContractOwner::effective($c);
            abort_unless((int)$c->original_business_id===(int)$fromBusiness,422,'Each selected historical contract must belong to the transferring business.');
            abort_unless((int)$owner['ownership_version']===(int)$selected['expected_version'],409,'Contract ownership changed. Refresh the review.');
            $payments=Payment::whereIn('id',$selected['payment_ids'])->orderBy('id')->get();
            abort_unless($payments->count()===count($selected['payment_ids']),422,'A selected payment is missing.');
            foreach($payments as $payment){
                $belongs=$c->subject_type==='booking'?(int)$payment->booking_id===(int)$c->subject_id:(int)($payment->financial_context['member_id']??0)===(int)$c->subject_id;
                abort_unless($belongs,422,'A selected receipt does not belong to its contract.');
            }
            $evidence[]=['contract_id'=>$c->id,'ownership'=>$owner,'payments'=>$payments->map->getAttributes()->all()];
        }
        return $evidence;
    }
}
