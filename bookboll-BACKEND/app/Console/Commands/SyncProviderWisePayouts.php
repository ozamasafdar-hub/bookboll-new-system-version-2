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
            ->where(fn($q)=>$q->whereNull('sent_at')->orWhere('sent_at','>=',now()->subDays(30)))
            ->orderBy('synced_at')->limit(max(1,min(100,(int)$this->option('limit'))))->get();
        foreach ($rows as $row) {
            try { $service->refresh($row); }
            catch (\Throwable $e) { $row->update(['synced_at'=>now()]); $this->warn('Wise status pending for payout '.$row->payout_id); }
        }
        return 0;
    }
}
