<?php

namespace App\Services;

use App\Models\BusinessWalletEntry;
use App\Models\BusinessWalletPayout;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/** Display-only directory totals. Payout approval and dispatch use the ledger. */
class BusinessWalletDirectory
{
    public function summaries(Collection $wallets, $cutoff = null): Collection
    {
        if ($wallets->isEmpty()) return collect();
        $cutoff = CarbonImmutable::parse($cutoff ?? now())->setTimezone(config('app.timezone'));
        $ids = $wallets->modelKeys();
        $released = BusinessWalletEntry::whereIn('wallet_id', $ids)->releasedBy($cutoff)->select('id');
        $totals = BusinessWalletEntry::whereIn('wallet_id', $ids)->select('wallet_id')
            ->selectRaw('COALESCE(SUM(amount_minor),0) AS total_minor,
                COALESCE(SUM(CASE WHEN id IN ('.$released->toSql().') THEN amount_minor ELSE 0 END),0) AS eligible_minor', $released->getBindings())
            ->selectRaw("MAX(CASE WHEN JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.settlement_version')) = '2' THEN 1 ELSE 0 END) AS settlement_basis")
            ->groupBy('wallet_id')->get()->keyBy('wallet_id');
        $reserved = BusinessWalletPayout::whereIn('wallet_id', $ids)->where('status', 'pending')
            ->select('wallet_id')->selectRaw('SUM(amount_minor) AS reserved_minor')->groupBy('wallet_id')->get()->keyBy('wallet_id');

        return $wallets->mapWithKeys(function ($wallet) use ($totals, $reserved) {
            $row = $totals->get($wallet->id);
            $eligible = (int)($row?->eligible_minor ?? 0);
            $pending = (int)($reserved->get($wallet->id)?->reserved_minor ?? 0);
            return [$wallet->id => [
                'basis' => $row?->settlement_basis ? 'stripe_settlement' : 'original_records',
                'balances' => [
                    'month_end_minor' => max(0, $eligible - $pending),
                    'under_process_minor' => max(0, (int)($row?->total_minor ?? 0) - $eligible),
                    'awaiting_payout_minor' => $pending,
                ],
            ]];
        });
    }
}
