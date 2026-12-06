<?php

namespace App\Console\Commands;

use App\Models\Payment;
use App\Services\Accounting\Journal;
use App\Services\Accounting\SavedReceiptImport;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ImportAccountingShadow extends Command
{
    protected $signature = 'accounting:shadow-import {--processor-account= : Verified Stripe account identity} {--environment= : Evidence environment, e.g. railway-preview} {--charge= : Optional single captured charge}';

    protected $description = 'Read saved receipt evidence into the isolated shadow journal; never contact a payment gateway or change a wallet';

    public function handle(Journal $journal, SavedReceiptImport $import): int
    {
        if (! config('accounting.shadow_enabled')) {
            $this->error('Shadow ingestion is disabled.');

            return self::FAILURE;
        }
        $account = (string) $this->option('processor-account');
        $environment = (string) $this->option('environment');
        if (! preg_match('/^acct_[a-zA-Z0-9]+$/D', $account) || ! preg_match('/^[a-z0-9-]{1,32}$/D', $environment)) {
            $this->error('Supply the verified processor account and source environment explicitly.');

            return self::FAILURE;
        }
        $scope = $journal->scope($environment, 'bookboll', $account);
        $query = Payment::where('method', 'online')->whereNotNull('charge_id')->where('charge_id', '!=', '')
            ->whereIn('type', ['full', 'remaining', 'deposit', 'commission']);
        if ($this->option('charge')) {
            $query->where('charge_id', $this->option('charge'));
        }
        $report = ['scope_id' => $scope, 'policy_version' => config('accounting.policy_version'), 'mode' => 'shadow-only',
            'captured_charges' => 0, 'unresolved_charges' => 0, 'issues' => [],
            'boundary' => 'Capture adapter only. Refund/dispute/settlement/debt/payout source replay remains independently gated; this is not whole-wallet reconciliation.'];
        foreach ($query->distinct()->orderBy('charge_id')->pluck('charge_id') as $charge) {
            try {
                $import->charge($scope, $charge, $account);
                $report['captured_charges']++;
            } catch (\DomainException $e) {
                $report['unresolved_charges']++;
                $report['issues'][] = ['charge_id' => $charge, 'reason' => $e->getMessage()];
            }
        }
        $report['events'] = (int) DB::table('accounting_events')->where('scope_id', $scope)->count();
        $report['balances'] = $journal->balances($scope);
        $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        return $report['unresolved_charges'] ? self::FAILURE : self::SUCCESS;
    }
}
