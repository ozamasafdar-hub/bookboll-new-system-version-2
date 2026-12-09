<?php

namespace App\Services;

use App\Models\BusinessWallet;
use App\Models\BusinessWalletEntry;
use App\Models\Payment;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Processor status is evidence, never a source of provider entitlement amounts.
 * A Wednesday is a forecast, not a release instruction. Only a matched, successful
 * automatic payout releases a receipt. No Stripe/Wise transfers are initiated here.
 */
class StripeWalletAvailability
{
    public function __construct(private StripeWalletGateway $gateway) {}

    public static function releaseQuery($cutoff, string $paymentColumn = 'business_wallet_entries.payment_id'): Builder
    {
        return DB::table('payments as sw_payment')
            ->join('stripe_wallet_charges as sw_charge', 'sw_charge.charge_id', '=', 'sw_payment.charge_id')
            ->join('stripe_wallet_payout_items as sw_item', function ($j) {
                $j->on('sw_item.charge_id', '=', 'sw_charge.charge_id')
                    ->on('sw_item.balance_transaction_id', '=', 'sw_charge.balance_transaction_id')
                    ->on('sw_item.currency', '=', 'sw_charge.currency');
            })
            ->join('stripe_wallet_payouts as sw_payout', 'sw_payout.payout_id', '=', 'sw_item.payout_id')
            ->whereColumn('sw_payment.id', $paymentColumn)
            ->whereColumn('sw_payout.currency', 'sw_charge.currency')
            ->where('sw_charge.status', 'available')
            ->where('sw_payout.automatic', true)->where('sw_payout.status', 'paid')
            ->where('sw_payout.reconciliation_status', 'completed')
            ->whereNotNull('sw_payout.transactions_synced_at')
            ->where('sw_payout.paid_at', '<=', $cutoff)
            ->when($paymentColumn==='business_wallet_entries.payment_id',fn($q)=>$q->where(function($gate) use($cutoff) {
                $gate->whereNull('business_wallet_entries.metadata->release_policy')
                    ->orWhere('business_wallet_entries.metadata->release_policy','!=','customer_credit_reserve')
                    ->orWhereExists(DB::table('bookboll_wise_deposits as credit_bank')->whereColumn('credit_bank.stripe_payout','sw_payout.payout_id')->where('credit_bank.received_at','<=',$cutoff)->selectRaw('1'));
            }))
            ->selectRaw('1');
    }

    private function lockWallets(array $charges): void
    {
        \App\Models\BookbollTreasuryAccount::where('mode','recorded')->lockForUpdate()->get(['id']);
        $paymentIds = Payment::whereIn('charge_id', $charges)->select('id');
        $walletIds = BusinessWalletEntry::whereIn('payment_id', $paymentIds)->select('wallet_id');
        BusinessWallet::whereIn('id', $walletIds)->orderBy('id')->lockForUpdate()->get(['id']);
    }

    public function recordCharge(array $charge): void
    {
        $id = $charge['id'] ?? '';
        if (!Payment::where('charge_id', $id)->exists()) return;
        abort_if(config('preview.workspace') && ($charge['livemode'] ?? false), 409, 'Live Stripe data is not accepted.');
        abort_unless(($charge['paid'] ?? false) && ($charge['captured'] ?? false), 409, 'Stripe payment is not captured.');
        $bt = $charge['balance_transaction'] ?? null;
        $valid = is_array($bt) && !empty($bt['id']) && !empty($bt['currency'])
            && in_array($bt['status'] ?? '', ['pending','available'], true)
            && is_numeric($bt['available_on'] ?? null);
        if (is_array($bt) && isset($bt['source'])) {
            abort_unless((is_array($bt['source']) ? $bt['source']['id'] : $bt['source']) === $id, 409, 'Stripe transaction source does not match.');
        }
        DB::transaction(function () use ($id, $bt, $valid) {
            $this->lockWallets([$id]);
            $old = DB::table('stripe_wallet_charges')->where('charge_id', $id)->lockForUpdate()->first();
            if ($valid && $old?->balance_transaction_id) {
                abort_unless($old->balance_transaction_id === $bt['id'], 409, 'Stripe transaction identity changed.');
            }
            // Incomplete API responses never manufacture availability or overwrite valid evidence.
            $values = ['checked_at'=>now(), 'next_check_at'=>now()->addMinutes(10),
                'error_code'=>$valid ? null : 'status_unavailable', 'updated_at'=>now()];
            if ($valid) $values += ['balance_transaction_id'=>$bt['id'], 'currency'=>strtoupper($bt['currency']),
                'status'=>$bt['status'], 'available_on'=>CarbonImmutable::createFromTimestampUTC($bt['available_on'])->setTimezone(config('app.timezone'))];
            DB::table('stripe_wallet_charges')->updateOrInsert(['charge_id'=>$id], $values + ($old ? [] : ['created_at'=>now()]));
        });
    }

