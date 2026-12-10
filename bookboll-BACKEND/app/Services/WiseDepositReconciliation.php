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
                $current = $row['amount_minor'] === null ? null : $row['amount_minor'] - ($row['fx_adjustment_minor'] ?? 0);
                if ($row['state'] !== 'Reconciled in Wise' || $receipt->status !== 'paid') {
                    $current = min($current ?? 0, -(int) ($entry->metadata['company_processing_minor'] ?? 0));
                }
                $posted = (int)$account->entries()->where('payment_id',$receipt->id)->where('type','wise_reversal_share')->sum('amount_minor');
                $hold += max(0, $entry->amount_minor + $posted - $current);
            }
            $feeFunding = $account->entries()->whereIn('type',['system_fee_collection','system_fee_reversal'])
                ->get()->groupBy('payment_id');
            foreach ($feeFunding as $paymentId => $entries) {
                $net = max(0,(int)$entries->sum('amount_minor'));
                if (!$net) continue;
                $receipt = Payment::find($paymentId);
                if (!$receipt || $receipt->status !== 'paid' || $this->earnings->row($receipt)['state'] !== 'Reconciled in Wise') $hold += $net;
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
        try {
            $items = collect(StripePayoutItemization::fundingItems($payout, $transactions));
        } catch (\DomainException $e) {
            abort(409, $e->getMessage());
        }
        $account = app(BookbollTreasury::class)->account('recorded');

        return DB::transaction(function () use ($account, $balance, $reference, $payout, $received, $items) {
            BookbollTreasuryAccount::whereKey($account->id)->lockForUpdate()->firstOrFail();
            $deposits = DB::table('bookboll_wise_deposits');
            $prior = (clone $deposits)->where('wise_reference', $reference)->orWhere('stripe_payout', $payout['id'])->get();
            if ($prior->isNotEmpty()) {
                $deposit = $prior->first();
                abort_unless($prior->count() === 1 && $deposit->wise_reference === $reference && $deposit->stripe_payout === $payout['id']
                    && $deposit->wise_balance === $balance && (int) $deposit->received_minor === $payout['amount'], 409, 'The deposit or payout already has a different match.');
                StripeWalletAvailability::recordBankProof($payout['id'],$received,$items);
                $this->collectFees((int) $deposit->id);
                $this->attachCollections((int)$deposit->id);
                return (int) DB::table('bookboll_wise_deposits')->where('id', $deposit->id)->value('company_minor');
            }
            $deposit = $deposits->insertGetId(['account_id'=>$account->id, 'wise_reference'=>$reference, 'wise_balance'=>$balance,
                'stripe_payout'=>$payout['id'], 'received_minor'=>$payout['amount'], 'received_at'=>$received, 'company_minor'=>0,
                'created_at'=>now(), 'updated_at'=>now()]);
            $company = 0;
            foreach ($items as $item) {
                if (!in_array($item['type'] ?? '', ['charge','payment'], true)) {
                    $company += $this->reversal($account, $deposit, $item);
                    continue;
                }
                abort_unless(in_array($item['type'] ?? '', ['charge', 'payment'], true) && ($item['currency'] ?? '') === 'aud'
                    && is_string($item['source'] ?? null) && !empty($item['id']) && $item['amount'] > 0 && $item['fee'] >= 0
                    && $item['amount'] - $item['fee'] === $item['net'], 409, 'This payout contains an item requiring reconciliation review.');
                $receipts = $this->earnings->query()->where('charge_id', $item['source'])->orderBy('id')->lockForUpdate()->get();
                $gross = $fees = 0;
                foreach ($receipts as $payment) {
                    $row = $this->earnings->row($payment);
                    // Deposit ownership is the saved original receipt allocation. Subsequent
                    // reversals are separate movements/holds, including in the very same payout.
                    $row['amount_minor'] = ($payment->financial_context['operator'] ?? '') === 'bookboll'
                        ? $row['gross_minor'] - $row['bookboll_processing_minor']
                        : $row['commission_minor'] - $row['bookboll_processing_minor'];
                    abort_unless(in_array($row['state'], ['Awaiting Wise reconciliation','Refund / adjustment review'], true) && $row['stripe_transaction'] === $item['id']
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
            StripeWalletAvailability::recordBankProof($payout['id'],$received,$items);
            $this->collectFees($deposit);
            $this->attachCollections($deposit);
            return (int) $deposits->where('id', $deposit)->value('company_minor');
        }, 3);
    }

    private function reversal(BookbollTreasuryAccount $account, int $deposit, array $item): int
    {
        $cashout=app(CustomerCreditBankRefunds::class)->bankMovement($account,$deposit,$item);
        if($cashout!==null)return $cashout;
        $movement = DB::table('stripe_reversal_movements')->where('id',$item['id'] ?? '')->lockForUpdate()->first();
        abort_unless($movement && ($item['currency']??'')==='aud'
            && $movement->source_id===($item['source']??null)
            && (!$movement->wise_deposit_id || (int)$movement->wise_deposit_id===$deposit),
            409,'This payout adjustment needs linked refund or dispute evidence.');
        abort_if(DB::table('stripe_reversal_movements')->where('charge_id',$movement->charge_id)
            ->where('sequence','<',$movement->sequence)->whereNull('allocations')->exists(),409,'Earlier reversal evidence is incomplete.');
        $service=app(StripeReversalMovements::class);
        $service->confirm($movement->id,$item);
        $service->post($movement->charge_id);
        $movement=DB::table('stripe_reversal_movements')->where('id',$movement->id)->first();
        $allocations=json_decode($movement->allocations,true);
        $company=0;
        foreach($allocations as $paymentId=>$part) {
            $account->entries()->create(['wise_deposit_id'=>$deposit,'event_key'=>'wise-reversal:'.$movement->id.':'.$paymentId,
                'type'=>'wise_reversal_share','payment_id'=>$paymentId,'amount_minor'=>$part['principal_company_minor'],
                'description'=>'Bookboll share of processor reversal',
                'metadata'=>['stripe_transaction'=>$movement->id,'source_id'=>$movement->source_id,
                    'provider_share_minor'=>$part['provider_minor']]]);
            // FX gains become spendable only with bank reconciliation, just like receipt income.
            $account->entries()->where('payment_id',$paymentId)->where('type','stripe_fx_adjustment')
                ->whereNull('wise_deposit_id')->whereJsonContains('metadata->movement_ids',$movement->id)
                ->update(['wise_deposit_id'=>$deposit]);
            $company+=(int)$part['company_minor'];
        }
        DB::table('stripe_reversal_movements')->where('id',$movement->id)->update(['wise_deposit_id'=>$deposit]);
        $service->post($movement->charge_id);
        foreach (array_keys($allocations) as $paymentId) $account->entries()->where('payment_id',$paymentId)
            ->where('type','stripe_fx_adjustment')->whereNull('wise_deposit_id')
            ->whereJsonContains('metadata->movement_ids',$movement->id)->update(['wise_deposit_id'=>$deposit]);
        return $company;
    }

    private function attachCollections(int $deposit): void
    {
        $ids = DB::table('bookboll_treasury_entries')->where('wise_deposit_id',$deposit)->where('type','wise_deposit_share')->pluck('payment_id');
        $q = DB::table('bookboll_treasury_entries')->whereIn('payment_id',$ids)->whereNull('wise_deposit_id')
            ->whereIn('type',['system_fee_collection','system_fee_reversal']);
        $amount=(int)(clone $q)->sum('amount_minor');
        $q->update(['wise_deposit_id'=>$deposit]);
        DB::table('bookboll_wise_deposits')->where('id',$deposit)->increment('company_minor',$amount);
    }

    private function collectFees(int $deposit): void
    {
        $ids = Payment::whereIn('id', DB::table('bookboll_treasury_entries')->where('wise_deposit_id', $deposit)->select('payment_id'))
            ->get()->map(fn ($p) => $p->financial_context['business_id'] ?? null)->filter()->unique();
        foreach ($ids as $id) app(SystemFeeCollections::class)->collect((int) $id);
    }
}
