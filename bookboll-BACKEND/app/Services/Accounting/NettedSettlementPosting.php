<?php

namespace App\Services\Accounting;

use DomainException;
use Illuminate\Support\Facades\DB;

/** Complete mixed Stripe batches. Processor amounts prove cash, never ownership shares. */
final class NettedSettlementPosting
{
    public function __construct(private Journal $journal, private ProcessorReconciliation $processor) {}

    public function depart(int $scope, array $payout): int
    {
        if (($payout['automatic'] ?? null) !== true || ! in_array($payout['status'] ?? '', ['in_transit', 'paid'], true)
            || ($payout['reconciliation_status'] ?? '') !== 'completed' || ! is_int($payout['amount_minor'] ?? null)
            || $payout['amount_minor'] <= 0 || empty($payout['balance_transaction_ids']) || empty($payout['id'])) {
            throw new DomainException('Complete automatic payout evidence required.');
        }

        return $this->journal->locked($scope, function () use ($scope, $payout) {
            $account = DB::table('accounting_scopes')->where('id', $scope)->value('processor_account');
            if (($payout['processor_account'] ?? '') !== $account) {
                throw new DomainException('Payout processor account mismatch.');
            }
            $ids = $payout['balance_transaction_ids'];
            sort($ids);
            if (count($ids) !== count(array_unique($ids))) {
                throw new DomainException('Duplicate payout members.');
            }
            $net = 0;
            foreach ($ids as $id) {
                $m = $this->processor->movement($scope, $id);
                if (! $m || $m->unallocated || $m->currency !== $payout['currency']) {
                    throw new DomainException('Payout contains missing, unallocated or wrong-currency movements.');
                }
                $next = $net + (int) $m->net_minor;
                if (! is_int($next)) {
                    throw new DomainException('Payout total overflow.');
                }
                $net = $next;
                $available = DB::table('accounting_evidence')->where('scope_id', $scope)->where('source_id', $id.':availability')->exists();
                if (! $available) {
                    throw new DomainException('Every payout member requires confirmed availability.');
                }
                // Shared marker also prevents using a legacy charge-only batch twice.
                $member = DB::table('accounting_evidence')->where('scope_id', $scope)->where('source_id', 'member:'.$id)->first();
                if ($member && json_decode($member->payload, true)['payout_id'] !== $payout['id']) {
                    throw new DomainException('Processor movement already assigned to another payout.');
                }
            }
            if ($net !== $payout['amount_minor']) {
                throw new DomainException('Complete payout members do not reconcile to the actual payout.');
            }
            if (DB::table('accounting_events')->where('scope_id', $scope)->where('movement_id', $payout['id'])->where('purpose', 'stripe_payout_departure')->exists()) {
                throw new DomainException('Payout already posted by charge-only adapter.');
            }
            $base = ['owner' => 'treasury', 'currency' => $payout['currency'], 'amount_minor' => $net];
            $event = $this->journal->post($scope, [
                'movement_id' => $payout['id'], 'purpose' => 'processor_payout_departure', 'allocation_id' => 'whole-payout',
                'actor' => 'system:settlement', 'reason' => 'Complete netted processor payout reconciled', 'occurred_at' => $payout['created_at'],
                'source' => ['payout_id' => $payout['id'], 'currency' => $payout['currency'], 'amount_minor' => $net,
                    'movement_ids' => $ids, 'stripe_location' => 'stripe:'.$account],
            ], [
                ['account' => 'A_STRIPE_TRANSIT', 'side' => 'debit', 'location' => 'transit:'.$payout['id']] + $base,
                ['account' => 'A_STRIPE_AVAILABLE', 'side' => 'credit', 'location' => 'stripe:'.$account] + $base,
            ]);
            $this->journal->evidence($scope, $payout['id'], $payout);
            foreach ($ids as $id) {
                $this->journal->evidence($scope, 'member:'.$id, ['payout_id' => $payout['id']]);
            }

            return $event;
        });
    }