    public function syncCharge(string $id): void
    {
        if (!preg_match('/^ch_[A-Za-z0-9]+$/D', $id)) {
            DB::table('stripe_wallet_charges')->updateOrInsert(['charge_id'=>$id], [
                'next_check_at'=>now()->addWeek(), 'error_code'=>'unverified_reference', 'updated_at'=>now(),
            ]);
            return;
        }
        try {
            Cache::lock('wallet-stripe-charge:'.$id, 90)->block(10, function () use ($id) {
                $charge = $this->gateway->charge($id);
                $this->recordCharge($charge);
                $memberships = Payment::where('charge_id', $id)->where('source_type', 'membership')->get();
                $savedDispute = Payment::where('charge_id', $id)->get()->first(fn ($p) => !empty($p->processor_adjustment['dispute_id']));
                Cache::lock('stripe-refund:'.$id, 90)->block(10, function () use ($id, $charge, $memberships, $savedDispute) {
                    foreach (\App\Models\PaymentRefund::where('charge_id', $id)->get() as $refund) {
                        app(PaymentRefundService::class)->sync($refund, $charge);
                    }
                    $disputeId = $savedDispute?->processor_adjustment['dispute_id'] ?? null;
                    $dispute = ($disputeId || ($charge['disputed'] ?? false)) ? $this->gateway->dispute($id, $disputeId) : null;
                    abort_if(($charge['disputed'] ?? false) && !$dispute, 409, 'Stripe dispute evidence is incomplete.');
                    app(BusinessWalletProcessor::class)->reconcile($charge, $dispute);
                });
            });
        } catch (\Throwable $e) {
            DB::table('stripe_wallet_charges')->updateOrInsert(['charge_id'=>$id], [
                'next_check_at'=>now()->addMinutes(30), 'error_code'=>'lookup_failed', 'updated_at'=>now(),
            ]);
            throw $e;
        }
    }

    public function syncPayout(string $id): void
    {
        Cache::lock('wallet-stripe-payout:'.$id, 180)->block(10, function () use ($id) {
            // Fetch current state: delayed/out-of-order webhook payloads cannot restore a failed payout.
            $this->recordPayout($this->gateway->payout($id));
        });
    }

    public function recordPayout(array $payout): void
    {
        abort_if(config('preview.workspace') && ($payout['livemode'] ?? false), 409, 'Live Stripe data is not accepted.');
        if (!($payout['automatic'] ?? false) || ($payout['type'] ?? '') !== 'bank_account') return;
        $id = $payout['id'];
        $reconciled = ($payout['reconciliation_status'] ?? '') === 'completed';
        $old = DB::table('stripe_wallet_payouts')->where('payout_id', $id)->first();
        $arrival = isset($payout['arrival_date']) ? CarbonImmutable::createFromTimestampUTC($payout['arrival_date'])->setTimezone(config('app.timezone')) : null;
        $created = CarbonImmutable::createFromTimestampUTC($payout['created'])->setTimezone(config('app.timezone'));
        $paid = null;
        if ($payout['status'] === 'paid' && empty($payout['reversed_by'])) {
            // Historical backfill uses Stripe's arrival date; a tracked delayed payout
            // is credited when we first observe success, never into a closed earlier month.
            $paid = $old?->status === 'paid' && $old->paid_at ? $old->paid_at
                : ($old ? now() : ($arrival ?? $created)->max($created)->min(now()));
        }
        // Save failure/status changes even if transaction pagination later fails.
        DB::transaction(function () use ($payout, $id, $old, $created, $arrival, $paid) {
            $charges = DB::table('stripe_wallet_payout_items')->where('payout_id', $id)->pluck('charge_id')->all();
            $this->lockWallets($charges);
            DB::table('stripe_wallet_payouts')->updateOrInsert(['payout_id'=>$id], [
                'automatic'=>true, 'currency'=>strtoupper($payout['currency']),
                'status'=>empty($payout['reversed_by']) ? $payout['status'] : 'failed',
                'reconciliation_status'=>$payout['reconciliation_status'] ?? 'in_progress',
                'payout_created_at'=>$created, 'arrival_at'=>$arrival, 'paid_at'=>$paid,
                'checked_at'=>now(), 'updated_at'=>now(),
            ] + ($old ? [] : ['created_at'=>now()]));
        });
        if (!$reconciled || ($old?->transactions_synced_at && (int)($old->items_version ?? 1) >= 2)) return;
        $items = [];
        foreach ($this->gateway->transactions($id) as $bt) {
            $source = $bt['source'] ?? '';
            $source = is_array($source) ? ($source['id'] ?? '') : $source;
            if (!is_string($source) || $source === '') continue;
            abort_unless(strtoupper($bt['currency']) === strtoupper($payout['currency']), 409, 'Payout transaction currency mismatch.');
            $items[] = ['payout_id'=>$id, 'balance_transaction_id'=>$bt['id'], 'charge_id'=>$source, 'currency'=>strtoupper($bt['currency'])];
        }
        // Publish the completed relation atomically after ALL pages have been read.
        DB::transaction(function () use ($id, $items) {
            $this->lockWallets(array_column($items, 'charge_id'));
            foreach (array_chunk($items, 500) as $chunk) DB::table('stripe_wallet_payout_items')->insertOrIgnore($chunk);
            DB::table('stripe_wallet_payouts')->where('payout_id', $id)->update(['transactions_synced_at'=>now(), 'items_version'=>2]);
        });
        foreach (DB::table('stripe_reversal_movements')->whereIn('id',array_column($items,'balance_transaction_id'))->distinct()->pluck('charge_id') as $charge) {
            app(StripeReversalMovements::class)->post($charge);
        }
        foreach (Payment::whereIn('charge_id',array_column($items,'charge_id'))->get()->pluck('financial_context.business_id')->filter()->unique() as $business) {
            SystemFeeCollections::schedule((int)$business);
        }
    }

