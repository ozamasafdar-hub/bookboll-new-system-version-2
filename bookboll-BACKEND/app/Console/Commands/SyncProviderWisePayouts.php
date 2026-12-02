<?php
namespace App\Console\Commands;

use App\Models\ProviderWiseTransfer;
use App\Services\ProviderWisePayouts;
use Illuminate\Console\Command;

class SyncProviderWisePayouts extends Command
{
    protected $signature = 'business-wallets:sync-wise {--limit=20}';
    protected $description = 'Refresh submitted provider Wise sandbox transfers; never creates or funds a transfer';

    public function handle(ProviderWisePayouts $service): int
    {
        if (!config('preview.workspace')) return 0;
        $rows = ProviderWiseTransfer::whereNotNull('external_id')->whereNotNull('submitted_at')
            ->where(fn($q)=>$q->whereNull('resolved_at')->orWhere(fn($q)=>$q->where('status','returned')->where('resolved_at','>=',now()->subDays(30))))
            ->orderBy('synced_at')->limit(max(1,min(100,(int)$this->option('limit'))))->get();
        foreach ($rows as $row) {
            try { $service->refresh($row); }
            catch (\Throwable $e) { $row->update(['synced_at'=>now()]); $this->warn('Wise status pending for payout '.$row->payout_id); }
        }
        $company = \App\Models\BookbollTreasuryTransfer::whereHas('account',fn($q)=>$q->where('mode','wise_sandbox'))
            ->whereNotNull('external_id')->where(fn($q)=>$q->whereIn('status',['processing','sent','bounced_back','needs_review'])
                ->orWhere(fn($q)=>$q->where('status','refunded')->where('updated_at','>=',now()->subDays(30))))
            ->orderBy('updated_at')->limit(max(1,min(100,(int)$this->option('limit'))))->get();
        foreach ($company as $row) {
            try { app(\App\Services\BookbollTreasury::class)->refresh($row); }
            catch (\Throwable $e) { $this->warn('Wise status pending for company transfer '.$row->id); }
            $row->touch();
        }
        return 0;
    }
}
