<?php

namespace App\Services\Accounting;

use DomainException;
use Illuminate\Support\Facades\DB;

/** Every statement row is either exactly reconciled or durably queued for review. */
final class ProcessorStatementImport
{
    public function __construct(private Journal $journal, private ProcessorReconciliation $processor) {}

    public function transaction(int $scope, array $transaction): array
    {
        // Validate outside the catch: wrong account / malformed cash must never become suspense.
        $facts = $this->processor->facts($scope, $transaction);
        try {
            return $this->journal->locked($scope, function () use ($scope, $transaction, $facts) {
                $events = DB::table('accounting_events')->where('scope_id', $scope)
                    ->whereIn('purpose', ['capture_and_processing', 'refund_settled', 'dispute_hold', 'dispute_return', 'dispute_fee'])->get();
                $ids = $events->filter(fn ($event) => $this->processor->identifies($event, $facts['id']))->pluck('id')->map(fn ($id) => (int) $id)->all();
                $id = $ids ? $this->processor->register($scope, $transaction, $ids) : $this->processor->unallocated($scope, $transaction);
                if (($transaction['status'] ?? '') === 'available') {
                    $this->processor->available($scope, $transaction);
                }
                $unknown = (bool) $this->processor->movement($scope, $facts['id'])->unallocated;
                $result = ['balance_transaction_id' => $facts['id'], 'movement_id' => $id,
                    'status' => $unknown ? 'allocation_review' : 'reconciled',
                    'reason' => $unknown ? 'Actual cash recorded; saved owner or reviewed reversal allocation is missing.' : null];
                $this->journal->evidence($scope, 'processor-case:'.$facts['id'], $result);

                return $result;
            });
        } catch (DomainException $e) {
            $result = ['balance_transaction_id' => $facts['id'], 'status' => 'conflict', 'reason' => $e->getMessage()];
            $this->journal->evidence($scope, 'processor-case:'.$facts['id'], ['facts' => $facts, 'result' => $result]);

            return $result;
        }
    }
}
