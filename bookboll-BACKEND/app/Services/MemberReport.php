<?php

namespace App\Services;

use App\Http\Controllers\ProviderMemberController;
use App\Models\{ProviderMember, ProviderMemberPayment, ProviderMemberPlan};
use App\Support\MembershipFinancialAccess as Finance;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use App\Models\MembershipCollection;
use App\Support\Money;

final class MemberReport extends ReportAccess
{
    public const DEFAULTS = ['member','name','membership','plan','venue','status','start','expiry','paid','balance','currency','reference','period','method','amount','paid_on'];
    public const NUMBERS = ['allowance','used','remaining','paid','balance','fee','amount','reversed','discount'];

    public function groups(): array
    {
        $groups = ['Membership'=>['member'=>'Member ID','membership_id'=>'Membership ID','membership'=>'Membership',
            'plan'=>'Plan','plan_id'=>'Plan ID','venue'=>'Venue','status'=>'Member status']];
        if ($this->contacts()) $groups['Customer'] = ['name'=>'Member name','email'=>'Email','phone'=>'Phone'];
        if ($this->layout==='collections') {
            $groups['Collections'] = ['reference'=>'Receipt reference','external'=>'Payment reference','period'=>'Period start',
                'charge'=>'Charge ID','paid_on'=>'Payment date','method'=>'Collection method','currency'=>'Currency',
                'amount'=>'Amount collected','reversed'=>'Amount reversed','created'=>'Payment created (UTC)'];
            return $groups;
        }
        $groups['Dates and attendance'] = ['start'=>'Start date','expiry'=>'Expiry date','paused'=>'Paused',
            'interval'=>'Billing interval','renewal'=>'Automatic renewal','allowance'=>'Session allowance',
            'used'=>'Sessions used','remaining'=>'Sessions remaining','creator'=>'Created by (user ID)','created'=>'Enrolled (UTC)'];
        if ($this->financial()) $groups['Billing'] = ['currency'=>'Currency','fee'=>'Agreed fee','paid'=>'Amount paid',
            'balance'=>'Outstanding balance','due'=>'Next due date','discount'=>'Recorded discount',
            'methods'=>'Collection methods','references'=>'Receipt references','external'=>'Payment references'];
        return $groups;
    }

    public function query(array $filters,array $selected=[],array $wanted=[])
    {
        $request = $this->request(Arr::only($filters,['search','program_id','status','payment_status']));
        $q = app(ProviderMemberController::class)->registerQuery($request)->withoutEagerLoads()
            ->when($selected,fn($q)=>$q->whereKey($selected));
        $allowed = Finance::collectionQuery(auth()->user())->select('id');
        if ($this->layout==='collections') {
            return ProviderMemberPayment::whereNull('voided_at')->whereIn('member_id',$q->select('id')->whereIn('id',$allowed))
                ->latest('id')->pluck('member_id','id');
        }
        return $q->select('id','program_id','updated_at')->selectRaw('id IN ('.$allowed->toSql().') as owner_access',$allowed->getBindings())
            ->latest('id')->toBase()->get()->keyBy('id');
    }

    public function rows($query,array $ids,array $columns): array
    {
        abort_if(count($query->only($ids))!==count($ids),409);
        $detail = $this->layout==='collections';
        $members = $detail ? $query->only($ids)->unique()->values()->all() : $ids;
        $records = Finance::readQuery(auth()->user())->whereKey($members)->with(['program.venue','trialEnrollment'])
            ->withCount(['attendance as present_visits'=>fn($q)=>$q->where('status','present')])->get()->keyBy('id');
        $plans = ProviderMemberPlan::whereIn('id',$records->pluck('plan_id')->filter())->pluck('name','id');
        $money = $this->financial() && ($detail || array_intersect($columns,array_keys($this->groups()['Billing'])));
        $owners = $money ? Finance::collectionQuery(auth()->user())->whereKey($members)->with(['charges',
            'payments'=>fn($q)=>$q->whereNull('voided_at')->when($detail,fn($q)=>$q->whereKey($ids))->orderBy('id')
        ])->get()->keyBy('id') : collect();
        $discounts = collect();
        if ($money && in_array('discount',$columns)) {
            $orders = MembershipCollection::whereIn('member_id',$owners->keys())->where('status','paid')->get();
            $rewards = DB::table('provider_reward_sales')->where('kind','memberships')
                ->whereIn('source_id',$orders->pluck('id'))->pluck('discount_minor','source_id');
            $discounts = $orders->groupBy('member_id')->map(fn($group)=>$group->sum(fn($order)=>
                ($order->terms['sale_quote']['promotion_snapshot']['discount_minor'] ?? 0)+($rewards[$order->id] ?? 0)));
        }
        $rows = [];
        foreach ($ids as $id) {
            $m = $records->get($detail ? $query[$id] : $id);
            abort_unless($m,409);
            $owner = $owners->get($m->id);
            $limit = $m->access_terms['session_count'] ?? null;
            $row = ['member'=>$m->id,'membership_id'=>$m->program_id,'membership'=>$m->program?->name,
                'plan'=>$plans[$m->plan_id] ?? null,'plan_id'=>$m->plan_id,'venue'=>$m->program?->venue?->name,
                'status'=>$m->effectiveStatus($m->trialEnrollment?->terms['sale_quote']['timezone'] ?? null),
                'name'=>$m->name,'phone'=>$m->phone,'email'=>$m->email,'start'=>$m->starts_on,'expiry'=>$m->ends_on,
                'paused'=>$m->status==='paused' ? 'Yes':'No','interval'=>$m->billing_interval,
                'renewal'=>$m->automatic_contract_id ? 'Yes':'No','allowance'=>$limit,'used'=>$m->presentVisits(),
                'remaining'=>$limit ? max(0,$limit-$m->presentVisits()) : null,'creator'=>$m->created_by];
            if ($owner) {
                $payments = $owner->payments;
                $row['currency'] = $owner->currency;
                $reference = fn($p)=>'MR-'.str_pad($p->id,6,'0',STR_PAD_LEFT);
                if ($detail) {
                    $p = $payments->find($id);
                    abort_unless($p,409);
                    $row += ['reference'=>$reference($p),'external'=>$p->reference,'charge'=>$p->charge_id,
                        'period'=>$owner->charges->find($p->charge_id)?->period_start,'paid_on'=>$p->paid_on,
                        'amount'=>$p->amount,'reversed'=>$p->reversed_amount,'method'=>$p->method,
                        'created'=>$p->created_at?->utc()->toDateTimeString()];
                } else {
                    $paid = round($payments->sum('amount')-$payments->sum('reversed_amount'),2);
                    $row += ['fee'=>$owner->agreed_fee,'paid'=>$paid,'balance'=>round($owner->charges->sum('amount')-$paid,2),
                        'due'=>$owner->status==='active' && (!$owner->ends_on || $owner->next_due_on<=$owner->ends_on) ? $owner->next_due_on:null,
                        'discount'=>isset($discounts[$m->id]) ? Money::toMajor($discounts[$m->id],$owner->currency) : null,
                        'references'=>$payments->map($reference)->implode(' | '),
                        'external'=>$payments->pluck('reference')->filter()->unique()->implode(' | '),
                        'methods'=>$payments->pluck('method')->unique()->implode(' | ')];
                }
            } elseif ($detail) abort(409);
            $row['created'] ??= $m->created_at?->utc()->toDateTimeString();
            $rows[] = $this->project($row,$columns);
        }
        return $rows;
    }
}
