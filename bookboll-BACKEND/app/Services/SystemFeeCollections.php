<?php

namespace App\Services;

use App\Models\BookbollTreasuryAccount;
use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\BusinessWalletDebt;
use App\Models\BusinessWalletEntry;
use App\Models\Payment;
use Illuminate\Support\Facades\DB;

/** Reclassify funded provider deductions as company cash; never turn a fee debt into cash. */
class SystemFeeCollections
{
    public static function schedule(int $businessId): void
    {
        DB::afterCommit(function () use ($businessId) {
            try { app(self::class)->collect($businessId); }
            catch (\Throwable $e) { report($e); } // Scheduled reconciliation retries; the assessment remains durable.
        });
    }

    public function collect(int $businessId): int
    {
        $account = BookbollTreasuryAccount::where('mode', 'recorded')->first();
        if (!$account) return 0;
        return DB::transaction(function () use ($account, $businessId) {
            $account = BookbollTreasuryAccount::whereKey($account->id)->lockForUpdate()->firstOrFail();
            Business::whereKey($businessId)->lockForUpdate()->firstOrFail();
            $wallets = BusinessWallet::where('business_id', $businessId)->where('currency', $account->currency)->orderBy('id')->lockForUpdate()->get();
            $changed = 0;
            foreach ($wallets as $wallet) {
                $debts = BusinessWalletDebt::where('business_id', $businessId)->whereIn('wallet_entry_id',
                    $wallet->entries()->select('id'))->orderBy('id')->lockForUpdate()->get();
                foreach ($debts->filter(fn ($d) => $d->voided_at) as $debt) {
                    $all = $account->entries()->whereIn('type', ['system_fee_collection','system_fee_reversal'])
                        ->where('metadata->system_fee_debt_id', $debt->id)->get();
                    $credits = $all->groupBy('payment_id')->map(function ($entries) {
                        $source = clone $entries->first();
                        $source->amount_minor = max(0,(int)$entries->sum('amount_minor'));
                        return $source;
                    })->filter(fn ($entry) => $entry->amount_minor > 0);
                    foreach ($credits as $credit) {
                        $key = $credit->event_key.':void';
                        if ($account->entries()->where('event_key', $key)->exists()) continue;
                        $this->post($account, $debt, $credit, $key, -(int) $credit->amount_minor, 'system_fee_reversal');
                        $changed -= $credit->amount_minor;
                    }
                    $this->markCollected($debt, 0);
                }
                // A refunded/disputed funding receipt no longer proves collection.
                // Reverse company cash only; the provider's original debt stays assessed once.
                foreach ($debts->reject(fn ($d) => $d->voided_at) as $debt) {
                    $funding = $account->entries()->where('metadata->system_fee_debt_id', $debt->id)
                        ->whereIn('type', ['system_fee_collection','system_fee_reversal'])->get()->groupBy('payment_id');
                    foreach ($funding as $paymentId => $entries) {
                        $net = (int)$entries->sum('amount_minor');
                        if ($net <= 0) continue;
                        $receipt = Payment::find($paymentId);
                        if ($receipt && app(BookbollWallet::class)->fundingAvailable($receipt)) continue;
                        $source = $entries->first();
                        $this->post($account, $debt, $source, 'system-fee-unfunded:'.$debt->id.':'.$source->id.':'.$entries->count(),
                            -$net, 'system_fee_reversal');
                        $changed -= $net;
                    }
                    $this->markCollected($debt, (int)$account->entries()->where('metadata->system_fee_debt_id',$debt->id)
                        ->whereIn('type',['system_fee_collection','system_fee_reversal'])->sum('amount_minor'));
                }
                $active = $debts->reject(fn ($d) => $d->voided_at);
                $owed = [];
                foreach ($active as $debt) {
                    $amount = max(0, -(int) BusinessWalletEntry::findOrFail($debt->wallet_entry_id)->amount_minor);
                    $collected = (int) $account->entries()->where('metadata->system_fee_debt_id', $debt->id)
                        ->whereIn('type', ['system_fee_collection','system_fee_reversal'])->sum('amount_minor');
                    $owed[$debt->id] = max(0, $amount - $collected);
                }
                if (!array_sum($owed)) continue;
                $receipts = Payment::where('financial_context->business_id', $businessId)
                    ->whereExists(StripeWalletAvailability::releaseQuery(now(), 'payments.id'))
                    ->with(['wiseDepositShare','paymentRefund','booking.listing','booking.venue'])->orderBy('id')->get();
                $proofIds = $receipts->modelKeys();
                // Include only bank-proven receipt entries and local adjustments. Paid payouts are
                // ledger debits; pending requests still reserve their full amount.
                $backed = (int) $wallet->entries()->where('available_at', '<=', now())->where(fn ($q) => $q
                    ->where('stripe_settlement_required', false)->orWhereIn('payment_id', $proofIds))->sum('amount_minor');
                $reserved = (int) $wallet->payouts()->where('status', 'pending')->sum('amount_minor');
                $capacity = max(0, $backed + array_sum($owed) - $reserved);
                foreach ($receipts as $receipt) {
                    if (!$capacity) break;
                    $row = app(BookbollEarnings::class)->row($receipt);
                    if (!app(BookbollWallet::class)->fundingAvailable($receipt)) continue;
                    $allocated = (int) $account->entries()->where('payment_id', $receipt->id)
                        ->whereIn('type', ['system_fee_collection','system_fee_reversal'])->sum('amount_minor');
                    $funding = min($capacity, max(0, (int) $row['provider_share_minor'] - $allocated));
                    foreach ($active as $debt) {
                        $amount = min($funding, $owed[$debt->id]);
                        if (!$amount) continue;
                        $count = $account->entries()->where('metadata->system_fee_debt_id', $debt->id)->count();
                        $this->post($account, $debt, ($receipt->wiseDepositShare ?? (object)['id'=>null,'payment_id'=>$receipt->id,'wise_deposit_id'=>null]), 'system-fee:'.$debt->id.':'.($count+1),
                            $amount, 'system_fee_collection');
                        $changed += $amount; $funding -= $amount; $capacity -= $amount; $owed[$debt->id] -= $amount;
                        $total = (int) $account->entries()->where('metadata->system_fee_debt_id', $debt->id)
                            ->whereIn('type', ['system_fee_collection','system_fee_reversal'])->sum('amount_minor');
                        $this->markCollected($debt, $total);
                    }
                }
            }
            return $changed;
        }, 3);
    }