    public function reconcile(int $limit = 100): array
    {
        $chargeIds = Payment::where(fn ($q) => $q
            ->whereIn('id', BusinessWalletEntry::where('stripe_settlement_required', true)->select('payment_id'))
            ->orWhere(fn ($q) => $q->where('method','online')->where('processing_cost->status','confirmed')))
            ->whereNotNull('charge_id')->select('charge_id')->distinct()->pluck('charge_id');
        foreach ($chargeIds as $id) DB::table('stripe_wallet_charges')->insertOrIgnore([
            'charge_id'=>$id, 'created_at'=>now(), 'updated_at'=>now(),
        ]);
        $due = DB::table('stripe_wallet_charges')->whereIn('charge_id', $chargeIds)
            ->where(fn ($q) => $q->whereNull('next_check_at')->orWhere('next_check_at','<=',now()))
            ->orderBy('next_check_at')->orderBy('charge_id')->limit($limit)->pluck('charge_id');
        $result = ['charges'=>0, 'payouts'=>0, 'errors'=>0];
        foreach ($due as $id) {
            try { $this->syncCharge($id); $result['charges']++; }
            catch (\Throwable $e) { report($e); $result['errors']++; }
        }
        $since = Payment::whereIn('charge_id', $chargeIds)->min('created_at');
        if ($since) {
            // Paging from the earliest ledger receipt also discovers historical and
            // failed/replaced payouts. Store identities only, never pooled amounts.
            foreach ($this->gateway->payouts(CarbonImmutable::parse($since)->subDays(14)->timestamp) as $payout) {
                try {
                    $this->syncPayout($payout['id']);
                    $result['payouts']++;
                } catch (\Throwable $e) { report($e); $result['errors']++; }
            }
        }
        return $result;
    }

    public function paymentStates(array $ids): array
    {
        if (!$ids) return [];
        $rows = DB::table('payments as p')->leftJoin('stripe_wallet_charges as c', 'c.charge_id', '=', 'p.charge_id')
            ->whereIn('p.id', $ids)->select('p.id', 'p.charge_id', 'c.balance_transaction_id', 'c.currency', 'c.status', 'c.available_on', 'c.checked_at', 'c.error_code')->get();
        $payouts = DB::table('stripe_wallet_payout_items as i')->join('stripe_wallet_payouts as po', 'po.payout_id', '=', 'i.payout_id')
            ->whereIn('i.charge_id', $rows->pluck('charge_id')->filter())->where('po.automatic', true)
            ->whereColumn('i.currency','po.currency')->where('po.reconciliation_status','completed')->whereNotNull('po.transactions_synced_at')
            ->orderByDesc('po.payout_created_at')->get(['i.charge_id', 'i.balance_transaction_id', 'po.payout_id', 'po.status', 'po.paid_at', 'po.arrival_at', 'po.currency']);
        $states = [];
        foreach ($rows as $row) {
            $matches = $payouts->where('charge_id', $row->charge_id)->where('balance_transaction_id', $row->balance_transaction_id)->where('currency', $row->currency);
            $po = $matches->first(fn ($p) => $p->status === 'paid' && $p->paid_at && CarbonImmutable::parse($p->paid_at)->lte(now())) ?? $matches->first();
            $ready = $row->status === 'available' && $po?->status === 'paid' && $po->paid_at && CarbonImmutable::parse($po->paid_at)->lte(now());
            $label = $ready ? 'Cleared for payout' : match (true) {
                $po && in_array($po->status, ['failed','canceled'], true) => 'Transfer delayed',
                $po && in_array($po->status, ['pending','in_transit'], true) => 'Transfer in progress',
                $row->status === 'available' => 'Awaiting Wednesday payout',
                $row->status === 'pending' => 'Under process',
                default => 'Awaiting Stripe confirmation',
            };
            $states[$row->id] = ['balance_transaction_id'=>$row->balance_transaction_id, 'currency'=>$row->currency, 'status'=>$label, 'balance_status'=>$row->status ?? 'unknown',
                'available_on'=>$row->available_on ? CarbonImmutable::parse($row->available_on)->utc()->toIso8601String() : null,
                'checked_at'=>$row->checked_at ? CarbonImmutable::parse($row->checked_at)->utc()->toIso8601String() : null,
                'sync_delayed'=>(bool)$row->error_code, 'payout_status'=>$po?->status, 'payout_id'=>$po?->payout_id,
                'released_at'=>$ready ? CarbonImmutable::parse($po->paid_at)->utc()->toIso8601String() : null];
        }
        return $states;
    }

