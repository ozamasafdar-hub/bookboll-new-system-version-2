<?php

namespace App\Http\Controllers;

use App\Services\{DeliveryOperations as Ops,NotificationOutbox};
use App\Support\AccountAdministration;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class DeliveryOperationsController extends Controller
{
    public function history(Request $r)
    {
        $f=$r->validate(['category'=>['sometimes',Rule::in(array_keys(Ops::LABELS))],
            'filter'=>'sometimes|in:attention,waiting,accepted,delivered,bounced,failed,uncertain,preview,suppressed',
            'q'=>'sometimes|nullable|string|max:80','before'=>'sometimes|integer|min:1']);
        $scope=Ops::scope($r->user());
        $attention=(clone $scope)->whereIn('state',Ops::ATTENTION)->count();
        if (isset($f['category'])) $scope->whereIn('event',Ops::events([$f['category']]));
        if (isset($f['filter'])) $scope->whereIn('state',match($f['filter']) {
            'attention'=>Ops::ATTENTION,'waiting'=>['pending','checking','sending','retry'],default=>[$f['filter']],
        });
        if ($search=trim($f['q']??'')) {
            if (preg_match('/^(.*?)[ #]*(\d+)$/',$search,$match)) {
                $kind=strtolower(trim($match[1]));
                if ($kind==='delivery') $scope->where('id',$match[2]);
                else {
                    $scope->where('source_id',$match[2]);
                    if ($kind!=='') $scope->where('source',str_replace(' ','_',$kind));
                }
            } else {
                $events=array_filter(Ops::titles(),fn($title)=>mb_stripos($title,$search)!==false);
                $scope->whereIn('event',array_keys($events));
            }
        }
        if (isset($f['before'])) $scope->where('id','<',$f['before']);
        $page=$scope->orderByDesc('id')->limit(31)->get();
        $rows=Ops::rows($page->take(30),$r->user());
        return sendSuccess('Delivery history',compact('rows','attention')+[
            'more'=>$page->count()>30,'categories'=>Ops::LABELS,'export'=>Ops::operator($r->user())]);
    }

    public function action(Request $r,int $id)
    {
        abort_unless(Ops::operator($r->user()),403);
        $data=$r->validate(['action'=>'required|in:retry,delivered,bounced','confirmed'=>'required|accepted',
            'version'=>'required|string|size:64','reference'=>['required_unless:action,retry','nullable','string','regex:/^[A-Za-z0-9_.:-]{6,96}$/D']]);
        return DB::transaction(function() use($r,$id,$data) {
            $row=Ops::scope($r->user())->where('id',$id)->lockForUpdate()->first();
            abort_unless($row,404);
            $action=$data['action'];
            abort_unless(hash_equals(Ops::stamp($row),$data['version']) && in_array($action,Ops::actions($row),true),
                409,'Delivery changed or action unavailable. Refresh and check the status.');
            $change=['updated_at'=>now()];
            $audit=['previous'=>$row->state,'attempts'=>$row->attempts,'action'=>$action];
            if ($action==='retry') {
                abort_if(in_array(Ops::category($row->event),Ops::paused(),true),409,'This category is paused.');
                $change+=['state'=>'retry','reason'=>'operator_retry','attempts'=>0,'recoveries'=>$row->recoveries+1,
                    'lease'=>null,'lease_until'=>null,'due_at'=>now()->timestamp];
            } else {
                $change+=['state'=>$action,'reason'=>'sender_verified'];
                $audit['sender_reference_hash']=hash('sha256',$data['reference']);
            }
            DB::table(NotificationOutbox::TABLE)->where('id',$id)->update($change);
            AccountAdministration::audit($r,'notification.'.$action,'notification_delivery',$id,$audit);
            return sendSuccess($action==='retry'?'Retry queued. Eligibility will be checked again.':'Sender outcome recorded.');
        });
    }

    public function dashboard(Request $r)
    {
        abort_unless(Ops::operator($r->user()),403);
        $controls=DB::table('notification_controls')->orderBy('category')->get()->map(fn($row)=>[
            'category'=>$row->category,'label'=>Ops::LABELS[$row->category],'paused'=>(bool)$row->paused,'version'=>$row->version]);
        return sendSuccess('Operations',['controls'=>$controls,'issues'=>Ops::issues($r->user())]);
    }

    public function change(Request $r)
    {
        abort_unless(Ops::operator($r->user()),403);
        $data=$r->validate(['category'=>['required',Rule::in(array_keys(Ops::LABELS))],
            'paused'=>'required|boolean','version'=>'required|integer','confirmed'=>'required|accepted']);
        return DB::transaction(function() use($data,$r) {
            $changed=DB::table('notification_controls')->where('category',$data['category'])
                ->where('version',$data['version'])->where('paused','!=',$data['paused'])
                ->update(['paused'=>$data['paused'],'version'=>$data['version']+1,'updated_at'=>now()]);
            abort_unless($changed===1,409,'Settings changed. Refresh before continuing.');
            AccountAdministration::audit($r,'notification.rollout','notification_controls',0,$data);
            return sendSuccess($data['paused']?'Delivery paused.':'Delivery resumed.');
        });
    }
}