    public function arrive(int $scope, int $departure, array $bank): array
    {
        return $this->journal->locked($scope, function () use ($scope, $departure, $bank) {
            $event = DB::table('accounting_events')->where('scope_id', $scope)->where('id', $departure)->where('purpose', 'processor_payout_departure')->first();
            if (! $event) {
                throw new DomainException('Reconciled processor payout required.');
            }
            $p = json_decode($event->source, true, 512, JSON_THROW_ON_ERROR);
            if (($bank['stripe_payout_id'] ?? '') !== $p['payout_id'] || ($bank['stripe_status'] ?? '') !== 'paid'
                || ($bank['matched'] ?? null) !== true || ($bank['currency'] ?? '') !== $p['currency']
                || ($bank['amount_minor'] ?? null) !== $p['amount_minor'] || empty($bank['statement_id']) || empty($bank['wise_location'])) {
                throw new DomainException('Exact matched Wise arrival and successful Stripe payout required.');
            }
            $arrivals = DB::table('accounting_events')->where('scope_id', $scope)->whereIn('purpose', ['processor_bank_arrival', 'wise_payout_arrival']);
            $other = (clone $arrivals)->where('movement_id', $bank['statement_id'])->first();
            if ($other && $other->allocation_id !== $p['payout_id']) {
                throw new DomainException('Bank statement already allocated to another payout.');
            }
            $duplicate = (clone $arrivals)->where('allocation_id', $p['payout_id'])->first();
            if ($duplicate && ($duplicate->movement_id !== $bank['statement_id'] || $duplicate->purpose !== 'processor_bank_arrival')) {
                throw new DomainException('Payout already reconciled to a different bank statement or adapter.');
            }
            $base = ['owner' => 'treasury', 'currency' => $p['currency'], 'amount_minor' => $p['amount_minor']];
            $arrival = $this->journal->post($scope, [
                'movement_id' => $bank['statement_id'], 'purpose' => 'processor_bank_arrival', 'allocation_id' => $p['payout_id'],
                'actor' => 'system:settlement', 'reason' => 'Actual Wise cash arrival for reconciled netted payout',
                'occurred_at' => $bank['received_at'], 'source' => ['payout_id' => $p['payout_id'], 'bank' => $bank, 'movement_ids' => $p['movement_ids']],
            ], [
                ['account' => 'A_WISE', 'side' => 'debit', 'location' => $bank['wise_location']] + $base,
                ['account' => 'A_STRIPE_TRANSIT', 'side' => 'credit', 'location' => 'transit:'.$p['payout_id']] + $base,
            ]);
            $completed = DB::table('accounting_evidence')->where('scope_id', $scope)->where('source_id', 'release-complete:'.$arrival)->first();
            if ($completed) {
                return json_decode($completed->payload, true, 512, JSON_THROW_ON_ERROR);
            }
            foreach ($p['movement_ids'] as $id) {
                $this->journal->evidence($scope, 'banked:'.$id, ['arrival_event_id' => $arrival, 'payout_id' => $p['payout_id']]);
            }
            $result = ['arrival_event_id' => $arrival, 'release_event_ids' => $this->release($scope, $arrival, $p, $bank)];
            $result['release_event_ids']=array_merge($result['release_event_ids'],(new CreditReserveRelease($this->journal))->release($scope,$p['movement_ids'],$bank));
            $this->journal->evidence($scope, 'release-complete:'.$arrival, $result);

            return $result;
        });
    }

