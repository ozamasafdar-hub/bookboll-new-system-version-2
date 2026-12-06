<?php

namespace App\Services\Accounting;

use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;

/** D02/D03/D04: debt assessment is not company cash; collection is not new revenue. */
final class DebtRecovery
{
    public function __construct(private Journal $journal) {}

    public function assess(int $scope, array $debt): int
    {
        if (! is_int($debt['amount_minor'] ?? null) || $debt['amount_minor'] <= 0) {
            throw new DomainException('Positive debt required.');
        }

        return $this->journal->locked($scope, function () use ($scope, $debt) {
            $line = ['owner' => $debt['owner'], 'currency' => $debt['currency'], 'location' => 'receivable', 'amount_minor' => $debt['amount_minor']];
            $id = $this->journal->post($scope, [
                'movement_id' => $debt['id'], 'purpose' => 'debt_assessment', 'allocation_id' => 'debt',
                'actor' => $debt['actor'], 'reason' => $debt['reason'], 'occurred_at' => $debt['due_at'], 'source' => $debt,
            ], [
                ['account' => 'D_PROVIDER', 'side' => 'debit'] + $line,
                ['account' => ($debt['provisional'] ?? false) ? 'L_PROVIDER_DISPUTE' : 'L_COMPANY_DEFERRED',
                    'side' => 'credit', 'owner' => ($debt['provisional'] ?? false) ? $debt['owner'] : 'company'] + $line,
            ]);
            $existing = DB::table('accounting_debts')->where('event_id', $id)->value('id');

            return $existing ? (int) $existing : DB::table('accounting_debts')->insertGetId([
                'scope_id' => $scope, 'debt_key' => $debt['id'], 'owner' => $debt['owner'], 'currency' => $debt['currency'],
                'amount_minor' => $debt['amount_minor'], 'provisional' => $debt['provisional'] ?? false,
                'due_at' => CarbonImmutable::parse($debt['due_at'])->utc(), 'event_id' => $id,
            ]);
        });
    }

