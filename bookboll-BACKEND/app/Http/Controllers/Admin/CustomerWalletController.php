<?php
namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\{CustomerBookingCredit as Credit,User};
use App\Services\{CustomerBookingCredit,FinancialHandoverAccounting};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CustomerWalletController extends Controller
{
    public function index(Request $r,CustomerBookingCredit $service)
    {
        $d=$r->validate(['search'=>'nullable|string|max:100','sort'=>'nullable|in:name,available,pending,refunds','direction'=>'nullable|in:asc,desc','page'=>'nullable|integer|min:1']);
        $q=User::whereIn('id',\App\Support\CustomerWalletScope::apply(Credit::query(),request()->user())->select('user_id'))->select(['id','name','email']);
        if($search=trim($d['search']??''))$q->where(fn($q)=>$q->where('name','like','%'.$search.'%')->orWhere('email','like','%'.$search.'%'));
        $rows=$q->get()->map(function($u)use($service){$s=$service->statement($u,request()->user());return ['id'=>$u->id,'name'=>$u->name,'email'=>$u->email]+$s['backing']+['balances'=>$s['balances'],'receipt_count'=>count($s['entries'])];});
        $sort=['name'=>'name','available'=>'available_minor','pending'=>'pending_minor','refunds'=>'refund_pending_minor'][$d['sort']??'name'];
        $rows=($d['direction']??'asc')==='desc'?$rows->sortByDesc($sort):$rows->sortBy($sort);
        $totals=[];foreach(['available_minor','pending_minor','reserved_minor','refund_pending_minor','debt_minor']as$key)$totals[$key]=(int)$rows->sum($key);
        return sendSuccess('Customer wallets',['currency'=>'AUD','totals'=>$totals,'total'=>$rows->count(),'page'=>(int)($d['page']??1),'per_page'=>25,'data'=>$rows->forPage((int)($d['page']??1),25)->values()]);
    }
    public function show(int $id,CustomerBookingCredit $service)
    {
        $u=User::whereIn('id',\App\Support\CustomerWalletScope::apply(Credit::query(),request()->user())->select('user_id'))->findOrFail($id,['id','name','email']);
        $statement=$service->statement($u,request()->user());
        $sources=\App\Support\CustomerWalletScope::apply(Credit::where('user_id',$u->id),request()->user())->get()->keyBy('id');
        foreach($statement['entries'] as &$entry) {
            $meta=$sources[$entry['id']]->metadata??[];
            if($entry['source_type']==='refund_credit')$entry['refund_consent']=['recorded_by'=>$meta['consented_by']??null,'recorded_at'=>$meta['consented_at']??null];
        }
        return sendSuccess('Customer wallet',['customer'=>$u]+$statement);
    }
    public function refresh(CustomerBookingCredit $service)
    {
        abort_unless(\App\Support\AccessScope::isGlobal(request()->user()),403,'Funding reconciliation requires global access.');
        \App\Support\CustomerWalletScope::apply(Credit::with('payment'),request()->user())->where('amount_minor',0)->eachById(fn($c)=>$c->payment?$service->syncPayment($c->payment):null);
        $service->reconcileReturns();
        return sendSuccess('Recorded funding evidence checked. No money was moved.');
    }
    public function bankRefund(Request $r,int $id,\App\Services\CustomerCreditBankRefunds $service)
    {
        $d=$r->validate(['amount_minor'=>'required|integer|min:1','request_key'=>'required|uuid','reason'=>'required|string|min:5|max:255']);
        return sendSuccess('Bank refund recorded',$service->issue($r->user(),$id,(int)$d['amount_minor'],'credit-bank:'.$d['request_key'],$d['reason'])->toArray());
    }
    public function bankRefundRefresh(Request $r,int $id,\App\Services\CustomerCreditBankRefunds $service)
    {
        return sendSuccess('Bank refund checked',$service->refresh($r->user(),$id)->toArray());
    }
    public function hold(Request $r,int $id)
    {
        abort_unless($r->user()->hasCapability(\App\Support\Capabilities::MANAGE_CREDIT_HOLDS),403);
        \App\Support\CustomerWalletScope::assertCredit($r->user(),Credit::findOrFail($id));
        $d=$r->validate(['hold'=>'required|boolean','reason'=>'required|string|min:5|max:255']);
        DB::transaction(function()use($r,$d,$id){
            app(FinancialHandoverAccounting::class)->lockPayoutOwner();
            $c=Credit::findOrFail($id);User::whereKey($c->user_id)->lockForUpdate()->firstOrFail();$c=Credit::whereKey($id)->lockForUpdate()->firstOrFail();
            $history=$c->metadata['review_history']??[];$history[]=['hold'=>$d['hold'],'reason'=>$d['reason'],'actor_id'=>$r->user()->id,'at'=>now()->toIso8601String()];
            $c->update(['blocked_at'=>$d['hold']?now():null,'blocked_by'=>$r->user()->id,'blocked_reason'=>$d['hold']?$d['reason']:null,'metadata'=>array_merge($c->metadata??[],['review_history'=>$history])]);
        });
        return sendSuccess($d['hold']?'Credit spending paused':'Credit review hold released');
    }
}
