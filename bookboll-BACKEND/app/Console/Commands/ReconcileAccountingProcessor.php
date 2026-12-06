<?php

namespace App\Console\Commands;

use App\Services\Accounting\Journal;
use App\Services\Accounting\NettedSettlementPosting;
use App\Services\Accounting\ProcessorStatementImport;
use App\Services\StripePayoutItemization;
use App\Services\StripeWalletGateway;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

class ReconcileAccountingProcessor extends Command
{
    protected $signature = 'accounting:reconcile-processor {--processor-account=} {--environment=} {--payout=}';

    protected $description = 'Read one complete Stripe automatic payout into the shadow reconciliation queue; never send funds';

    public function handle(Journal $journal, StripeWalletGateway $gateway, ProcessorStatementImport $import, NettedSettlementPosting $settlement): int
    {
        if (! config('accounting.shadow_enabled')) {
            $this->error('Shadow ingestion is disabled.');

            return self::FAILURE;
        }
        $account = (string) $this->option('processor-account');
        $environment = (string) $this->option('environment');
        $payoutId = (string) $this->option('payout');
        if (! preg_match('/^acct_[A-Za-z0-9]+$/D', $account) || ! preg_match('/^po_[A-Za-z0-9]+$/D', $payoutId)
            || ! preg_match('/^[a-z0-9-]{1,32}$/D', $environment)) {
            $this->error('Explicit processor account, evidence environment and payout identity are required.');

            return self::FAILURE;
        }
        if ($gateway->accountId() !== $account) {
            $this->error('Connected Stripe account does not match the requested evidence scope.');

            return self::FAILURE;
        }
        $payout = $gateway->payout($payoutId);
        if (($payout['automatic'] ?? null) !== true || ($payout['reconciliation_status'] ?? '') !== 'completed'
            || ! in_array($payout['status'] ?? '', ['paid', 'in_transit'], true)) {
            $this->error('A complete automatic payout is required.');

            return self::FAILURE;
        }
        // Finish pagination before writing. A network timeout must not look like a complete batch.
        $transactions = StripePayoutItemization::fundingItems($payout, $gateway->transactions($payoutId));
        $scope = $journal->scope($environment, 'bookboll', $account);
        $results = [];
        foreach ($transactions as $transaction) {
            $transaction['processor_account'] = $account;
            $results[] = $import->transaction($scope, $transaction);
        }
        $report = ['scope_id' => $scope, 'payout_id' => $payoutId, 'mode' => 'shadow-only', 'transactions' => $results,
            'departure_event_id' => null, 'bank_arrival_verified' => false];
        if (! array_filter($results, fn ($r) => $r['status'] !== 'reconciled')) {
            try {
                $report['departure_event_id'] = $settlement->depart($scope, [
                    'id' => $payoutId, 'processor_account' => $account, 'automatic' => true, 'status' => $payout['status'],
                    'reconciliation_status' => 'completed', 'currency' => strtoupper($payout['currency']), 'amount_minor' => $payout['amount'],
                    'balance_transaction_ids' => array_column($transactions, 'id'), 'created_at' => CarbonImmutable::createFromTimestampUTC($payout['created']),
                ]);
            } catch (\DomainException $e) {
                $report['issue'] = $e->getMessage();
            }
        }
        $journal->evidence($scope, 'processor-sync:'.$payoutId, $report);
        $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        return $report['departure_event_id'] ? self::SUCCESS : self::FAILURE;
    }
}
