<?php
namespace App\Http\Controllers;
use App\Models\{ClassProgram,ProviderMember,ProviderMemberPlan,ProviderMemberClass};
use App\Services\ProviderMemberLedger;
use App\Support\MembershipListingPolicy as Policy;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ProviderMembershipSuiteController extends Controller {
    private function programs(Request $r) { return Policy::scope(ClassProgram::query(),$r->user()); }
    private function plans(Request $r) { return ProviderMemberPlan::whereIn('program_id',$this->programs($r)->select('id')); }
    private function classes(Request $r) { return ProviderMemberClass::whereIn('program_id',$this->programs($r)->select('id')); }
    public function index(Request $r) {
        return sendSuccess('Membership plans and classes loaded',[
            'plans'=>$this->plans($r)->with('program.venue')->orderBy('name')->get(),
            'classes'=>$this->classes($r)->with('program.venue')->orderBy('name')->get(),
            'programs'=>$this->programs($r)->with('venue')->orderBy('name')->get()->map(fn($p)=>['id'=>$p->id,'name'=>$p->name,'venue_name'=>$p->venue?->name,'currency'=>$p->currency ?: 'QAR','country_iso'=>($p->venue?->country?->iso2 ?: $p->venue?->country?->iso_code),'timezone'=>$p->venue?->timezone_override ?: config('app.timezone')]),
        ]);
    }
    public function savePlan(Request $r, ?int $id=null) {
        $d=$r->validate(['program_id'=>'required|integer','name'=>'required|string|max:120','interval'=>'required|in:once,weekly,monthly,yearly','amount'=>'required|numeric|min:0|max:1000000','currency'=>'required|regex:/^[A-Z]{3}$/','description'=>'nullable|string|max:2000','public_sale'=>'sometimes|boolean','active'=>'required|boolean']);
        $this->programs($r)->findOrFail($d['program_id']);
        $p=$id?$this->plans($r)->findOrFail($id):new ProviderMemberPlan(['created_by'=>$r->user()->id]);
        abort_if($id && $p->program_id!=$d['program_id'],422,'A plan cannot move to another membership listing.');
        $p->fill($d)->save(); return sendSuccess('Plan saved. Existing members keep their agreed terms.',['plan'=>$p]);
    }
    public function saveClass(Request $r, ?int $id=null) {
        $d=$r->validate(['program_id'=>'required|integer','plan_id'=>'nullable|integer','name'=>'required|string|max:120','coach'=>'nullable|string|max:120','starts_on'=>'required|date_format:Y-m-d','ends_on'=>'nullable|date_format:Y-m-d|after_or_equal:starts_on','weekdays'=>'required|array|min:1|max:7','weekdays.*'=>'integer|between:0,6|distinct','starts_at'=>'required|date_format:H:i','ends_at'=>'required|date_format:H:i|after:starts_at','active'=>'required|boolean']);
        $this->programs($r)->findOrFail($d['program_id']);
        if (!empty($d['plan_id'])) $this->plans($r)->where('program_id',$d['program_id'])->findOrFail($d['plan_id']);
        $c=$id?$this->classes($r)->findOrFail($id):new ProviderMemberClass(['created_by'=>$r->user()->id]);
        if ($id) {
            abort_if($c->from_listing, 422, 'Edit these class dates and times in the membership listing. You can cancel an individual class in the calendar.');
            abort_if($c->program_id!=$d['program_id'],422,'A class cannot move to another membership listing.');
            // Keep historical roster/time identity. Stop a schedule and create a new one for changed times.
            foreach (['plan_id','starts_on','starts_at','ends_at','weekdays'] as $key) {
                $old=$c->$key; if(in_array($key,['starts_at','ends_at'])) $old=substr($old,0,5);
                abort_if($old!=($d[$key]??null),422,'Create a new class schedule to change its dates, times, days or plan. You can end this schedule first.');
            }
        }
        if (!$d['active'] && ($c->active || !$c->exists)) $d['stopped_on']=now($c->program?->venue?->timezone_override ?: config('app.timezone'))->toDateString();
        if ($d['active']) $d['stopped_on']=null;
        $c->fill($d)->save(); return sendSuccess('Class schedule saved',['class'=>$c]);
    }
    private function occurs(ProviderMemberClass $c,string $date): bool {
        return $date>=$c->starts_on && (!$c->ends_on || $date<=$c->ends_on) && in_array(CarbonImmutable::parse($date)->dayOfWeek,$c->weekdays);
    }
    private function stopped(ProviderMemberClass $c,string $date): bool { return !$c->active && (!$c->stopped_on || $date >= $c->stopped_on); }
    public function calendar(Request $r) {
        $d=$r->validate(['from'=>'required|date_format:Y-m-d','to'=>'required|date_format:Y-m-d|after_or_equal:from','program_id'=>'nullable|integer']);
        abort_if(CarbonImmutable::parse($d['from'])->diffInDays(CarbonImmutable::parse($d['to']))>31,422,'Choose a range of up to 31 days.');
        $query=$this->classes($r)->with('program.venue')->where('starts_on','<=',$d['to'])->where(fn($q)=>$q->whereNull('ends_on')->orWhere('ends_on','>=',$d['from']));
        if (!empty($d['program_id'])) $query->where('program_id',$d['program_id']);
        $rows=[];
        foreach ($query->get() as $c) {
            $overrides=DB::table('provider_member_class_dates')->where('class_id',$c->id)->whereBetween('held_on',[$d['from'],$d['to']])->get()->keyBy('held_on');
            for($date=CarbonImmutable::parse($d['from']);$date->toDateString()<=$d['to'];$date=$date->addDay()) {
                $day=$date->toDateString(); if (!$this->occurs($c,$day)) continue;
                $override=$overrides->get($day);
                $rows[]=array_merge($c->toArray(),['held_on'=>$day,'cancelled'=>$this->stopped($c,$day) || (bool)$override?->cancelled,'reason'=>$override?->reason,'timezone'=>$c->program?->venue?->timezone_override ?: config('app.timezone')]);
            }
        }
        return sendSuccess('Membership calendar loaded',['sessions'=>collect($rows)->sortBy(fn($x)=>$x['held_on'].$x['starts_at'])->values()]);
    }
    private function occurrence(Request $r,int $id,string $date): array {
        \Illuminate\Support\Facades\Validator::make(['date'=>$date],['date'=>'required|date_format:Y-m-d'])->validate();
        $c=$this->classes($r)->with('program.venue')->findOrFail($id);
        abort_unless(preg_match('/^\d{4}-\d{2}-\d{2}$/',$date) && $this->occurs($c,$date),404,'No class on this date.');
        $session=DB::table('provider_member_class_dates')->where('class_id',$id)->where('held_on',$date)->first();
        return [$c,$session];
    }
    private function rosterQuery(ProviderMemberClass $c,string $date) {
        return ProviderMember::where('program_id',$c->program_id)->when($c->plan_id,fn($q)=>$q->where('plan_id',$c->plan_id))
            ->where('starts_on','<=',$date)->where(fn($q)=>$q->whereNull('ends_on')->orWhere('ends_on','>=',$date));
    }
    public function roster(Request $r,int $id,string $date) {
        [$c,$session]=$this->occurrence($r,$id,$date); $ledger=app(ProviderMemberLedger::class);
        $members=$this->rosterQuery($c,$date)->orderBy('name')->get()->map(function($m) use($session,$ledger){
            $m=$ledger->sync($m);$money=$ledger->summary($m);
            $attendance=$session?$m->attendance()->where('class_date_id',$session->id)->first():null;
            return ['id'=>$m->id,'name'=>$m->name,'phone'=>$m->phone,'status'=>$m->status,'currency'=>$m->currency,'balance'=>$money['balance'],'attendance'=>$attendance?->status,'note'=>$attendance?->note];
        });
        return sendSuccess('Class register loaded',['class'=>$c,'held_on'=>$date,'cancelled'=>$this->stopped($c,$date) || (bool)$session?->cancelled,'reason'=>$session?->reason,'members'=>$members,'today'=>now($c->program?->venue?->timezone_override ?: config('app.timezone'))->toDateString()]);
    }
    public function cancelClass(Request $r,int $id,string $date) {
        $d=$r->validate(['cancelled'=>'required|boolean','reason'=>'required|string|max:500']);
        [$c]=$this->occurrence($r,$id,$date);
        DB::transaction(function()use($r,$id,$date,$d){
            ProviderMemberClass::whereKey($id)->lockForUpdate()->firstOrFail();
            DB::table('provider_member_class_dates')->updateOrInsert(['class_id'=>$id,'held_on'=>$date],$d+['updated_by'=>$r->user()->id,'updated_at'=>now(),'created_at'=>now()]);
        });
        return sendSuccess($d['cancelled']?'Class cancelled. Membership fees are unchanged.':'Class restored.');
    }
    public function attendance(Request $r,int $id,string $date) {
        $d=$r->validate(['member_id'=>'required|integer','status'=>'required|in:present,absent,excused,cancelled','note'=>'nullable|string|max:500']);
        return DB::transaction(function() use($r,$id,$date,$d) {
            [$c]=$this->occurrence($r,$id,$date);
            // Serialize attendance with occurrence creation and cancellation on the schedule row.
            $c=ProviderMemberClass::whereKey($id)->lockForUpdate()->firstOrFail();
            $day=DB::table('provider_member_class_dates')->where('class_id',$id)->where('held_on',$date)->first();
            abort_if($this->stopped($c,$date) || $day?->cancelled,422,'This class is cancelled. Restore it before recording attendance.');
            abort_if($d['status']!=='cancelled' && $date>now($c->program?->venue?->timezone_override ?: config('app.timezone'))->toDateString(),422,'Attendance can be recorded on or after the class date.');
            $m=$this->rosterQuery($c,$date)->lockForUpdate()->findOrFail($d['member_id']);
            abort_if($m->status!=='active' && $d['status']==='present',422,'Resume the membership before marking the member present.');
            $dayId=$day?->id ?? DB::table('provider_member_class_dates')->insertGetId(['class_id'=>$id,'held_on'=>$date,'created_at'=>now(),'updated_at'=>now()]);
            $label = mb_substr('Class #'.$id.' '.$c->name,0,100);
            $existing = $m->attendance()->where('class_date_id',$dayId)->first()
                ?? $m->attendance()->whereNull('class_date_id')->where('attended_on',$date)->where('session',$label)->first();
            if ($d['status']==='present' && $existing?->status !== 'present') $m->checkSessionLimit(['class_date_id'=>$dayId]);
            $a = $existing ?? $m->attendance()->make();
            $a->fill(['class_date_id'=>$dayId,'attended_on'=>$date,'session'=>$label,'status'=>$d['status'],'note'=>$d['note']??null,'recorded_by'=>$r->user()->id])->save();
            DB::table('provider_member_activity')->insert(['member_id'=>$m->id,'actor_id'=>$r->user()->id,'action'=>'Class attendance recorded','details'=>json_encode(['class_id'=>$id,'date'=>$date]+$d),'created_at'=>now()]);
            return sendSuccess('Class attendance saved',['attendance'=>$a]);
        });
    }
}
