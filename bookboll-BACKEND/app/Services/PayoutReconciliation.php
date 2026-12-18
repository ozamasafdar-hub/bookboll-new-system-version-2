<?php

namespace App\Services;

use App\Models\{BookbollTreasuryAccount, BookbollTreasuryEntry, CustomerCreditBankRefund, GameJoinRequest, Payment, PaymentRefund};
use App\Support\Money;

final class PayoutReconciliation
{
    /** Obligations that have not reached the protected credit ledger. Never
     * estimate backing using today's exchange rate or subtract the seller twice. */
    public function pendingRefunds(): array
    {
        $amount = 0;
        $unknown = 0;
        $pending = PaymentRefund::whereNotIn('status',['succeeded','failed','canceled','cancelled'])
            ->get(['id','currency','amount_minor','payment_ids']);
        $receipts = Payment::whereIn('id',$pending->flatMap(fn ($r) => $r->payment_ids ?? []))->get()->keyBy('id');
        foreach ($pending as $refund) {
            $ids = collect($refund->payment_ids)->unique();
            $rows = $receipts->only($ids->all());
            if ($rows->isEmpty() || $rows->count() !== $ids->count()
                || $rows->sum(fn ($p) => Money::toMinor($p->amount,$p->currency)) !== (int)$refund->amount_minor
                || !$rows->every(fn ($p) => $p->payment_refund_id == $refund->id && $p->currency === $refund->currency)) {
                $unknown++;
                continue;
            }
            foreach ($rows as $p) {
                $cost = $p->processing_cost;
                if (($cost['status']??null) !== 'confirmed' || ($cost['settlement_currency']??null) !== 'AUD'
                    || (int)($cost['settlement_payment_minor']??0) <= 0) {
                    $unknown++;
                    continue;
                }
                $amount += (int)$cost['settlement_payment_minor'];
            }
        }
        // Processor-originated returns can precede a local refund request. With
        // older combined adjustments hold the whole unresolved loss conservatively.
        $external = Payment::whereNotNull('processor_adjustment')
            ->whereIn('processor_adjustment->state',['pending','disputed'])->where('method','online')
            ->whereNotIn('id',$receipts->keys())->get();
        foreach ($external as $payment) {
            $adjustment = $payment->processor_adjustment;
            $loss = (int)($adjustment['external_pending_minor'] ?? $adjustment['loss_minor'] ?? 0);
            if ($loss <= 0) continue;
            $gross = Money::toMinor($payment->amount, $payment->currency);
            $cost = $payment->processing_cost;
            $aud = (int)($cost['settlement_payment_minor'] ?? 0);
            if ($gross < $loss || $aud <= 0 || ($cost['status']??null) !== 'confirmed'
                || ($cost['settlement_currency']??null) !== 'AUD') {
                $unknown++;
                continue;
            }
            $amount += intdiv($aud * $loss + $gross - 1, $gross);
        }
        // Cancellation removes host entitlement before individual player refunds
        // are posted. Freeze transfers across this gap, including failed retries.
        $events = GameJoinRequest::whereIn('refund_state',['event_cancelled','player_cancelled','host_removed','needs_review'])
            ->orWhere('payment_status','refund_pending')->select('payment_id');
        $unknown += Payment::where('source_type','event_join')->where('status','paid')->whereNull('payment_refund_id')
            ->where(fn ($q) => $q->whereIn('id',$events)->orWhereNotNull('financial_context->event_refund_required'))->count();
        $queued = \Illuminate\Support\Facades\DB::table(CustomerBookingCancellation::TABLE)
            ->whereIn('state',['queued','processing','review'])->where('decision->refund_minor','>',0)->select('booking_id');
        $unknown += Payment::whereIn('booking_id',$queued)->where('method','online')->where('status','paid')
            ->whereIn('type',['full','remaining'])->whereNull('payment_refund_id')->count();
        return ['pending_refund_minor'=>$amount, 'unverified_refunds'=>$unknown];
    }

