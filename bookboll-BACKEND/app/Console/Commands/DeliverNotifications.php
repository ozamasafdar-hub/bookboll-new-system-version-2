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
            // Artisan callers may supply a numeric ID directly. ctype_digit treats small integers as ASCII.
            if (!ctype_digit((string)$retry) || !DB::table(NotificationOutbox::TABLE)->where('id',$retry)
                ->where('state','failed')->where('recoveries','<',3)
                ->where(fn($q)=>$q->where('channel','prepare')->orWhereNotIn('event',
                    \App\Services\DeliveryOperations::events(\App\Services\DeliveryOperations::paused())))
                ->update(['state'=>'retry','due_at'=>now()->timestamp,
                    'attempts'=>0,'recoveries'=>DB::raw('recoveries + 1'),'reason'=>'operator_retry','updated_at'=>now()])) {
                $this->error('Verify the failure, category and retry limit. Verify uncertain outcomes separately.');
                return self::FAILURE;
            }
            $outbox->attempt((int)$retry);
            return self::SUCCESS;
        }
        if (now()->minute % 15 === 0) {
            rescue(fn()=>\App\Services\PlatformActions::remind());
            \App\Services\ServiceNotices::scan();
        }
        $outbox->run(max(1,min(500,(int)$this->option('limit'))));
        return self::SUCCESS;
    }
}
