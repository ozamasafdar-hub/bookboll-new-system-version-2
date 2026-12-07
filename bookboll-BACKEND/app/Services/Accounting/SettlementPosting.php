<?php

namespace App\Services\Accounting;

use DomainException;
use Illuminate\Support\Facades\DB;

/** Verified cash location and provider release; a calendar date never posts money. */
final class SettlementPosting
{
    public function __construct(private Journal $journal) {}

    public function available(int $scope, int $capture, array $evidence): int
    {
        $source = $this->capture($scope, $capture);
        $m = $source['movement'];
        if (($evidence['id'] ?? '') !== $m['id'] || ($evidence['status'] ?? '') !== 'available' || ($evidence['currency'] ?? '') !== $m['currency']) {
            throw new DomainException('Confirmed availability for this transaction required.');
        }
        if ($m['net_minor'] <= 0) {
            throw new DomainException('Nonpositive settlement requires debit/fee reconciliation before release.');
        }
        $base = ['owner' => 'treasury', 'currency' => $m['currency'], 'location' => $m['location'], 'amount_minor' => $m['net_minor']];

        return $this->journal->locked($scope, function () use ($scope, $m, $evidence, $base) {
            $this->journal->evidence($scope, $m['id'].':availability', $evidence);
            if ($id = DB::table('accounting_events')->where('scope_id', $scope)->where('movement_id', $m['id'])->where('purpose', 'processor_available')->value('id')) {
                return (int) $id;
            }

            return $this->journal->post($scope, [
                'movement_id' => $m['id'], 'purpose' => 'stripe_available', 'allocation_id' => 'whole-charge',
                'actor' => 'system:settlement', 'reason' => 'Stripe balance transaction confirmed available',
                'occurred_at' => $evidence['available_on'], 'source' => ['balance_transaction_id' => $m['id'], 'net_minor' => $m['net_minor']],
            ], [['account' => 'A_STRIPE_AVAILABLE', 'side' => 'debit'] + $base, ['account' => 'A_STRIPE_PENDING', 'side' => 'credit'] + $base]);
        });
    }

    /** All batch members must be accounted for. Refund/netted batches need their debit adapter too. */
    public function depart(int $scope, array $payout, array $captureIds): int
    {
        if (($payout['automatic'] ?? null) !== true || ! in_array($payout['status'] ?? '', ['in_transit', 'paid'], true)
            || ($payout['reconciliation_status'] ?? '') !== 'completed' || ! is_int($payout['amount_minor'] ?? null) || $payout['amount_minor'] <= 0) {
            throw new DomainException('Verified complete automatic payout evidence required.');
        }

        return $this->journal->locked($scope, function () use ($scope, $payout, $captureIds) {
            if (DB::table('accounting_events')->where('scope_id', $scope)->where('movement_id', $payout['id'])->where('purpose', 'processor_payout_departure')->exists()) {
                throw new DomainException('Payout already posted by complete processor adapter.');
            }
            $net = 0;
            $ids = [];
            $sourceLocation = null;
            foreach ($captureIds as $capture) {
                $source = $this->capture($scope, $capture);
                $m = $source['movement'];
                if (! DB::table('accounting_events')->where('scope_id', $scope)->where('movement_id', $payout['id'])->where('purpose', 'stripe_payout_departure')->exists()) {
                    $this->requireChargeOnlyBatch($scope, $source);
                }
                if ($m['currency'] !== $payout['currency'] || isset($ids[$m['id']]) || ($sourceLocation && $sourceLocation !== $m['location'])) {
                    throw new DomainException('Batch account/currency/member mismatch.');
                }
                $sourceLocation = $m['location'];
                $ids[$m['id']] = $capture;
                $net += $m['net_minor'];
                if (! DB::table('accounting_events')->where('scope_id', $scope)->where('movement_id', $m['id'])->where('purpose', 'stripe_available')->exists()) {
                    throw new DomainException('Batch member is not available.');
                }
                $old = DB::table('accounting_evidence')->where('scope_id', $scope)->where('source_id', 'member:'.$m['id'])->first();
                if ($old && json_decode($old->payload, true)['payout_id'] !== $payout['id']) {
                    throw new DomainException('Balance transaction already belongs to a different payout.');
                }
            }
            $reported = $payout['balance_transaction_ids'];
            sort($reported);
            $expected = array_keys($ids);
            sort($expected);
            if ($reported !== $expected || $net !== $payout['amount_minor']) {
                throw new DomainException('Payout batch has missing or unreconciled movements.');
            }
            $base = ['owner' => 'treasury', 'currency' => $payout['currency'], 'amount_minor' => $net];
            // Cash is posted once for the pool, not once per owner.
            $event = $this->journal->post($scope, [
                'movement_id' => $payout['id'], 'purpose' => 'stripe_payout_departure', 'allocation_id' => 'whole-payout',
                'actor' => 'system:settlement', 'reason' => 'Confirmed Stripe automatic payout cash departure', 'occurred_at' => $payout['created_at'],
                'source' => ['payout_id' => $payout['id'], 'currency' => $payout['currency'], 'amount_minor' => $net, 'captures' => $ids, 'stripe_location' => $sourceLocation],
            ], [
                ['account' => 'A_STRIPE_TRANSIT', 'side' => 'debit', 'location' => 'transit:'.$payout['id']] + $base,
                ['account' => 'A_STRIPE_AVAILABLE', 'side' => 'credit', 'location' => $sourceLocation] + $base,
            ]);
            $this->journal->evidence($scope, $payout['id'], $payout);
            // Immutable membership evidence is separate from cash (no duplicate postings).
            foreach ($ids as $id => $capture) {
                $this->journal->evidence($scope, 'member:'.$id, ['payout_id' => $payout['id'], 'capture_id' => $capture]);
            }

            return $event;
        });
    }

