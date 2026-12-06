<?php

namespace App\Services\Accounting;

use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;

/** Read-only processor evidence -> shadow cash coverage. Never sends money. */
final class ProcessorReconciliation
{
    public function __construct(private Journal $journal) {}

    /** Link all component postings (e.g. dispute principal AND fee) to one Stripe BT. */
    public function register(int $scope, array $transaction, array $eventIds): int
    {
        $facts = $this->facts($scope, $transaction);
        if (! $eventIds || count($eventIds) !== count(array_unique($eventIds))) {
            throw new DomainException('Complete unique cash-posting evidence required.');
        }
        sort($eventIds, SORT_NUMERIC);

        return $this->journal->locked($scope, function () use ($scope, $facts, $eventIds) {
            if ($old = $this->movement($scope, $facts['id'])) {
                $this->sameFacts($old, $facts);
                $saved = DB::table('accounting_processor_links')->where('movement_id', $old->id)->orderBy('event_id')->pluck('event_id')->map(fn ($id) => (int) $id)->all();
                if ($old->unallocated || $saved !== $eventIds) {
                    throw new DomainException('Processor movement already recorded; reviewed reclassification required.');
                }

                return (int) $old->id;
            }
            $cash = 0;
            $gross = 0;
            $fees = 0;
            foreach ($eventIds as $id) {
                $event = DB::table('accounting_events')->where('scope_id', $scope)->where('id', $id)->first();
                if (! $event || ! $this->identifies($event, $facts['id'])) {
                    throw new DomainException('Posting must identify this exact processor movement.');
                }
                if (DB::table('accounting_processor_links')->where('event_id', $id)->exists()) {
                    throw new DomainException('Cash posting already assigned to another processor movement.');
                }
                [$source, $componentGross, $componentFee] = $this->components($event);
                if ($source !== $facts['source_id']) {
                    throw new DomainException('Processor source does not match the posted payment, refund or dispute.');
                }
                $gross = self::sum($gross, $componentGross);
                $fees = self::sum($fees, $componentFee);
                $lines = DB::table('accounting_lines')->where('event_id', $id)->whereIn('account', ['A_STRIPE_PENDING', 'A_STRIPE_AVAILABLE'])->get();
                if ($lines->isEmpty()) {
                    throw new DomainException('Posting has no processor cash.');
                }
                foreach ($lines as $line) {
                    if ($line->owner !== 'treasury' || $line->currency !== $facts['currency'] || $line->location !== $facts['location']) {
                        throw new DomainException('Processor cash account or currency mismatch.');
                    }
                    $cash = self::sum($cash, ($line->side === 'debit' ? 1 : -1) * (int) $line->amount_minor);
                }
            }
            if ($cash !== $facts['net_minor'] || $gross !== $facts['gross_minor'] || $fees !== $facts['fee_minor']) {
                throw new DomainException('Processor movement has missing or duplicated cash components.');
            }

            return $this->insert($scope, $facts, $eventIds, false);
        });
    }