    public static function recordBankProof(string $payout, $received, iterable $items): void
    {
        DB::table('stripe_wallet_payouts')->insertOrIgnore([
            'payout_id'=>$payout,'automatic'=>true,'currency'=>'AUD','status'=>'paid','reconciliation_status'=>'completed',
            'payout_created_at'=>$received,'arrival_at'=>$received,'paid_at'=>$received,'checked_at'=>now(),
            'transactions_synced_at'=>now(),'items_version'=>1,'created_at'=>now(),'updated_at'=>now(),
        ]);
        foreach ($items as $item) {
            $source=$item['source'] ?? '';
            if (!$source || empty($item['id'])) continue;
            DB::table('stripe_wallet_payout_items')->insertOrIgnore(['payout_id'=>$payout,'balance_transaction_id'=>$item['id'],'charge_id'=>$source,'currency'=>'AUD']);
            if (str_starts_with($source,'ch_')) DB::table('stripe_wallet_charges')->insertOrIgnore([
                'charge_id'=>$source,'balance_transaction_id'=>$item['id'],'currency'=>'AUD','status'=>'available',
                'available_on'=>$received,'checked_at'=>now(),'created_at'=>now(),'updated_at'=>now(),
            ]);
        }
    }

    public static function movementsReleased($movements): bool
    {
        if ($movements->isEmpty()) return false;
        return $movements->every(fn ($m) => $m->wise_deposit_id !== null || DB::table('stripe_wallet_payout_items as i')
            ->join('stripe_wallet_payouts as p','p.payout_id','=','i.payout_id')
            ->where('i.balance_transaction_id',$m->id)->where('i.currency',$m->currency)
            ->whereColumn('p.currency','i.currency')->where('p.automatic',true)->where('p.status','paid')
            ->where('p.reconciliation_status','completed')->whereNotNull('p.transactions_synced_at')
            ->where('p.paid_at','<=',now())->exists());
    }

    public function forecast(BusinessWallet $wallet, $cutoff): array
    {
        $groups = $wallet->entries()->processingAt($cutoff)->where('stripe_settlement_required', true)
            ->whereNotIn('type',['booking_credit_payment','booking_credit_return'])
            ->whereNotNull('payment_id')->selectRaw('payment_id, SUM(amount_minor) AS amount')->groupBy('payment_id')->get();
        $states = $this->paymentStates($groups->pluck('payment_id')->all());
        return $this->forecastAmounts($groups->mapWithKeys(fn ($g) => [$g->payment_id => (int)$g->amount])->all(), $states);
    }

    public function forecastAmounts(array $amounts, array $states): array
    {
        $zone = config('business_wallet.stripe_payout_timezone', 'UTC');
        $today = CarbonImmutable::now($zone)->startOfDay();
        $next = $today->dayOfWeek === CarbonImmutable::WEDNESDAY ? $today : $today->next(CarbonImmutable::WEDNESDAY);
        $amount = 0; $unknown = 0; $transfer = 0;
        foreach ($amounts as $id => $value) {
            $net = max(0, (int)$value);
            $state = $states[$id] ?? [];
            if (in_array($state['payout_status'] ?? '', ['pending','in_transit'], true)) { $transfer += $net; continue; }
            if (!empty($state['sync_delayed']) || empty($state['available_on'])) { $unknown += $net; continue; }
            if (CarbonImmutable::parse($state['available_on'])->setTimezone($zone)->startOfDay()->lte($next)) $amount += $net;
        }
        return ['next_wednesday'=>$next->toDateString(), 'next_wednesday_minor'=>$amount,
            'availability_unconfirmed_minor'=>$unknown, 'stripe_transfer_minor'=>$transfer, 'payout_schedule_timezone'=>$zone];
    }
}
