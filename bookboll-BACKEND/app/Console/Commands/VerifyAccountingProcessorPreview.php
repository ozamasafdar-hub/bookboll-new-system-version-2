<?php

namespace App\Console\Commands;

use App\Services\Accounting\CapturePosting;
use App\Services\Accounting\Journal;
use App\Services\Accounting\NettedSettlementPosting;
use App\Services\Accounting\ProcessorReconciliation;
use App\Services\Accounting\ProcessorStatementImport;
use App\Services\Accounting\RefundPosting;
use App\Services\StripePayoutItemization;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class VerifyAccountingProcessorPreview extends Command
{
    protected $signature = 'preview:verify-accounting-processor';

    protected $description = 'Rollback-only mixed processor settlement regression; no external calls';

    public function handle(Journal $journal, CapturePosting $capture, RefundPosting $refund, ProcessorReconciliation $processor, NettedSettlementPosting $settlement, ProcessorStatementImport $import): int
    {
        $database = DB::connection()->getDatabaseName();
        if (! (config('preview.workspace') && $database === 'bookboll_preview')
            && ! (app()->environment('testing') && $database === 'bookboll_test')) {
            $this->error('Requires preview or disposable test database.');

            return self::FAILURE;
        }
        Http::preventStrayRequests();
        $level = DB::transactionLevel();
        DB::beginTransaction();
        $checks = 0;
        $same = function ($actual, $expected, string $label) use (&$checks) {
            if ($actual !== $expected) {
                throw new \RuntimeException($label.': '.json_encode([$actual, $expected]));
            }
            $checks++;
        };
        try {
            $scope = $journal->scope('preview-verification', 'bookboll', 'acct_fixture', 'shadow-processor-'.Str::uuid());
            $tx = fn ($id, $source, $amount, $fee, $type) => ['id' => $id, 'source' => $source, 'amount' => $amount, 'fee' => $fee,
                'net' => $amount - $fee, 'type' => $type, 'currency' => 'aud', 'processor_account' => 'acct_fixture',
                'status' => 'available', 'created' => 1796083200, 'available_on' => 1796169600];
            $rows = [];
            $captures = [];
            foreach ([1 => 42, 2 => 43] as $n => $business) {
                $rows[] = $tx('txn_'.$n, 'ch_'.$n, 10000, 300, 'charge');
                $captures[$n] = $capture->post($scope, ['id' => 'txn_'.$n, 'charge_id' => 'ch_'.$n, 'currency' => 'AUD',
                    'location' => 'stripe:acct_fixture', 'gross_minor' => 10000, 'fee_minor' => 300, 'net_minor' => 9700, 'occurred_at' => '2026-12-01T00:00:00Z'], [
                        ['id' => 'payment:'.$n, 'operator' => 'provider', 'business_id' => $business, 'fee_payer' => 'provider',
                            'gross_minor' => 10000, 'company_minor' => 1000, 'processing_minor' => 300, 'original_currency' => 'QAR', 'original_gross_minor' => 25000],
                    ]);
                $first = $import->transaction($scope, $rows[$n - 1]);
                $same($first['status'], 'reconciled', 'Capture cash reconciled');
                $same($import->transaction($scope, $rows[$n - 1]), $first, 'Capture replay');
            }
            $refund->authorize($scope, ['id' => 're_1', 'capture_event_id' => $captures[1], 'receipt_id' => 'payment:1',
                'original_minor' => 25000, 'company_minor' => 1000, 'actor' => 'fixture:superadmin', 'reason' => 'Full refund', 'occurred_at' => '2026-12-01T01:00:00Z']);
            $refund->settle($scope, 're_1', ['status' => 'succeeded', 'currency' => 'AUD', 'charge_id' => 'ch_1', 'original_minor' => 25000,
                'principal_minor' => 10000, 'fee_minor' => 0, 'balance_transaction_id' => 'txn_refund', 'cash_account' => 'A_STRIPE_AVAILABLE',
                'occurred_at' => '2026-12-01T02:00:00Z']);
            $rows[] = $tx('txn_refund', 're_1', -10000, 0, 'refund');
            $same($import->transaction($scope, $rows[2])['status'], 'reconciled', 'Refund cash reconciled');
            $payout = ['id' => 'po_fixture', 'currency' => 'aud', 'amount' => 9400, 'balance_transaction' => 'txn_payout'];
            $rows[] = $tx('txn_payout', 'po_fixture', -9400, 0, 'payout');
            $funding = StripePayoutItemization::fundingItems($payout, $rows);
            $same(count($funding), 3, 'Payout withdrawal separated');
            $same(array_sum(array_column($funding, 'net')), 9400, 'Mixed funding amount exact');
            $dep = $settlement->depart($scope, ['id' => 'po_fixture', 'processor_account' => 'acct_fixture', 'automatic' => true,
                'status' => 'paid', 'reconciliation_status' => 'completed', 'currency' => 'AUD', 'amount_minor' => 9400,
                'balance_transaction_ids' => array_column($funding, 'id'), 'created_at' => '2026-12-02T09:00:00Z']);
            $same($journal->balance($scope, 'L_PROVIDER_AVAILABLE', 'provider:43', 'AUD'), 0, 'No release before Wise');
            $bank = ['stripe_payout_id' => 'po_fixture', 'stripe_status' => 'paid', 'currency' => 'AUD', 'amount_minor' => 9400,
                'matched' => true, 'statement_id' => 'wise:processor-fixture', 'wise_location' => 'wise:fixture', 'received_at' => '2026-12-03T00:00:00Z'];
            $first = $settlement->arrive($scope, $dep, $bank);
            $same($settlement->arrive($scope, $dep, $bank), $first, 'Arrival replay');
            $same($journal->balance($scope, 'L_PROVIDER_AVAILABLE', 'provider:42', 'AUD'), 0, 'Refunded provider not released');
            $same($journal->balance($scope, 'L_PROVIDER_AVAILABLE', 'provider:43', 'AUD'), -8700, 'Other provider exact saved share');
            $same($journal->balance($scope, 'A_WISE', 'treasury', 'AUD'), 9400, 'One pooled bank receipt');
            $same($journal->balance($scope, 'A_STRIPE_AVAILABLE', 'treasury', 'AUD'), 0, 'Processor cash clears exactly');
            $unknown = $tx('txn_unknown', 're_unknown', -100, 0, 'refund');
            $same($import->transaction($scope, $unknown)['status'], 'allocation_review', 'Unknown refund queued');
            $same($journal->balance($scope, 'A_PROCESSOR_UNALLOCATED', 'unallocated', 'AUD'), 100, 'Unknown debit preserved');
            $this->info(json_encode(['accounting_processor' => 'passed', 'checks' => $checks, 'database' => $database,
                'rolled_back' => true, 'external_calls' => false, 'dispatcher' => 'unchanged'], JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error('Processor reconciliation verification failed: '.$e->getMessage());

            return self::FAILURE;
        } finally {
            while (DB::transactionLevel() > $level) {
                DB::rollBack();
            }
        }
    }
}
