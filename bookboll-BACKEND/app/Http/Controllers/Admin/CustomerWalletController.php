<?php
namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\{CustomerBookingCredit as Credit,User};
use App\Services\{CustomerBookingCredit,FinancialHandoverAccounting};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CustomerWalletController extends Controller
{
    public function reconciliation(Request $request, int $id, \App\Services\RefundReconciliation $service)
    {
        return sendSuccess('Payment reconciliation', $service->inspect($request->user(), $id, $request->isMethod('post')));
    }

    public function pool(Request $request, \App\Services\CustomerCreditPoolReport $report)
    {
        abort_unless(\App\Support\CustomerWalletScope::canViewPool($request->user()), 403);
        $filters = $request->validate([
            'movement'=>'nullable|in:credit,issued,host,reserved,released,spent,returned,bank',
            'search'=>'nullable|string|max:100', 'page'=>'nullable|integer|min:1',
            'from'=>'nullable|date_format:Y-m-d',
            'to'=>'nullable|date_format:Y-m-d'.($request->filled('from')?'|after_or_equal:from':''),
        ]);
        return sendSuccess('Credit pool', $report->show($filters, $request->user()));
    }

    public function index(Request $r,CustomerBookingCredit $service)
    {
        $d=$r->validate(['search'=>'nullable|string|max:100','sort'=>'nullable|in:name,available,pending,refunds','direction'=>'nullable|in:asc,desc','page'=>'nullable|integer|min:1','currency'=>'nullable|regex:/^[A-Z]{3}$/']);
        $q=User::whereIn('id',\App\Support\CustomerWalletScope::apply(Credit::query(),request()->user())->select('user_id'))->select(['id','name','email']);
        $search = trim($d['search'] ?? '');
        if ($search !== '') {
            $like = \App\Support\WalletSearch::like($search);
            $paymentId = \App\Support\WalletSearch::paymentId($search);
            $creditId = \App\Support\WalletSearch::creditId($search);
            $sources = \App\Support\CustomerWalletScope::apply(Credit::query(), $r->user())
                ->where(function ($sources) use ($like, $paymentId, $creditId) {
                    $sources->whereHas('payment', fn($payment) => $payment->where('payment_id', 'like', $like));
                    if ($paymentId) $sources->orWhere('payment_id', $paymentId);
                    if ($creditId) $sources->orWhere('id', $creditId);
                });
            $q->where(fn($user) => $user->where('name', 'like', $like)->orWhere('email', 'like', $like)
                ->orWhereIn('id', $sources->select('user_id')));
        }
        $rows=$q->get()->map(function($u)use($service){$s=$service->statement($u,request()->user());return ['id'=>$u->id,'name'=>$u->name,'email'=>$u->email]+$s['backing']+['balances'=>$s['balances'],'receipt_count'=>count($s['entries'])];});
        $sort=['name'=>'name','available'=>'available_minor','pending'=>'pending_minor','refunds'=>'refund_pending_minor'][$d['sort']??'name'];
        // Sum the same statement balances customers see, before pagination. Never combine currencies.
        $keys=['available_minor','pending_minor','reserved_minor','refund_pending_minor','debt_minor'];
        $byCurrency=$rows->pluck('balances')->collapse()->groupBy('currency')->sortKeys()
            ->map(function($balances,$code)use($keys){
                $total=['currency'=>$code];
                foreach($keys as $key) $total[$key]=(int)$balances->sum($key);
                return $total;
            });
        $variance = null;
        $canViewPool = \App\Support\CustomerWalletScope::canViewPool($r->user());
        if ($search === '' && $canViewPool) {
            $ledger = $rows->sum(fn($row) => $row['available_minor'] + $row['pending_minor']
                + $row['reserved_minor'] + $row['refund_pending_minor']);
            $variance = $service->protectedPool()['protected_minor'] - $ledger;
        }
        $currency=$d['currency']??null;
        if($currency) $rows=$rows->filter(fn($row)=>in_array($currency,array_column($row['balances'],'currency'),true));
        $sortCurrency=$currency?:($byCurrency->count()===1?$byCurrency->keys()->first():null);
        $value=$sort==='name'||!$sortCurrency ? 'name' : fn($row)=>collect($row['balances'])->firstWhere('currency',$sortCurrency)[$sort];
        $rows=$rows->sortBy($value,SORT_REGULAR,($d['direction']??'asc')==='desc');
        $totals=[];foreach($keys as $key)$totals[$key]=(int)$rows->sum($key);
        return sendSuccess('Customer wallets',['can_view_pool'=>$canViewPool,'pool_difference_minor'=>$variance,'currency'=>'AUD','totals'=>$totals,'currency_totals'=>$byCurrency->values(),'total'=>$rows->count(),'page'=>(int)($d['page']??1),'per_page'=>25,'data'=>$rows->forPage((int)($d['page']??1),25)->values()]);
    }
    public function show(int $id,CustomerBookingCredit $service)
    {
        $u=User::whereIn('id',\App\Support\CustomerWalletScope::apply(Credit::query(),request()->user())->select('user_id'))->findOrFail($id,['id','name','email']);
        $statement=$service->statement($u,request()->user());
        $sources=\App\Support\CustomerWalletScope::apply(Credit::with('payment.paymentRefund')->where('user_id',$u->id),request()->user())->get()->keyBy('id');
        foreach($statement['entries'] as &$entry) {
            $source=$sources->get($entry['id']);
            $meta=$source?->metadata??[];
            $entry['bank_refund_eligible']=$source && $entry['state']==='available' && $entry['remaining_minor']>0
                && $entry['remaining_backing_aud_minor']>0 && \App\Services\CustomerCreditBankRefunds::eligibleSource($source);
            if ($source?->payment && $source->source_type==='refund_credit') {
                $entry['reward_sale']=\App\Services\RewardSettlement::forPayment($source->payment);
            }
            $entry['payment_type']=$source?->payment?->source_type;
            $entry['card_eligible_minor'] = $entry['bank_refund_eligible'] ? $entry['remaining_minor'] : 0;
            if ($source?->payment?->charge_id && \App\Services\RefundReconciliation::allowed(request()->user())) {
                $entry['reconciliation_payment_id']=$source->payment_id;
            }
            if ($entry['bank_refund_eligible']) $entry['refund_fee_payer']=$source->payment->paymentRefund->feePayer();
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
