<?php

namespace App\Console\Commands;

use App\Services\NotificationOutbox;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class DeliverNotifications extends Command
{
    protected $signature = 'notifications:deliver {--limit=100} {--retry-failed= : ID of a definitively failed delivery}';
    protected $description = 'Process due service messages without repeating business operations';

    public function handle(NotificationOutbox $outbox): int
    {
        if (($retry = $this->option('retry-failed')) !== null) {
            if (!ctype_digit($retry) || !DB::table(NotificationOutbox::TABLE)->where('id',$retry)
                ->where('state','failed')->update(['state'=>'retry','due_at'=>now()->timestamp,
                    'attempts'=>0,'reason'=>'operator_retry','updated_at'=>now()])) {
                $this->error('Only a failed delivery can be retried. Verify uncertain outcomes separately.');
                return self::FAILURE;
            }
            $outbox->attempt((int)$retry);
            return self::SUCCESS;
        }
        if (now()->minute % 15 === 0) \App\Services\ServiceNotices::scan();
        $outbox->run(max(1,min(500,(int)$this->option('limit'))));
        return self::SUCCESS;
    }
}
