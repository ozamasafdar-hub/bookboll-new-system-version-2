<?php

namespace App\Services;

use App\Models\{BookbollTreasuryAccount, BookbollTreasuryEntry, CustomerCreditBankRefund};

final class PayoutReconciliation
{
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
