<?php

namespace App\Console\Commands;

use App\Services\Accounting\CapturePosting;
use App\Services\Accounting\DebtRecovery;
use App\Services\Accounting\DisputePosting;
use App\Services\Accounting\Journal;
use App\Services\Accounting\PayoutPolicy;
use App\Services\Accounting\PayoutPosting;
use App\Services\Accounting\RefundPosting;
use App\Services\Accounting\SettlementPosting;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/** Real database execution, synthetic economics, no gateways, all writes rolled back. */
class VerifyAccountingJournalPreview extends Command
{
    protected $signature = 'preview:verify-accounting-journal';

    protected $description = 'Verify the isolated shadow journal on the preview database without moving funds';

    public function handle(Journal $journal): int
    {
        $database = DB::connection()->getDatabaseName();
        if (! (config('preview.workspace') && $database === 'bookboll_preview')
            && ! (app()->environment('testing') && $database === 'bookboll_test')) {
            $this->error('Accounting verifier requires the preview or disposable test database.');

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
        $run = 'shadow-verifier-'.Str::uuid();
        $scope = fn (string $suffix) => $journal->scope('preview-verification', 'bookboll', 'acct_fixture', $run.'-'.$suffix);
        $capture = new CapturePosting($journal);
        $settlement = new SettlementPosting($journal);
        $debt = new DebtRecovery($journal);
        $refund = new RefundPosting($journal);
        $dispute = new DisputePosting($journal);
        $payout = new PayoutPosting($journal);
        $movement = ['id' => 'txn_capture', 'charge_id' => 'ch_capture', 'currency' => 'AUD', 'location' => 'stripe:acct_fixture',
            'gross_minor' => 40000, 'fee_minor' => 2000, 'net_minor' => 38000, 'occurred_at' => '2026-12-01T00:00:00Z'];
        $receipt = ['id' => 'payment:fixture', 'operator' => 'provider', 'business_id' => 42, 'fee_payer' => 'provider',
            'gross_minor' => 40000, 'company_minor' => 4000, 'processing_minor' => 2000, 'original_currency' => 'QAR', 'original_gross_minor' => 100000];
        try {
            $main = $scope('settlement');
            $captured = $capture->post($main, $movement, [$receipt]);
            $same($capture->post($main, $movement, [$receipt]), $captured, 'Capture replay');
            $same($journal->balance($main, 'L_PROVIDER_PENDING', 'provider:42', 'AUD'), -34000, 'Saved provider allocation');
            $debt->assess($main, ['id' => 'offline-fee:fixture', 'owner' => 'provider:42', 'currency' => 'QAR', 'amount_minor' => 1000,
                'due_at' => '2026-11-30T00:00:00Z', 'actor' => 'fixture:superadmin', 'reason' => 'Verified unrelated fee']);
            $settlement->available($main, $captured, ['id' => 'txn_capture', 'status' => 'available', 'currency' => 'AUD', 'available_on' => '2026-12-02T00:00:00Z']);
            $same($journal->balance($main, 'L_PROVIDER_AVAILABLE', 'provider:42', 'AUD'), 0, 'Availability alone does not release ownership');
            $departure = $settlement->depart($main, ['id' => 'po_fixture', 'automatic' => true, 'status' => 'paid', 'reconciliation_status' => 'completed',
                'currency' => 'AUD', 'amount_minor' => 38000, 'balance_transaction_ids' => ['txn_capture'], 'created_at' => '2026-12-02T09:00:00Z'], [$captured]);
            $bank = ['stripe_payout_id' => 'po_fixture', 'stripe_status' => 'paid', 'currency' => 'AUD', 'amount_minor' => 38000, 'matched' => true,
                'statement_id' => 'wise:fixture-arrival', 'wise_location' => 'wise:balance:fixture', 'received_at' => '2026-12-03T00:00:00Z'];
            $released = $settlement->arrive($main, $departure, $bank);
            $same($settlement->arrive($main, $departure, $bank), $released, 'Bank arrival replay');
            $same($journal->balance($main, 'A_WISE', 'treasury', 'AUD'), 38000, 'One pooled cash receipt');
            $collections = $debt->collect($main, ['release_event_id' => $released['release_event_ids'][0]]);
            $same($collections[0]['settlement_minor'], 400, 'Specific funding receipt conversion');
            $same($debt->collect($main, ['release_event_id' => $released['release_event_ids'][0]]), [], 'Debt recovery replay');
            $same($journal->balance($main, 'L_PROVIDER_AVAILABLE', 'provider:42', 'AUD'), -33600, 'Recovered debt changes owner once');
            $same($journal->balance($main, 'D_PROVIDER', 'provider:42', 'QAR'), 0, 'Original currency debt cleared');

            foreach (['provider', 'company'] as $kind) {
                $request = ['id' => $kind.':fixture', 'kind' => $kind, 'owner' => $kind === 'provider' ? 'provider:42' : 'company', 'currency' => 'AUD',
                    'amount_minor' => $kind === 'provider' ? 10000 : 4000, 'fee_minor' => 100, 'recipient_snapshot' => ['id' => 'fixture-bank'],
                    'quote_id' => 'fixture-quote-'.$kind, 'cycle' => '2026-11', 'initiation' => $kind === 'provider' ? 'month_end' : 'manual',
                    'wise_location' => 'wise:balance:fixture', 'actor' => $kind === 'provider' ? 'system:month-end' : 'fixture:superadmin', 'occurred_at' => '2026-12-04T00:00:00Z'];
                $reserved = $payout->reserve($main, $request);
                $same($payout->reserve($main, $request), $reserved, $kind.' reservation replay');
                $proof = ['transfer_id' => 'wise:transfer:'.$kind, 'bank_debit_id' => 'wise:debit:'.$kind, 'debit_minor' => $request['amount_minor'],
                    'fee_minor' => 100, 'fingerprint' => PayoutPolicy::fingerprint($request), 'approval_actor' => 'fixture:superadmin',
                    'funding_confirmed' => true, 'occurred_at' => '2026-12-04T01:00:00Z'];
                $funded = $payout->funded($main, $request['id'], $proof);
                $same($payout->funded($main, $request['id'], $proof), $funded, $kind.' funding replay');
                $payout->sent($main, $request['id'], ['status' => 'outgoing_payment_sent', 'transfer_id' => $proof['transfer_id'], 'occurred_at' => '2026-12-04T02:00:00Z']);
                $returned = ['bank_credit_id' => 'wise:return:'.$kind, 'transfer_id' => $proof['transfer_id'], 'currency' => 'AUD',
                    'returned_minor' => $request['amount_minor'] - 100, 'bank_confirmed' => true, 'occurred_at' => '2026-12-05T00:00:00Z'];
                $id = $payout->returned($main, $request['id'], $returned);
                $same($payout->returned($main, $request['id'], $returned), $id, $kind.' return replay');
            }
            $same($journal->balance($main, 'A_WISE', 'treasury', 'AUD'), 37800, 'Only actual retained payout fees reduce cash');
            $same($journal->balance($main, 'L_PROVIDER_AVAILABLE', 'provider:42', 'AUD'), -33500, 'Provider pays own Wise fee');
            $same($journal->balance($main, 'S_COMPANY_DISBURSEMENT', 'company', 'AUD'), 100, 'Company pays own Wise fee');
            $same($journal->balance($main, 'A_COMPANY_BANK', 'company', 'AUD'), 0, 'External bank is not fictitious company cash');

            foreach (['provider', 'bookboll'] as $payer) {
                $s = $scope('refund-'.$payer);
                $r = array_merge($receipt, ['fee_payer' => $payer]);
                $c = $capture->post($s, $movement, [$r]);
                $refund->authorize($s, ['id' => 're_fixture', 'capture_event_id' => $c, 'receipt_id' => $r['id'], 'original_minor' => 100000, 'company_minor' => 4000,
                    'actor' => 'fixture:superadmin', 'reason' => 'Full refund under saved terms', 'occurred_at' => '2026-12-05T00:00:00Z']);
                $proof = ['status' => 'succeeded', 'currency' => 'AUD', 'charge_id' => 'ch_capture', 'original_minor' => 100000, 'principal_minor' => 40100,
                    'fee_minor' => 25, 'balance_transaction_id' => 'txn_refund', 'cash_account' => 'A_STRIPE_AVAILABLE', 'occurred_at' => '2026-12-05T01:00:00Z'];
                $id = $refund->settle($s, 're_fixture', $proof);
                $same($refund->settle($s, 're_fixture', $proof), $id, 'Refund replay '.$payer);
                $same($journal->balance($s, 'L_REFUND', 'customer', 'AUD'), 0, 'Refund liability cleared '.$payer);
                $same($journal->balance($s, 'D_PROVIDER', 'provider:42', 'AUD'), $payer === 'provider' ? 2125 : 0, 'Refund FX and fee payer '.$payer);

                $s = $scope('dispute-'.$payer);
                $c = $capture->post($s, $movement, [$r]);
                $dispute->withdraw($s, $c, $r['id'], ['id' => 'dp_fixture', 'charge_id' => 'ch_capture', 'currency' => 'AUD', 'original_minor' => 100000,
                    'principal_minor' => 40000, 'balance_transaction_id' => 'txn_dispute', 'occurred_at' => '2026-12-02T00:00:00Z']);
                $fee = $dispute->fee($s, 'dp_fixture', ['amount_minor' => 2500, 'currency' => 'AUD', 'balance_transaction_id' => 'txn_dispute_fee', 'occurred_at' => '2026-12-02T00:00:00Z']);
                $dispute->returnPrincipal($s, 'dp_fixture', ['status' => 'won', 'currency' => 'AUD', 'amount_minor' => 40000, 'balance_transaction_id' => 'txn_dispute_return', 'occurred_at' => '2026-12-03T00:00:00Z']);
                $dispute->fee($s, 'dp_fixture', ['amount_minor' => -2500, 'currency' => 'AUD', 'original_fee_event_id' => $fee, 'balance_transaction_id' => 'txn_fee_return', 'occurred_at' => '2026-12-03T00:00:00Z']);
                $same($journal->balance($s, 'D_PROVIDER', 'provider:42', 'AUD'), 0, 'Won dispute and actual fee return '.$payer);
                $same($journal->balance($s, 'L_PROVIDER_AVAILABLE', 'provider:42', 'AUD'), 0, 'Returned dispute cash still awaits settlement '.$payer);
            }

            $path = is_file('/docs/payments/accounting-posting-examples.json') ? '/docs/payments/accounting-posting-examples.json' : base_path('../docs/payments/accounting-posting-examples.json');
            $examples = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
            foreach ($examples['scenarios'] as $example) {
                $s = $scope($example['id']);
                foreach ($example['events'] as $event) {
                    $lines = array_map(function ($line) {
                        $provider = $line['account'] === 'D_PROVIDER' || str_starts_with($line['account'], 'L_PROVIDER_');

                        return $line + ['owner' => $provider ? 'provider:42' : 'fixture', 'location' => 'fixture'];
                    }, $event['lines']);
                    $journal->post($s, ['movement_id' => $event['key'], 'purpose' => 'literal_specification', 'allocation_id' => 'fixture',
                        'actor' => 'fixture:specification', 'reason' => 'Literal posting example, not business source replay', 'occurred_at' => '2026-12-01T00:00:00Z', 'source' => []], $lines);
                }
                $actual = [];
                foreach ($journal->balances($s) as $b) {
                    if ($b['balance_minor'] !== 0) {
                        $actual[$b['currency']][$b['account']] = $b['balance_minor'];
                    }
                }
                $same(Journal::canonical($actual), Journal::canonical($example['expected_end_balances']), $example['id'].' literal closing balances');
            }
            $tamperBlocked = false;
            try {
                DB::table('accounting_lines')->where('event_id', $captured)->update(['amount_minor' => 1]);
            } catch (QueryException) {
                $tamperBlocked = true;
            }
            $same($tamperBlocked, true, 'Database rejects rewriting financial history');
            $this->info(json_encode(['accounting_journal' => 'passed', 'policy_version' => config('accounting.policy_version'),
                'checks' => $checks, 'literal_scenarios' => count($examples['scenarios']), 'examples_sha256' => hash_file('sha256',$path),
                'database' => $database, 'rolled_back' => true, 'external_calls' => false, 'dispatcher' => 'unchanged',
                'boundary' => 'Synthetic shadow core and literal specifications only; not historical/full-source reconciliation or external bank settlement.'],JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error('Accounting journal verification failed: '.$e->getMessage());

            return self::FAILURE;
        } finally {
            while (DB::transactionLevel() > $level) {
                DB::rollBack();
            }
        }
    }
}