    private function release(int $scope, int $arrival, array $payout, array $bank): array
    {
        $releases = [];
        // Only credits whose own external movement has reached Wise may be released.
        // All pending debits apply first, including authorized-but-unsettled refunds.
        $bankedEvents = [];
        foreach (DB::table('accounting_processor_movements')->where('scope_id', $scope)->get() as $movement) {
            if (DB::table('accounting_evidence')->where('scope_id', $scope)->where('source_id', 'banked:'.$movement->external_id)->exists()) {
                foreach (DB::table('accounting_processor_links')->where('movement_id', $movement->id)->pluck('event_id') as $id) {
                    $bankedEvents[(int) $id] = true;
                }
            }
        }
        foreach (DB::table('accounting_events')->where('scope_id', $scope)->where('purpose', 'capture_and_processing')->get() as $capture) {
            $s = json_decode($capture->source, true, 512, JSON_THROW_ON_ERROR);
            $m = $s['movement'];
            if ($m['currency'] !== $payout['currency'] || ! isset($bankedEvents[$capture->id])) {
                continue;
            }
            foreach ($s['receipts'] as $r) {
                if ($r['operator'] !== 'provider') {
                    continue;
                }
                $owner = 'provider:'.$r['business_id'];
                $old = DB::table('accounting_events')->where('scope_id', $scope)->where('purpose', 'wise_owner_release')
                    ->where('movement_id', $payout['payout_id'])->where('allocation_id', $r['id'])->first();
                if ($old) {
                    $releases[] = (int) $old->id;

                    continue;
                }
                $eligible = 0;
                $foreignRecovery = true;
                $pending = DB::table('accounting_lines as l')->join('accounting_events as e', 'e.id', '=', 'l.event_id')
                    ->where('e.scope_id', $scope)->where('l.account', 'L_PROVIDER_PENDING')->where('l.owner', $owner)
                    ->where('l.currency', $m['currency'])->where('l.lot', $r['id'])->get(['l.*', 'e.purpose']);
                foreach ($pending as $line) {
                    if ($line->side === 'debit') {
                        $eligible -= (int) $line->amount_minor;
                    } elseif (isset($bankedEvents[$line->event_id]) || $line->purpose === 'refund_failed') {
                        // A no-cash failure compensates a prior pending debit; it creates no new cash.
                        $eligible += (int) $line->amount_minor;
                        if (isset($bankedEvents[$line->event_id]) && (int) $line->event_id !== (int) $capture->id) {
                            $foreignRecovery = false;
                        }
                    }
                }
                $eligible = min($eligible, max(0, -$this->journal->balance($scope, 'L_PROVIDER_PENDING', $owner, $m['currency'], $r['id'])));
                if ($eligible <= 0) {
                    continue;
                }
                $previousReleased = (int) DB::table('accounting_lines as l')->join('accounting_events as e', 'e.id', '=', 'l.event_id')
                    ->where('e.scope_id', $scope)->where('e.purpose', 'wise_owner_release')->where('l.account', 'L_PROVIDER_AVAILABLE')
                    ->where('l.owner', $owner)->where('l.currency', $m['currency'])->where('l.lot', $r['id'])->where('l.side', 'credit')->sum('l.amount_minor');
                $funding = ['id' => $r['id'], 'owner' => $owner, 'currency' => $m['currency'], 'original_currency' => $r['original_currency'],
                    'original_gross_minor' => $r['original_gross_minor'], 'settlement_gross_minor' => $r['gross_minor'],
                    'provider_net_minor' => $previousReleased + $eligible, 'balance_transaction_id' => $m['id'], 'wise_location' => $bank['wise_location'],
                    // A returned payment can carry a different FX rate. AUD debt may
                    // use this cash, but foreign debt needs that return's own rate allocation.
                    'foreign_currency_recovery_allowed' => $foreignRecovery];
                $line = ['owner' => $owner, 'currency' => $m['currency'], 'amount_minor' => $eligible, 'lot' => $r['id']];
                $releases[] = $this->journal->post($scope, [
                    'movement_id' => $payout['payout_id'], 'purpose' => 'wise_owner_release', 'allocation_id' => $r['id'],
                    'actor' => 'system:settlement', 'reason' => 'Saved share backed by its actual banked processor movements',
                    'occurred_at' => $bank['received_at'], 'source' => ['arrival_event_id' => $arrival, 'funding' => $funding],
                ], [
                    ['account' => 'L_PROVIDER_PENDING', 'side' => 'debit', 'location' => $m['location']] + $line,
                    ['account' => 'L_PROVIDER_AVAILABLE', 'side' => 'credit', 'location' => $bank['wise_location']] + $line,
                ]);
            }
        }

        return $releases;
    }
}
