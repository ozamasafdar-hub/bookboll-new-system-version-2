<?php

namespace App\Console\Commands;

use App\Services\WiseDepositReconciliation;
use App\Support\WorkspaceStripeSandbox;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Stripe\StripeClient;

class ReconcileWiseDeposit extends Command
{
    protected $signature = 'treasury:reconcile-wise-deposit {payout : Stripe automatic payout ID} {reference : Wise statement reference number}';
    protected $description = 'Match a Wise AUD credit to its Stripe payout and post only Bookboll’s recorded share';

    public function handle(WiseDepositReconciliation $reconciliation): int
    {
        $preview = (bool) config('preview.workspace');
        $prefix = $preview ? 'sandbox' : 'statement';
        $profile = (int) config("bookboll_balance.{$prefix}_profile_id");
        $balance = (int) config("bookboll_balance.{$prefix}_balance_id");
        $token = config("bookboll_balance.{$prefix}_token");
        $key = config('services.stripe.secret');
        $destination = config('bookboll_balance.stripe_deposit_destination');
        $id = $this->argument('payout');
        if (!$key || !$token || !$destination || $profile <= 0 || $balance <= 0 || ($preview && !WorkspaceStripeSandbox::enabled())) {
            $this->error('Configure Wise statement access and the matching Stripe account first.');
            return self::FAILURE;
        }
        if (!preg_match('/^po_[A-Za-z0-9]+$/D', $id)) {
            $this->error('Enter a Stripe payout ID.');
            return self::FAILURE;
        }
        $stripe = new StripeClient($key);
        $payout = $stripe->payouts->retrieve($id)->toArray();
        if ($payout['livemode'] !== !$preview || $payout['id'] !== $id || $payout['status'] !== 'paid' || $payout['destination'] !== $destination) {
            $this->error('A paid payout from the matching environment is required.');
            return self::FAILURE;
        }
        $arrival = CarbonImmutable::createFromTimestampUTC($payout['arrival_date']);
        $host = $preview ? 'https://api.wise-sandbox.com' : 'https://api.wise.com';
        $response = Http::withToken($token)->acceptJson()->timeout(25)->withoutRedirecting()
            ->get("$host/2026Q4/profiles/$profile/balance-statements/$balance/statement.json", [
                'currency'=>'AUD', 'type'=>'COMPACT', 'intervalStart'=>$arrival->subDays(7)->toIso8601String(),
                'intervalEnd'=>$arrival->addDays(7)->min(CarbonImmutable::now('UTC'))->toIso8601String(),
            ]);
        if (!$response->successful()) {
            $this->error('Wise could not confirm the statement (HTTP '.$response->status().').');
            return self::FAILURE;
        }
        $transactions = $stripe->balanceTransactions->all(['payout'=>$id, 'limit'=>100])->autoPagingIterator();
        $share = $reconciliation->reconcile($response->json(), (string) $balance, $this->argument('reference'), $payout,
            collect($transactions)->map(fn ($item) => $item->toArray()));
        $this->info('Reconciled Bookboll share: AUD '.number_format($share / 100, 2));
        return self::SUCCESS;
    }
}