    public function arrive(int $scope, int $departure, array $bank): array
    {
        return $this->journal->locked($scope, function () use ($scope, $departure, $bank) {
            $event = DB::table('accounting_events')->where('id', $departure)->where('scope_id', $scope)->where('purpose', 'stripe_payout_departure')->first();
            if (! $event) {
                throw new DomainException('Original pooled payout required.');
            }
            $p = json_decode($event->source, true, 512, JSON_THROW_ON_ERROR);
            if (! DB::table('accounting_events')->where('scope_id', $scope)->where('purpose', 'wise_payout_arrival')->where('allocation_id', $p['payout_id'])->exists()) {
                foreach ($p['captures'] as $capture) {
                    $this->requireChargeOnlyBatch($scope, $this->capture($scope, $capture));
                }
            }
            if (($bank['stripe_payout_id'] ?? '') !== $p['payout_id'] || ($bank['stripe_status'] ?? '') !== 'paid'
                || ($bank['currency'] ?? '') !== $p['currency'] || ($bank['amount_minor'] ?? null) !== $p['amount_minor']
                || ($bank['matched'] ?? null) !== true || empty($bank['statement_id']) || empty($bank['wise_location'])) {
                throw new DomainException('Uniquely matched Wise receipt and successful Stripe payout required.');
            }
            $other = DB::table('accounting_events')->where('scope_id', $scope)->where('purpose', 'wise_payout_arrival')->where('movement_id', $bank['statement_id'])->first();
            if ($other && json_decode($other->source, true)['payout_id'] !== $p['payout_id']) {
                throw new DomainException('Wise statement item already used.');
            }
            // A second Wise statement cannot release the same payout twice.
            $duplicate = DB::table('accounting_events')->where('scope_id', $scope)->where('purpose', 'wise_payout_arrival')->where('allocation_id', $p['payout_id'])->first();
            if ($duplicate && $duplicate->movement_id !== $bank['statement_id']) {
                throw new DomainException('Payout already reconciled to another Wise statement.');
            }
            $base = ['owner' => 'treasury', 'currency' => $p['currency'], 'amount_minor' => $p['amount_minor']];
            $arrival = $this->journal->post($scope, [
                'movement_id' => $bank['statement_id'], 'purpose' => 'wise_payout_arrival', 'allocation_id' => $p['payout_id'],
                'actor' => 'system:settlement', 'reason' => 'Matched pooled bank receipt', 'occurred_at' => $bank['received_at'],
                'source' => ['payout_id' => $p['payout_id'], 'bank' => $bank],
            ], [
                ['account' => 'A_WISE', 'side' => 'debit', 'location' => $bank['wise_location']] + $base,
                ['account' => 'A_STRIPE_TRANSIT', 'side' => 'credit', 'location' => 'transit:'.$p['payout_id']] + $base,
            ]);
            $released = [];
            foreach ($p['captures'] as $capture) {
                $source = $this->capture($scope, $capture);
                $m = $source['movement'];
                $this->journal->evidence($scope,'banked:'.$m['id'],['arrival_event_id'=>$arrival,'payout_id'=>$p['payout_id']]);
                foreach ($source['receipts'] as $r) {
                    if ($r['operator'] !== 'provider') {
                        continue;
                    }
                    $old = DB::table('accounting_events')->where('scope_id', $scope)->where('purpose', 'wise_owner_release')->where('movement_id', $p['payout_id'])->where('allocation_id', $r['id'])->first();
                    if ($old) {
                        $released[] = (int) $old->id;

                        continue;
                    }
                    $owner = 'provider:'.$r['business_id'];
                    $pending = -(int) DB::table('accounting_lines as l')->join('accounting_events as e', 'e.id', '=', 'l.event_id')
                        ->where('e.scope_id', $scope)->where('l.owner', $owner)->where('l.lot', $r['id'])
                        ->where('l.currency', $m['currency'])->where('l.account', 'L_PROVIDER_PENDING')
                        ->selectRaw("COALESCE(SUM(CASE WHEN l.side='debit' THEN l.amount_minor ELSE -l.amount_minor END),0) as n")->value('n');
                    if ($pending <= 0) {
                        continue;
                    }
                    $funding = ['id' => $r['id'], 'owner' => $owner, 'currency' => $m['currency'],
                        'original_currency' => $r['original_currency'], 'original_gross_minor' => $r['original_gross_minor'],
                        'settlement_gross_minor' => $r['gross_minor'], 'provider_net_minor' => $pending,
                        'balance_transaction_id' => $m['id'], 'wise_location' => $bank['wise_location']];
                    $line = ['owner' => $owner, 'currency' => $m['currency'], 'amount_minor' => $pending, 'lot' => $r['id']];
                    $released[] = $this->journal->post($scope, [
                        'movement_id' => $p['payout_id'], 'purpose' => 'wise_owner_release', 'allocation_id' => $r['id'],
                        'actor' => 'system:settlement', 'reason' => 'Saved provider share released after bank proof',
                        'occurred_at' => $bank['received_at'], 'source' => ['arrival_event_id' => $arrival, 'funding' => $funding],
                    ], [
                        ['account' => 'L_PROVIDER_PENDING', 'side' => 'debit', 'location' => $m['location']] + $line,
                        ['account' => 'L_PROVIDER_AVAILABLE', 'side' => 'credit', 'location' => $bank['wise_location']] + $line,
                    ]);
                }
            }

            $released=array_merge($released,(new CreditReserveRelease($this->journal))->release($scope,array_keys($p['captures']),$bank));
            return ['arrival_event_id' => $arrival, 'release_event_ids' => $released];
        });
    }

    private function requireChargeOnlyBatch(int $scope, array $source): void
    {
        if (DB::table('accounting_events')->where('scope_id', $scope)->whereIn('purpose', ['refund_settled', 'dispute_hold'])
            ->whereIn('allocation_id', array_column($source['receipts'], 'id'))->exists()) {
            throw new DomainException('Adjusted payout member requires complete netted-batch reconciliation before release.');
        }
    }

    private function capture(int $scope, int $id): array
    {
        $event = DB::table('accounting_events')->where('scope_id',$scope)->where('id',$id)->where('purpose','capture_and_processing')->first();
        if (! $event) {
            throw new DomainException('Original captured payment evidence required.');
        }

        return json_decode($event->source,true,512,JSON_THROW_ON_ERROR);
    }
}