    /** Funding evidence is a journal release, never a bare available-date flag. */
    public function collect(int $scope, array $funding): array
    {
        return $this->journal->locked($scope, function () use ($scope, $funding) {
            $release = DB::table('accounting_events')->where('id', $funding['release_event_id'] ?? null)
                ->where('scope_id', $scope)->where('purpose', 'wise_owner_release')->first();
            if (! $release) {
                throw new DomainException('Collection requires a bank-proven journal release.');
            }
            $source = json_decode($release->source, true, 512, JSON_THROW_ON_ERROR);
            $lot = $source['funding'] ?? [];
            // Exact original/settlement gross ratios are saved by the receipt adapter,
            // never supplied afresh by a browser or chosen from another receipt.
            foreach (['id', 'owner', 'currency', 'original_currency', 'original_gross_minor', 'settlement_gross_minor', 'provider_net_minor', 'balance_transaction_id'] as $key) {
                if (! array_key_exists($key, $lot)) {
                    throw new DomainException('Incomplete funding provenance.');
                }
            }
            foreach (['original_gross_minor', 'settlement_gross_minor', 'provider_net_minor'] as $key) {
                if (! is_int($lot[$key]) || $lot[$key] <= 0) {
                    throw new DomainException('Invalid funding amounts.');
                }
            }
            $owner = $lot['owner'];
            $balance = -(int) DB::table('accounting_lines as l')->join('accounting_events as e', 'e.id', '=', 'l.event_id')
                ->where('e.scope_id', $scope)->where('l.owner', $owner)->where('l.currency', $lot['currency'])->where('l.account', 'L_PROVIDER_AVAILABLE')
                ->selectRaw("COALESCE(SUM(CASE WHEN l.side='debit' THEN l.amount_minor ELSE -l.amount_minor END),0) as n")->value('n');
            $collections = DB::table('accounting_debt_collections as c')->join('accounting_debts as d', 'd.id', '=', 'c.debt_id')
                ->where('d.scope_id', $scope)->where('c.funding_key', $lot['id'])->get(['c.*', 'd.currency']);
            $used = (int) $collections->sum('settlement_minor');
            $originalUsed = (int) $collections->where('currency', $lot['original_currency'])->sum('original_minor');
            $capacity = max(0, min($balance, $lot['provider_net_minor'] - $used));
            $debts = DB::table('accounting_debts')->where('scope_id', $scope)->where('owner', $owner)
                ->where('provisional', false)->whereIn('currency', ($lot['foreign_currency_recovery_allowed'] ?? true)
                    ? [$lot['original_currency'], $lot['currency']] : [$lot['currency']])->where('due_at', '<=', now())
                ->orderBy('due_at')->orderBy('id')->get();
            $result = [];
            foreach ($debts as $debt) {
                if ($capacity <= 0) {
                    break;
                }
                $previous = (int) DB::table('accounting_debt_collections')->where('debt_id', $debt->id)->sum('original_minor');
                $reductions = (int) DB::table('accounting_debt_reductions')->where('debt_id', $debt->id)->sum('amount_minor');
                $owed = max(0, (int) $debt->amount_minor - $previous - $reductions);
                $fixed = $debt->currency === $lot['currency'];
                $max = $fixed ? min($owed, $capacity) : min($owed, $lot['original_gross_minor'] - $originalUsed);
                if ($max <= 0) {
                    continue;
                }
                // Max original-currency portion whose exact cumulative AUD conversion
                // fits this funding lot and the owner's unreserved entitlement.
                $lo = 0;
                $hi = $max;
                while ($lo < $hi) {
                    $mid = $lo + intdiv($hi - $lo + 1, 2);
                    $converted = $fixed ? $mid : ExactAmount::portion($originalUsed, $mid, $lot['settlement_gross_minor'], $lot['original_gross_minor']);
                    if ($converted <= $capacity) {
                        $lo = $mid;
                    } else {
                        $hi = $mid - 1;
                    }
                }
                $amount = $fixed ? $lo : ExactAmount::portion($originalUsed, $lo, $lot['settlement_gross_minor'], $lot['original_gross_minor']);
                if ($lo <= 0 || $amount <= 0) {
                    continue;
                } // Leave sub-minor-unit portions outstanding.
                $base = ['owner' => $owner, 'location' => 'receivable'];
                $lines = [];
                if ($lot['currency'] !== $debt->currency) {
                    $lines[] = ['account' => 'A_FX_BRIDGE', 'side' => 'debit', 'currency' => $debt->currency, 'amount_minor' => $lo] + $base;
                    $lines[] = ['account' => 'D_PROVIDER', 'side' => 'credit', 'currency' => $debt->currency, 'amount_minor' => $lo] + $base;
                    $lines[] = ['account' => 'D_PROVIDER', 'side' => 'debit', 'currency' => $lot['currency'], 'amount_minor' => $amount] + $base;
                    $lines[] = ['account' => 'A_FX_BRIDGE', 'side' => 'credit', 'currency' => $lot['currency'], 'amount_minor' => $amount] + $base;
                } elseif ($amount !== $lo) {
                    throw new DomainException('Same-currency funding ratio must be identity.');
                }
                $lines[] = ['account' => 'L_PROVIDER_AVAILABLE', 'side' => 'debit', 'owner' => $owner, 'location' => $lot['wise_location'],
                    'currency' => $lot['currency'], 'amount_minor' => $amount];
                $lines[] = ['account' => 'D_PROVIDER', 'side' => 'credit', 'currency' => $lot['currency'], 'amount_minor' => $amount] + $base;
                $conversion = ['funding' => $lot, 'original_before' => $originalUsed, 'original_minor' => $lo, 'settlement_minor' => $amount, 'release_event_id' => $release->id];
                $event = $this->journal->post($scope, [
                    'movement_id' => 'debt:'.$debt->id, 'purpose' => 'debt_collection', 'allocation_id' => $lot['id'].':'.$previous,
                    'actor' => 'system:debt-recovery', 'reason' => 'Oldest finalized due debt collected from cleared same-provider funds',
                    'occurred_at' => $release->occurred_at, 'source' => $conversion,
                ], $lines);
                DB::table('accounting_debt_collections')->insert(['debt_id' => $debt->id, 'funding_key' => $lot['id'],
                    'original_minor' => $lo, 'settlement_minor' => $amount, 'event_id' => $event, 'conversion' => Journal::canonical($conversion)]);
                $result[] = ['debt_id' => $debt->id, 'original_minor' => $lo, 'settlement_minor' => $amount];
                $capacity -= $amount;
                if (! $fixed || $lot['currency'] === $lot['original_currency']) {
                    $originalUsed += $lo;
                }
            }

            return $result;
        });
    }
}
