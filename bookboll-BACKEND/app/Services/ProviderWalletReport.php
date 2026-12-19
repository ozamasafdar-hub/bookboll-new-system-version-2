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
            'offline_fee' => 'Historical adjustment',
            'stripe_fx_adjustment' => 'Payment gateway exchange adjustment',
            'retained_fee' => 'Fees kept on refunds',
            'fee_reversal' => 'Bookboll fee credit',
            'payout' => 'Bank transfers',
            'payout_return' => 'Bank transfers returned',
            default => ucfirst(str_replace('_',' ',$type)),
        };
    }

    // Display only. Never calculate a payout from these groups. Frozen payout snapshots
    // can still contain the older labels, and must reconcile without rewriting history.
    private function summary(array $lines, $query = null): array
    {
        $groups = [
            'Total paid by customers'=>0, 'Refunds and reversals'=>0, 'Bookboll fees'=>0,
            'Payment processing'=>0, 'Fees kept on refunds'=>0, 'Dispute charges'=>0,
            'Payment gateway exchange adjustment'=>0, 'Credit sales after fees'=>0,
            'Bookboll advances and repayments'=>0, 'Bank transfers'=>0,
            'Reserved for payouts'=>0, 'Other adjustments'=>0,
        ];
        foreach ($lines as $label=>$amount) {
            $group = match ($label) {
                'Customer payments'=>'Total paid by customers',
                'Refund','Refund failed','Processor reversal','Processor recovery','Customer credit returned'=>'Refunds and reversals',
                'Bookboll fees','Fees returned','Bookboll fee credit'=>'Bookboll fees',
                'Processing fees'=>'Payment processing',
                'Fees kept on cancellation','Fees kept on refunds'=>'Fees kept on refunds',
                'Dispute fee'=>'Dispute charges',
                'Stripe fx adjustment','Payment gateway exchange adjustment'=>'Payment gateway exchange adjustment',
                'Customer credit sales after fees'=>'Credit sales after fees',
                'Covered by Bookboll','Advance owed to Bookboll'=>'Bookboll advances and repayments',
                'Bank transfers','Bank transfers returned'=>'Bank transfers',
                'Reserved for payouts','Other pending payouts'=>'Reserved for payouts',
                'Earlier cleared balance'=>'Earlier cleared balance',
                'Opening'=>'Opening balance',
                default=>'Other adjustments',
            };
            $groups[$group] = ($groups[$group] ?? 0) + $amount;
        }

        if ($query) {
            // Credit entries are posted net. Only split a verified original allocation.
            $credits = (clone $query)->whereIn('type',['booking_credit_payment','booking_credit_return'])
                ->get(['amount_minor','type','metadata']);
            $uses = $credits->isEmpty() ? collect() : \App\Models\CustomerBookingCreditUse::whereIn('id',
                $credits->pluck('metadata.credit_use_id')->filter()->unique()
            )->get(['id','payment_id','settlement_minor','settlement_fee_minor'])->keyBy('id');
            foreach ($credits as $entry) {
                $use = $uses->get($entry->metadata['credit_use_id'] ?? null);
                if (!$use || $use->payment_id != ($entry->metadata['credit_payment_id'] ?? null)
                    || $use->settlement_minor - $use->settlement_fee_minor !== abs($entry->amount_minor)) continue;
                if ($entry->type === 'booking_credit_payment' && $entry->amount_minor > 0) {
                    $groups['Credit sales after fees'] -= $entry->amount_minor;
                    $groups['Total paid by customers'] += $use->settlement_minor;
                    $groups['Bookboll fees'] -= $use->settlement_fee_minor;
                } elseif ($entry->type === 'booking_credit_return' && $entry->amount_minor < 0) {
                    $groups['Refunds and reversals'] -= $use->settlement_fee_minor;
                    $groups['Bookboll fees'] += $use->settlement_fee_minor;
                }
            }

            // A custom partial refund posts one provider debit, including any fee changes.
            $partial = (clone $query)->where('type','refund')->where('event_key','like','partial-refund:%')
                ->get(['payment_id','amount_minor','metadata']);
            $refunds = $partial->isEmpty() ? collect() : \App\Models\PaymentRefund::whereIn('id',
                $partial->pluck('metadata.refund_id')->filter()
            )->get(['id','credit_context'])->keyBy('id');
            foreach ($partial as $entry) {
                $refund = $refunds->get($entry->metadata['refund_id'] ?? null);
                $row = $refund->credit_context['rows'][0] ?? null;
                if (!$row || $row['payment_id'] != $entry->payment_id || $row['provider_debit_minor'] !== -$entry->amount_minor) continue;
                $fee = (int)$row['platform_fee_minor'];
                $kept = $refund->retainsBookbollFee() ? $fee : 0;
                $groups['Refunds and reversals'] += $row['provider_debit_minor'] - $row['aud_minor'];
                $groups['Bookboll fees'] += $fee;
                $groups['Fees kept on refunds'] -= $kept;
                $groups['Payment processing'] += $row['aud_minor'] - $row['provider_debit_minor'] - $fee + $kept;
            }
        }
        return array_filter($groups);
    }

    public function overview(BusinessWallet $w, array $balances): array
    {
        $released = $w->entries()->releasedBy(now());
        $lines = (clone $released)->selectRaw('type, SUM(amount_minor) AS total')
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
        return ['lines'=>array_filter($lines),'summary'=>$this->summary($lines,$released),'debts'=>$debts,'rates'=>array_values($rates),'next'=>PayoutNotifications::schedule($w,$balances)];
    }

    private function rows($query, BusinessWallet $w): array
    {
        return $query->orderBy('id')->get(['id','type','amount_minor','created_at','booking_id','payment_id','payout_id'])->map(fn ($e)=>[
            'reference'=>implode(' · ',array_filter([
                $e->payment_id ? 'Payment #'.$e->payment_id : '',
                $e->booking_id ? 'Booking #'.$e->booking_id : '',
                $e->payout_id ? 'Payout #'.$e->payout_id : '',
            ])),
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
        $report = $this->statement('Wallet activity · '.$month, $this->rows(clone $query,$w));
        $report['monthly'] = true;
        $report['summary'] = $this->summary($report['lines'],$query);
        return $report;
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
        abort_unless((int)$p->wallet_id===(int)$w->id,404);
        $report = $p->statement_snapshot ?? $this->snapshot($w,
            $p->period_end ? CarbonImmutable::parse($p->period_end,$w->timezone)->endOfDay()
                : CarbonImmutable::parse($p->cycle.'-01',$w->timezone)->endOfMonth(),$p->amount_minor,$p,$p->period_start);
        $sum = array_sum(array_column($report['rows'],'amount')) + array_sum($report['adjustments'] ?? []);
        abort_unless($sum===$p->amount_minor && $report['total']===$sum && array_sum($report['lines'])===$sum,
            409,'Payout totals need review. Please contact Bookboll.');
        $report['summary'] = $this->summary($report['lines']);
        $t = $p->wiseTransfer;
        $report['transfer'] = $t?->submitted_at ? ['reference'=>$t->external_id,'fee'=>$t->fee_minor,'target'=>$t->target_minor,
            'status'=>$t->status,'returned'=>(int)$w->entries()->where('payout_id',$p->id)->where('type','payout_return')->sum('amount_minor')] : null;
        $status = $t?->submitted_at ? match ($t->status) {
            'sent'=>'Sent by Wise', 'processing'=>'Processing', 'awaiting_funding'=>'Awaiting funding',
            'return_pending'=>'Checking return', 'cancellation_pending'=>'Cancellation requested',
            'cancelled'=>'Cancelled', 'returned'=>'Returned', default=>'Under review',
        } : ucfirst($p->status);
        $report['title'] = 'Payout #'.$p->id.' · '.$p->period_label.' · '.$status;
        return $report;
    }

    public function pdf(BusinessWallet $w, BusinessWalletPayout $p, bool $detailed=false)
    {
        return \Barryvdh\DomPDF\Facade\Pdf::loadView('pdfs.provider-wallet',$this->payout($w,$p) + [
            'currency'=>$w->currency,'timezone'=>$w->timezone,'wallet'=>$w->id,'detailed'=>$detailed,
        ]);
    }
}