    /** Compare individual settlements, never a net difference that can hide opposing errors. */
    public function unmatchedReturns(): int
    {
        return $this->returnIssues()['count'];
    }

    private function returnIssues(): array
    {
        $returns = CustomerCreditBankRefund::where('status', 'succeeded')->with('credit:id,payment_id')->get();
        if ($returns->isEmpty()) return ['count'=>0, 'payment_id'=>null];

        $entries = BookbollTreasuryEntry::where('account_id', BookbollTreasuryAccount::where('mode', 'recorded')->value('id'))
            ->where('type', 'customer_credit_bank_refund')->get(['payment_id', 'amount_minor', 'metadata'])
            ->groupBy('metadata.credit_bank_refund_id');

        $unmatched = $returns->filter(function ($refund) use ($entries) {
            $tx = $refund->processor['balance_transaction'] ?? null;
            $rows = $entries->get($refund->id, collect());
            return !$refund->credit || !is_array($tx) || strtoupper($tx['currency'] ?? '') !== 'AUD'
                || !is_int($tx['net'] ?? null) || $tx['net'] >= 0
                || $rows->contains(fn ($row) => $row->payment_id != $refund->credit->payment_id)
                || $rows->sum('amount_minor') !== $tx['net'];
        });
        return ['count'=>$unmatched->count(), 'payment_id'=>$unmatched->first()?->credit?->payment_id];
    }

    /** A request's full AUD debit includes its fee. Once reserved it is already in the holds. */
    public function review(?int $cash, int $debit = 0, ?array $balances = null): array
    {
        $holds = BookbollTreasury::reservations($balances['customer_credit_pool'] ?? null);
        $after = $cash === null ? null : $cash - $holds['total_minor'] - $debit;
        $issues = $this->returnIssues();
        $reason = match (true) {
            $holds['unverified_refunds'] > 0 => 'Verify unresolved refund and customer credit backing before paying out.',
            $issues['count'] > 0 => 'Check customer card refunds against the Bookboll ledger before paying out.',
            !empty($balances['missing_account']) => 'Check the missing Bookboll ledger before paying out.',
            ($balances['negative_minor'] ?? 0) < 0 => 'Recover the Bookboll balance shortfall before paying out.',
            $after !== null && $after < 0 => 'Insufficient funds after protecting customer credit and pending transfers.',
            default => null,
        };

        return $holds + [
            'checked_at' => now()->toIso8601String(),
            'unmatched_returns' => $issues['count'],
            'review_payment_id' => $issues['payment_id'],
            'bank_minor' => $cash,
            'debit_minor' => $debit,
            'remaining_minor' => $after,
            'blocked_reason' => $reason,
        ];
    }

    public function requireCoverage(int $cash, int $debit = 0, int $status = 409, ?array $balances = null): array
    {
        abort_if($debit < 0, $status, 'A payout debit cannot be negative.');
        // A prior review can require a larger hold, never a smaller one.
        $live = app(CustomerBookingCredit::class)->protectedPool();
        $prior = $balances['customer_credit_pool'] ?? [];
        foreach (['protected_minor','unverified_reserves'] as $key) {
            $live[$key] = max($live[$key], $prior[$key] ?? 0);
        }
        $balances['customer_credit_pool'] = $live;
        $review = $this->review($cash, $debit, $balances);
        abort_if($review['blocked_reason'] !== null, $status, $review['blocked_reason'] ?? '');
        return $review;
    }

    /** Only an explicit preview check may contact the sandbox. No fallback to recorded earnings. */
    public function sandboxCash(): ?int
    {
        $gateway = app(WiseProviderGateway::class);
        if (!$gateway->configured()) return null;
        try {
            return $gateway->cash();
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException|\Illuminate\Http\Client\ConnectionException|\Illuminate\Http\Client\RequestException $e) {
            return null;
        }
    }
}
