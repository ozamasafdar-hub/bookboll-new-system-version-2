<?php

namespace App\Services;

use App\Models\BusinessWallet;
use App\Models\BusinessWalletDebt;
use App\Models\BusinessWalletPayout;
use Carbon\CarbonImmutable;

/** Settlement-currency projections only. Never use a display quote to settle a payout. */
class ProviderWalletReport
{
    private function label(string $type): string
    {
        return match ($type) {
            'online_payment' => 'Customer payments',
            'platform_fee' => 'Bookboll fees',
            'processing_fee' => 'Processing fees',
            'booking_credit_payment' => 'Customer credit sales after fees',
            'booking_credit_return' => 'Customer credit returned',
            'credit_refund_advance' => 'Covered by Bookboll',
            'advance_repayment' => 'Advance owed to Bookboll',
            'offline_fee' => 'Offline sale fees',
            'fee_reversal' => 'Fees returned',
            'retained_fee' => 'Fees kept on cancellation',
            'payout' => 'Bank transfers',
            'payout_return' => 'Bank transfers returned',
            default => ucfirst(str_replace('_',' ',$type)),
        };
    }

    public function overview(BusinessWallet $w, array $balances): array
    {
        $lines = $w->entries()->releasedBy(now())->selectRaw('type, SUM(amount_minor) AS total')
            ->groupBy('type')->orderBy('type')->get()
            ->mapWithKeys(fn ($row) => [$this->label($row->type)=>(int)$row->total])->all();
        $lines['Reserved for payouts'] = -$balances['awaiting_payout_minor'];
        $lines['Other balance changes'] = $balances['available_minor'] - array_sum($lines);

        $debts = BusinessWalletDebt::where('business_id',$w->business_id)
            ->whereIn('wallet_entry_id',$w->entries()->select('id'))->whereNull('voided_at')
            ->latest('id')->get()->map(function ($debt) {
                $total = (int)($debt->conversion['amount_minor'] ?? 0);
                $paid = min($total,max(0,(int)($debt->conversion['collected_minor'] ?? 0)));
                return ['entry'=>$debt->wallet_entry_id,'label'=>$debt->type==='credit_refund_advance'?'Refund covered by Bookboll':$this->label($debt->type),
                    'date'=>$debt->created_at,'total'=>$total,'recovered'=>$paid,'remaining'=>$total-$paid];
            })->sortByDesc(fn ($row)=>$row['remaining']>0)->values();

        $samples = $w->entries()->where('type','online_payment')->latest('id')->limit(100)->get(['id','payment_id','created_at','metadata']);
        $quotes = app(WalletDisplayConversion::class)->forEntries($samples);
        $rates = [];
        foreach ($samples as $sample) {
            $quote = $quotes[$sample->id] ?? null;
            if ($quote && $quote['currency']!==$w->currency) {
                $rates[$quote['currency']] ??= $quote + ['date'=>$sample->created_at];
            }
        }
        return ['lines'=>array_filter($lines),'debts'=>$debts,'rates'=>array_values($rates)];
    }

    private function rows($query, BusinessWallet $w): array
    {
        return $query->orderBy('id')->get(['id','type','amount_minor','created_at'])->map(fn ($e)=>[
            'entry'=>$e->id, 'date'=>$e->created_at->timezone($w->timezone)->format('Y-m-d H:i'),
            'label'=>$this->label($e->type), 'amount'=>$e->amount_minor,
        ])->all();
    }

    private function statement(string $title, array $rows, array $extra = [], bool $estimated = false): array
    {
        $lines = [];
        foreach ($rows as $row) {
            $label = $row['label'];
            $lines[$label] = ($lines[$label] ?? 0) + $row['amount'];
        }
        $lines = array_filter($lines + $extra);
        return compact('title','rows','lines','estimated') + ['total'=>array_sum($lines),'adjustments'=>array_filter($extra)];
    }

    public function month(BusinessWallet $w, string $month): array
    {
        $start = CarbonImmutable::parse($month.'-01',$w->timezone);
        $zone = config('app.timezone');
        $query = $w->entries()->where('created_at','>=',$start->setTimezone($zone))
            ->where('created_at','<',$start->addMonth()->setTimezone($zone));
        return $this->statement('Wallet activity · '.$month, $this->rows($query,$w));
    }

    // A payout is a balance calculation. Include prior carry, individual movements
    // newly eligible in this cycle and late bank movements under the same cutoff rules.
    public function snapshot(BusinessWallet $w, CarbonImmutable $cutoff, int $amount, ?BusinessWalletPayout $legacy = null, ?string $periodStart = null): array
    {
        $local = $cutoff->setTimezone($w->timezone);
        $zone = config('app.timezone');
        $eligible = $w->entries()->where(fn ($q) => $q->releasedBy($cutoff)
            ->orWhere(fn ($p)=>$p->whereIn('type',['payout','payout_return'])->where('available_at','>',$cutoff->setTimezone($zone))));
        if ($legacy) $eligible->where('created_at','<=',$legacy->created_at);
        $start = $periodStart ? CarbonImmutable::parse($periodStart,$w->timezone) : $local->startOfMonth();
        $prior = (clone $eligible)->releasedBy($start->subSecond());
        $carry = (int)(clone $prior)->sum('amount_minor');
        $rows = $this->rows($eligible->whereNotIn('id',$prior->select('id')), $w);
        $reserved = $legacy ? 0 : (int)$w->payouts()->where('status','pending')->sum('amount_minor');
        return $this->statement('Payout calculation · '.$start->day.'–'.$local->format('j M Y'),$rows,[
            'Earlier cleared balance'=>$carry,
            'Other pending payouts'=>-$reserved,
            $legacy?'Unitemized difference':'Adjustment to available balance at request'=>$amount-$carry-array_sum(array_column($rows,'amount'))+$reserved,
        ], (bool)$legacy);
    }

    public function payout(BusinessWallet $w, BusinessWalletPayout $p): array
    {
        $report = $p->statement_snapshot ?? $this->snapshot($w,
            $p->period_end ? CarbonImmutable::parse($p->period_end,$w->timezone)->endOfDay()
                : CarbonImmutable::parse($p->cycle.'-01',$w->timezone)->endOfMonth(),$p->amount_minor,$p,$p->period_start);
        $report['title'] .= ' · #'.$p->id.' · '.ucfirst($p->status);
        return $report;
    }
}