    /** Preserve actual external cash even when ownership or partial-refund allocation is unknown. */
    public function unallocated(int $scope, array $transaction): int
    {
        $facts = $this->facts($scope, $transaction);

        return $this->journal->locked($scope, function () use ($scope, $facts) {
            if ($old = $this->movement($scope, $facts['id'])) {
                $this->sameFacts($old, $facts);

                return (int) $old->id;
            }
            // An existing allocation may have several cash events; never obscure it with suspense.
            foreach (DB::table('accounting_events')->where('scope_id', $scope)->get() as $event) {
                if ($this->identifies($event, $facts['id'])) {
                    throw new DomainException('Existing processor allocation must be reconciled, not posted again to suspense.');
                }
            }
            if ($facts['net_minor'] === 0) {
                throw new DomainException('Zero-net unallocated movements require component review.');
            }
            $base = ['currency' => $facts['currency'], 'location' => $facts['location'], 'amount_minor' => abs($facts['net_minor'])];
            $positive = $facts['net_minor'] > 0;
            $id = $this->journal->post($scope, [
                'movement_id' => $facts['id'], 'purpose' => 'processor_unallocated', 'allocation_id' => 'whole-movement',
                'actor' => 'system:processor-reconciliation', 'reason' => 'Actual cash recorded; ownership allocation needs review',
                'occurred_at' => $facts['occurred_at'], 'source' => ['movement' => $facts],
            ], [
                ['account' => 'A_STRIPE_PENDING', 'owner' => 'treasury', 'side' => $positive ? 'debit' : 'credit'] + $base,
                ['account' => $positive ? 'L_CAPTURE_UNKNOWN' : 'A_PROCESSOR_UNALLOCATED', 'owner' => 'unallocated', 'side' => $positive ? 'credit' : 'debit'] + $base,
            ]);

            return $this->insert($scope, $facts, [$id], true);
        });
    }

    /** Status evidence is versioned; signed net transfers also handle refund/fee debits. */
    public function available(int $scope, array $transaction): ?int
    {
        $facts = $this->facts($scope, $transaction);
        if (($transaction['status'] ?? '') !== 'available' || ! is_int($transaction['available_on'] ?? null)) {
            throw new DomainException('Verified available balance transaction required.');
        }

        return $this->journal->locked($scope, function () use ($scope, $facts, $transaction) {
            $movement = $this->movement($scope, $facts['id']);
            if (! $movement) {
                throw new DomainException('Cash must be reconciled before availability.');
            }
            $this->sameFacts($movement, $facts);
            $this->journal->evidence($scope, $facts['id'].':availability', [
                'id' => $facts['id'], 'status' => 'available', 'available_on' => $transaction['available_on'],
            ]);
            // Interoperate with capture-only shadow evidence without moving cash twice.
            $old = DB::table('accounting_events')->where('scope_id', $scope)->where('movement_id', $facts['id'])->whereIn('purpose', ['stripe_available', 'processor_available'])->first();
            if ($old) {
                return (int) $old->id;
            }
            $pending = 0;
            $events = DB::table('accounting_processor_links')->where('movement_id', $movement->id)->pluck('event_id');
            foreach (DB::table('accounting_lines')->whereIn('event_id', $events)->where('account', 'A_STRIPE_PENDING')->get() as $line) {
                $pending = self::sum($pending, ($line->side === 'debit' ? 1 : -1) * (int) $line->amount_minor);
            }
            if ($pending === 0) {
                return null; // Refunds already posted directly to available cash need no second transfer.
            }
            $base = ['owner' => 'treasury', 'currency' => $facts['currency'], 'location' => $facts['location'], 'amount_minor' => abs($pending)];

            return $this->journal->post($scope, [
                'movement_id' => $facts['id'], 'purpose' => 'processor_available', 'allocation_id' => 'whole-movement',
                'actor' => 'system:processor-reconciliation', 'reason' => 'Actual processor availability confirmed',
                'occurred_at' => CarbonImmutable::createFromTimestampUTC($transaction['available_on']),
                'source' => ['balance_transaction_id' => $facts['id'], 'pending_minor' => $pending],
            ], [
                ['account' => 'A_STRIPE_AVAILABLE', 'side' => $pending > 0 ? 'debit' : 'credit'] + $base,
                ['account' => 'A_STRIPE_PENDING', 'side' => $pending > 0 ? 'credit' : 'debit'] + $base,
            ]);
        });
    }

    public function movement(int $scope, string $id): ?object
    {
        return DB::table('accounting_processor_movements')->where('scope_id', $scope)->where('external_id', $id)->first();
    }

