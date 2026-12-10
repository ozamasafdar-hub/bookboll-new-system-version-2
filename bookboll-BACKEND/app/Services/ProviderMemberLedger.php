<?php
namespace App\Services;
use App\Models\ProviderMember;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Offline amounts owed to the provider. Never creates a platform receipt or Stripe request. */
class ProviderMemberLedger {
    public function today(ProviderMember $m): string {
        return now($m->access_terms['timezone'] ?? ($m->program?->venue?->timezone_override ?: config('app.timezone')))->toDateString();
    }
    public function next(string $start, string $anchor, string $interval): ?string {
        $date=CarbonImmutable::parse($start); $base=CarbonImmutable::parse($anchor);
        return match($interval) {
            'weekly'=>$date->addWeek()->toDateString(),
            'monthly'=>$date->startOfMonth()->addMonth()->day(min($base->day,$date->startOfMonth()->addMonth()->daysInMonth))->toDateString(),
            'yearly'=>$date->addYear()->month($base->month)->day(min($base->day,$date->addYear()->month($base->month)->daysInMonth))->toDateString(),
            default=>null,
        };
    }
    private function periodAmount(ProviderMember $member, int $periodsIssued)
    {
        $terms = $member->offline_listing_terms;
        return !empty($terms['offer_cycles']) && $periodsIssued >= $terms['offer_cycles']
            ? $terms['regular_amount'] : $member->agreed_fee;
    }

    public function sync(ProviderMember $member): ProviderMember {
        // Stripe invoices create the periods for automatic contracts, including trial and discounted periods.
        if ($member->automatic_contract_id) return $member->fresh();
        return DB::transaction(function() use($member) {
            $m=ProviderMember::whereKey($member->id)->lockForUpdate()->firstOrFail();
            $dates = $m->package_terms['installment_dates'] ?? null;
            if (!$m->billing_initialized) {
                $m->billing_anchor=$dates[0] ?? $m->starts_on; $m->next_due_on=$m->billing_anchor;
                // Existing one-off records and receipts keep their exact agreed value.
                if ($m->billing_interval==='once') {
                    $due = \App\Support\PrepaidMembershipAccess::fixed($m->access_terms ?? []) ? ($m->package_terms['first_charge_on'] ?? $m->starts_on) : $m->starts_on;
                    $charge=$m->charges()->firstOrCreate(['period_start'=>$m->starts_on],['period_end'=>$m->ends_on,'due_on'=>$due,'amount'=>$m->agreed_fee,'currency'=>$m->currency]);
                    $m->payments()->whereNull('charge_id')->update(['charge_id'=>$charge->id]); $m->next_due_on=null;
                }
                $m->billing_initialized=true;
            }
            $today=$this->today($m);
            $firstStaffPeriod = !$m->charges()->exists() && ($m->offline_listing_terms['collection_version'] ?? 0) >= 1;
            if ($m->status==='active' && (!$m->access_payment_pending || !$m->charges()->exists())) {
                $issued = !empty($m->offline_listing_terms['offer_cycles']) ? $m->charges()->count() : 0;
                while ($m->next_due_on && ($m->next_due_on<=$today || $m->access_payment_pending || $firstStaffPeriod) && (!$m->ends_on || $m->next_due_on<=$m->ends_on)) {
                    if ($dates) {
                        $index = array_search($m->next_due_on, $dates, true);
                        $next = $index === false ? null : ($dates[$index+1] ?? null);
                    } else {
                        $next=$this->next($m->next_due_on,$m->billing_anchor,$m->billing_interval);
                    }
                    $end=$next ? CarbonImmutable::parse($next)->subDay()->toDateString() : $m->ends_on;
                    if ($m->ends_on && $end) $end=min($end,$m->ends_on);
                    $m->charges()->firstOrCreate(['period_start'=>$m->next_due_on],['period_end'=>$end,'due_on'=>$m->next_due_on,'amount'=>$this->periodAmount($m, $issued++),'currency'=>$m->currency]);
                    $m->next_due_on=$next;
                    $firstStaffPeriod = false;
                    if ($m->access_payment_pending) break;
                }
            }
            $m->save(); $m->activateAfterInitialPayment(); return $m;
        });
    }
    public function summary(ProviderMember $m): array {
        $today=$this->today($m);
        $openLinks=\App\Models\MembershipCollection::where('member_id',$m->id)->where('status','open')
            ->whereNotNull('charge_id')->get(['charge_id', 'terms', 'amount_minor', 'currency'])->keyBy('charge_id');
        $charges=$m->charges()->withSum(['payments as received'=>fn($q)=>$q->whereNull('voided_at')],DB::raw('amount - reversed_amount'))->orderBy('period_start')->get()->map(function($c) use($today,$openLinks) {
            $balance=round((float)$c->amount-(float)$c->received,2);
            $link=$openLinks->get($c->id);
            return array_merge($c->toArray(),['online_link_open'=>(bool)$link,'online_link_fee_rate'=>$link ? ($link->terms['platform_fee']['rate'] ?? 10.0) : null,
                'online_link_amount'=>$link ? \App\Support\Money::toMajor($link->amount_minor,$link->currency) : null,
                'received'=>(float)$c->received,'balance'=>$balance,'status'=>$balance<=0?'paid':($c->due_on<$today?'overdue':($c->due_on===$today?'due':'upcoming'))]);
        });
        $next=$m->status==='active' && $m->next_due_on && (!$m->ends_on || $m->next_due_on<=$m->ends_on) ? $m->next_due_on : null;
        return ['charges'=>$charges,'total_due'=>round($charges->sum('amount'),2),'received'=>round($charges->sum('received'),2),'balance'=>round($charges->sum('balance'),2),
            'overdue'=>round($charges->where('status','overdue')->sum('balance'),2),'next_due_on'=>$next,'next_amount'=>$next ? $this->periodAmount($m,$charges->count()) : null];
    }

    /** The first payable instalment, after any partial collections by staff. */
    public function firstDue(array $summary): ?array {
        return $summary['charges']->first(fn (array $charge) => in_array($charge['status'], ['due', 'overdue'], true));
    }
}