    private function post(BookbollTreasuryAccount $account, BusinessWalletDebt $debt, $source, string $key, int $amount, string $type): void
    {
        $account->entries()->create(['event_key'=>$key, 'type'=>$type, 'payment_id'=>$source->payment_id,
            'wise_deposit_id'=>$source->wise_deposit_id, 'amount_minor'=>$amount,
            'description'=>$debt->type==='credit_refund_advance'
                ? ($amount>0?'Processing advance recovered':'Processing advance recovery reversed')
                : ($amount > 0 ? 'Collected system fee' : 'System fee collection reversed'),
            'metadata'=>['system_fee_debt_id'=>$debt->id, 'provider_entry_id'=>$debt->wallet_entry_id,
                'business_id'=>$debt->business_id, 'original_currency'=>$debt->currency, 'original_amount_minor'=>$debt->amount_minor,
                'conversion'=>$debt->conversion, 'funding_entry_id'=>$source->id]]);
        DB::table('bookboll_wise_deposits')->where('id', $source->wise_deposit_id)->increment('company_minor', $amount);
    }

    private function markCollected(BusinessWalletDebt $debt, int $amount): void
    {
        $conversion = array_merge($debt->conversion ?? [], ['collected_minor'=>$amount]);
        $full = !$debt->voided_at && $amount >= (int) ($conversion['amount_minor'] ?? PHP_INT_MAX);
        $conversion['collected_at'] = $full ? ($conversion['collected_at'] ?? now()->toIso8601String()) : null;
        $debt->update(['conversion'=>$conversion]);
        if ($debt->charge_record_id) {
            $p = Payment::find($debt->charge_record_id);
            $p?->forceFill(['status'=>$full ? 'paid' : 'unpaid', 'paid_at'=>$full ? ($p->paid_at ?? $conversion['collected_at']) : null,
                'notes'=>$full ? 'System fee collected from reconciled provider funds' : 'System fee assessed · awaiting collection',
                'financial_context'=>array_merge($p->financial_context ?? [], ['wallet_conversion'=>$conversion])])->saveQuietly();
        }
    }

    /** Retries missing postings using saved rate evidence and reconciled bank deposits only. */
    public function reconcile(?int $businessId = null): array
    {
        $query = BusinessWalletDebt::query();
        if ($businessId) $query->where('business_id', $businessId);
        $result = ['businesses'=>0, 'collected_minor'=>0, 'errors'=>0];
        foreach ($query->distinct()->pluck('business_id') as $id) {
            try {
                DB::transaction(function () use ($id) {
                    Business::whereKey($id)->lockForUpdate()->firstOrFail();
                    foreach (BusinessWalletDebt::where('business_id', $id)->whereNull('wallet_entry_id')->whereNull('voided_at')
                        ->orderBy('id')->lockForUpdate()->get() as $debt) app(SettlementWalletLedger::class)->postKnownDebt($debt);
                }, 3);
                $result['collected_minor'] += $this->collect($id);
                $result['businesses']++;
            } catch (\Throwable $e) { report($e); $result['errors']++; }
        }
        return $result;
    }
}
