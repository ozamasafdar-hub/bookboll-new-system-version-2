<?php

namespace App\Services;

use App\Models\BookbollTreasuryAccount;
use App\Models\Payment;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class WiseDepositReconciliation
{
    public function __construct(private BookbollEarnings $earnings) {}

    public function balances(BookbollTreasuryAccount $account): array
    {
        return DB::transaction(function () use ($account) {
            $account = BookbollTreasuryAccount::whereKey($account->id)->sharedLock()->firstOrFail();
            $cash = (int) $account->cashEntries()->sum('amount_minor');
            $debited = $account->cashEntries()->where('type', 'bank_transfer')->whereNotNull('transfer_id')->select('transfer_id');
            $reserved = (int) $account->transfers()->whereIn('status', ['reserved','processing','bounced_back','needs_review','sent'])
                ->whereNotIn('id', $debited)->sum('debit_minor');
            $hold = 0;
            $receipts = Payment::whereHas('wiseDepositShare', fn ($q) => $q->where('account_id', $account->id))
                ->with(['wiseDepositShare','paymentRefund','booking.listing','booking.venue']);
            foreach ($receipts->lazyById(250) as $receipt) {
                // Withhold a posted allocation if a later refund, dispute or change of evidence makes it unsafe to spend.
                $entry = $receipt->wiseDepositShare;
                $row = $this->earnings->row($receipt);
                $current = $row['amount_minor'];
                if ($row['state'] !== 'Reconciled in Wise' || $receipt->status !== 'paid') {
                    $current = min($current ?? 0, -(int) ($entry->metadata['company_processing_minor'] ?? 0));
                }
                $hold += max(0, $entry->amount_minor - $current);
            }
            return ['cash_minor'=>$cash, 'available_minor'=>max(0, $cash - $reserved - $hold - $account->reserve_minor),
                'reserved_minor'=>$reserved, 'reserve_minor'=>$account->reserve_minor, 'adjustment_hold_minor'=>$hold,
                'provider_reserved_minor'=>0, 'provider_sent_minor'=>0,
                'sent_minor'=>(int) $account->transfers()->where('status','sent')->sum(\Illuminate\Support\Facades\DB::raw('debit_minor - fee_minor')),
                'transfer_fees_minor'=>-(int) $account->cashEntries()->where('type','transfer_fee')->sum('amount_minor')];
        });
    }

    /** Match a posted bank credit to a paid automatic payout and its complete AUD itemization. */
    public function reconcile(array $statement, string $balance, string $reference, array $payout, iterable $transactions): int
    {
        abort_unless(($payout['status'] ?? '') === 'paid' && ($payout['automatic'] ?? false) === true
            && ($payout['reconciliation_status'] ?? '') === 'completed' && ($payout['currency'] ?? '') === 'aud'
            && empty($payout['reversed_by']) && ($payout['amount'] ?? 0) > 0, 409, 'A completed AUD payout is required.');
        abort_unless(data_get($statement, 'query.currency') === 'AUD' && (string) data_get($statement, 'query.accountId') === $balance
            && $reference !== '' && $balance !== '', 409, 'The Wise statement must be for the configured AUD balance.');
        abort_unless(is_string($payout['id'] ?? null) && preg_match('/^po_[A-Za-z0-9]+$/D', $payout['id']), 409, 'A valid payout reference is required.');
        $matches = collect($statement['transactions'] ?? [])->whereStrict('referenceNumber', $reference);
        abort_unless($matches->count() === 1, 409, 'A unique Wise statement credit is required.');
        $credit = $matches->first();
        $bankReferences = array_filter([data_get($credit, 'details.paymentReference'), data_get($credit, 'details.description'), $reference], 'is_string');
        $stripeReferences = [$payout['id']];
        if (data_get($payout, 'trace_id.status') === 'supported' && is_string(data_get($payout, 'trace_id.value')) && strlen($payout['trace_id']['value']) >= 6) {
            $stripeReferences[] = $payout['trace_id']['value'];
        }
        $matched = false;
        foreach ($stripeReferences as $id) {
            foreach ($bankReferences as $bankReference) {
                if (preg_match('/(?<![a-zA-Z0-9_])'.preg_quote($id, '/').'(?![a-zA-Z0-9_])/D', $bankReference)) $matched = true;
            }
        }
        abort_unless($matched && ($credit['type'] ?? '') === 'CREDIT' && data_get($credit, 'amount.currency') === 'AUD'
            && is_numeric(data_get($credit, 'amount.value')) && (int) round($credit['amount']['value'] * 100) === $payout['amount']
            && !empty($credit['date']), 409, 'The Wise credit must match the Stripe bank reference and amount.');
        $received = CarbonImmutable::parse($credit['date'])->utc();
        $items = collect($transactions);
        abort_unless($items->isNotEmpty() && $items->pluck('id')->unique()->count() === $items->count()
            && $items->sum('net') === $payout['amount'], 409, 'The Stripe itemization does not balance to the Wise deposit.');
        $account = app(BookbollTreasury::class)->account('recorded');

        return DB::transaction(function () use ($account, $balance, $reference, $payout, $received, $items) {
            BookbollTreasuryAccount::whereKey($account->id)->lockForUpdate()->firstOrFail();
            $deposits = DB::table('bookboll_wise_deposits');
            $prior = (clone $deposits)->where('wise_reference', $reference)->orWhere('stripe_payout', $payout['id'])->get();
            if ($prior->isNotEmpty()) {
                $deposit = $prior->first();
                abort_unless($prior->count() === 1 && $deposit->wise_reference === $reference && $deposit->stripe_payout === $payout['id']
                    && $deposit->wise_balance === $balance && (int) $deposit->received_minor === $payout['amount'], 409, 'The deposit or payout already has a different match.');
                $this->collectFees((int) $deposit->id);
                return (int) DB::table('bookboll_wise_deposits')->where('id', $deposit->id)->value('company_minor');
            }
            $deposit = $deposits->insertGetId(['account_id'=>$account->id, 'wise_reference'=>$reference, 'wise_balance'=>$balance,
                'stripe_payout'=>$payout['id'], 'received_minor'=>$payout['amount'], 'received_at'=>$received, 'company_minor'=>0,
                'created_at'=>now(), 'updated_at'=>now()]);
            $company = 0;
            foreach ($items as $item) {
                abort_unless(in_array($item['type'] ?? '', ['charge', 'payment'], true) && ($item['currency'] ?? '') === 'aud'
                    && is_string($item['source'] ?? null) && !empty($item['id']) && $item['amount'] > 0 && $item['fee'] >= 0
                    && $item['amount'] - $item['fee'] === $item['net'], 409, 'This payout contains an item requiring reconciliation review.');
                $receipts = $this->earnings->query()->where('charge_id', $item['source'])->orderBy('id')->lockForUpdate()->get();
                $gross = $fees = 0;
                foreach ($receipts as $payment) {
                    $row = $this->earnings->row($payment);
                    abort_unless($row['state'] === 'Awaiting Wise reconciliation' && $row['stripe_transaction'] === $item['id']
                        && in_array($row['fee_payer'], ['provider','bookboll'], true)
                        && in_array($payment->financial_context['operator'] ?? '', ['provider','bookboll'], true)
                        && $row['gross_minor'] >= 0 && $row['commission_minor'] >= 0 && $row['commission_minor'] <= $row['gross_minor']
                        && $row['stripe_fee_minor'] >= 0 && $row['provider_share_minor'] >= 0
                        && $row['provider_share_minor'] + $row['amount_minor'] === $row['gross_minor'] - $row['stripe_fee_minor'],
                        409, 'The receipt needs confirmed ownership and Stripe settlement amounts.');
                    $key = 'wise-deposit-share:'.$payment->id;
                    abort_if($account->entries()->where('event_key', $key)->exists(), 409, 'This receipt already belongs to a reconciled deposit.');
                    $account->entries()->create(['wise_deposit_id'=>$deposit, 'event_key'=>$key, 'type'=>'wise_deposit_share',
                        'payment_id'=>$payment->id, 'amount_minor'=>$row['amount_minor'], 'description'=>'Bookboll share of Wise deposit',
                        'metadata'=>['wise_reference'=>$reference, 'stripe_payout'=>$payout['id'], 'stripe_transaction'=>$item['id'],
                            'provider_share_minor'=>$row['provider_share_minor'], 'company_processing_minor'=>$row['bookboll_processing_minor']]]);
                    $gross += $row['gross_minor'];
                    $fees += $row['stripe_fee_minor'];
                    $company += $row['amount_minor'];
                }
                abort_unless($gross === $item['amount'] && $fees === $item['fee'], 409, 'The recorded receipts do not cover the complete Stripe charge.');
            }
            $deposits->where('id', $deposit)->update(['company_minor'=>$company]);
            $this->collectFees($deposit);
            return (int) $deposits->where('id', $deposit)->value('company_minor');
        }, 3);
    }

    private function collectFees(int $deposit): void
    {
        $ids = Payment::whereIn('id', DB::table('bookboll_treasury_entries')->where('wise_deposit_id', $deposit)->select('payment_id'))
            ->get()->map(fn ($p) => $p->financial_context['business_id'] ?? null)->filter()->unique();
        foreach ($ids as $id) app(SystemFeeCollections::class)->collect((int) $id);
    }
}