    public function facts(int $scope, array $t): array
    {
        $account = DB::table('accounting_scopes')->where('id', $scope)->value('processor_account');
        foreach (['amount', 'fee', 'net', 'created'] as $key) {
            if (! is_int($t[$key] ?? null)) {
                throw new DomainException('Exact processor integers required.');
            }
        }
        if (($t['processor_account'] ?? '') !== $account || ! preg_match('/^txn_[A-Za-z0-9_]+$/D', $t['id'] ?? '')
            || ! preg_match('/^[a-z]{3}$/D', $t['currency'] ?? '') || ! is_string($t['type'] ?? null)
            || (isset($t['source']) && (! is_string($t['source']) || $t['source'] === ''))
            || $t['net'] === PHP_INT_MIN || self::sum($t['net'], $t['fee']) !== $t['amount']) {
            throw new DomainException('Invalid processor identity or gross/fee/net reconciliation.');
        }

        return ['id' => $t['id'], 'processor_account' => $account, 'source_id' => $t['source'] ?? 'balance:'.$t['id'], 'type' => $t['type'],
            'currency' => strtoupper($t['currency']), 'gross_minor' => $t['amount'], 'fee_minor' => $t['fee'], 'net_minor' => $t['net'],
            'location' => 'stripe:'.$account, 'occurred_at' => CarbonImmutable::createFromTimestampUTC($t['created'])->format('Y-m-d H:i:s')];
    }

    /** Only economic cash events, never a later transfer between processor buckets. */
    public function identifies(object $event, string $id): bool
    {
        $s = json_decode($event->source, true, 512, JSON_THROW_ON_ERROR);

        return match ($event->purpose) {
            'capture_and_processing', 'processor_unallocated' => ($s['movement']['id'] ?? '') === $id,
            'refund_settled' => ($s['evidence']['balance_transaction_id'] ?? '') === $id,
            'dispute_hold' => ($s['movement']['balance_transaction_id'] ?? '') === $id,
            'dispute_return', 'dispute_fee' => ($s['proof']['balance_transaction_id'] ?? '') === $id,
            default => false,
        };
    }

    private function sameFacts(object $old, array $facts): void
    {
        if (! hash_equals($old->facts_hash, hash('sha256', Journal::canonical($facts)))) {
            throw new DomainException('Processor facts changed; original evidence preserved.');
        }
    }

    private function components(object $event): array
    {
        $s = json_decode($event->source, true, 512, JSON_THROW_ON_ERROR);

        return match ($event->purpose) {
            'capture_and_processing' => [$s['movement']['charge_id'], $s['movement']['gross_minor'], $s['movement']['fee_minor']],
            'refund_settled' => [$event->movement_id, -$s['evidence']['principal_minor'], $s['evidence']['fee_minor']],
            'dispute_hold' => [$event->movement_id, -$s['movement']['principal_minor'], 0],
            'dispute_return' => [$event->movement_id, $s['proof']['amount_minor'], 0],
            'dispute_fee' => [(string) DB::table('accounting_events')->where('id', $s['withdrawal_event_id'])->value('movement_id'), 0, $s['proof']['amount_minor']],
            default => throw new DomainException('Unknown cash components require allocation review.'),
        };
    }

    private function insert(int $scope, array $facts, array $events, bool $unallocated): int
    {
        $id = DB::table('accounting_processor_movements')->insertGetId([
            'scope_id' => $scope, 'external_id' => $facts['id'], 'currency' => $facts['currency'], 'net_minor' => $facts['net_minor'],
            'facts_hash' => hash('sha256', Journal::canonical($facts)), 'facts' => Journal::canonical($facts),
            'unallocated' => $unallocated, 'recorded_at' => now(),
        ]);
        DB::table('accounting_processor_links')->insert(array_map(fn ($event) => ['movement_id' => $id, 'event_id' => $event], $events));

        return (int) $id;
    }

    private static function sum(int $a, int $b): int
    {
        $sum = $a + $b;
        if (! is_int($sum)) {
            throw new DomainException('Processor amount exceeds integer precision.');
        }

        return $sum;
    }
}
