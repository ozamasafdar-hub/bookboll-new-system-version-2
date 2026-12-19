<?php

namespace App\Console\Commands;

use App\Models\{Booking, Business, Listing, User, Venue};
use App\Services\{NotificationAudience, NotificationOutbox, NotificationTransport};
use Illuminate\Console\Command;
use Illuminate\Support\Facades\{DB, Http, Mail, Notification};
use Illuminate\Support\Str;

/** Operates only on its own transaction's QA rows. Never drain the real queue here. */
final class VerifyNotificationDelivery extends Command
{
    protected $signature = 'preview:verify-notifications';
    protected $description = 'Check notification isolation and recovery on rollback fixtures';

    public function handle(): int
    {
        if (!config('preview.enabled') || !config('preview.workspace') ||
            config('database.connections.mysql.database') !== 'bookboll_preview') return self::FAILURE;
        Http::preventStrayRequests();
        Notification::fake();
        Mail::fake();
        $level = DB::transactionLevel();
        DB::beginTransaction();
        try {
            $check = function ($condition, $label) {
                if (!$condition) throw new \RuntimeException('Notification check failed for '.$label);
            };
            $user = User::withoutEvents(fn()=>User::forceCreate(['name'=>'Notification QA','email'=>'qa-'.Str::uuid().'@example.com',
                'password'=>bcrypt(Str::random(40)),'status'=>'active']));
            $business = Business::withoutEvents(fn()=>Business::create(['name'=>'QA notifications','username'=>'notify-'.Str::lower(Str::random(10)),
                'owner_id'=>$user->id,'status'=>'active','notification_templates'=>['remind_before_days'=>0.125,
                    'events'=>['booking_reminder'=>['client'=>['email'=>['on'=>true]]]]]]));
            $v = Venue::withoutEvents(fn()=>Venue::forceCreate(['name'=>'QA notification court','status'=>'active','business_id'=>$business->id,
                'owner_user_id'=>$user->id,'operator_type'=>'provider','currency_override'=>'QAR','timezone_override'=>'Asia/Qatar']));
            $li = Listing::withoutEvents(fn()=>Listing::forceCreate(['name'=>'Notification court','venue_id'=>$v->id,'status'=>'active',
                'base_price'=>100,'capacity'=>4,'slot_duration'=>60,'payment_options'=>[]]));
            $b = Booking::withoutEvents(fn()=>Booking::forceCreate(['user_id'=>$user->id,'venue_id'=>$v->id,'listing_id'=>$li->id,
                'date'=>now()->addWeek()->toDateString(),'start_time'=>'12:00','end_time'=>'13:00','duration'=>1,
                'status'=>'confirmed','subtotal'=>100,'total_price'=>100,'currency'=>'QAR']));
            $outbox = app(NotificationOutbox::class);
            $rows = fn ($event) => DB::table(NotificationOutbox::TABLE)->where('source','booking')->where('source_id',$b->id)
                ->where('event',$event)->where('channel','email')->where('recipient_id',$user->id);
            $outbox->booking($b,'booking_confirmation');
            $outbox->booking($b,'booking_confirmation');
            $outbox->booking($b,'booking_reminder');
            $confirm = $rows('booking_confirmation');
            $reminder = $rows('booking_reminder');
            $check($confirm->count()===1,'duplicate prevention');
            $check((int)$reminder->value('due_at')===\Carbon\Carbon::parse($b->date.' 09:00','Asia/Qatar')->timestamp,'local lead time');
            $outbox->attempt($reminder->value('id'));
            $check($reminder->value('state')==='pending','early reminder');
            $mock = new class extends NotificationTransport {
                public int $calls = 0;
                public function send(object $row, array $context): string {
                    return ++$this->calls === 1 ? 'retry' : 'preview';
                }
            };
            $test = new NotificationOutbox(app(NotificationAudience::class),$mock);
            $test->attempt($confirm->value('id'));
            $test->attempt($confirm->value('id'));
            $check($confirm->value('state')==='retry' && $mock->calls===1,'backoff');
            $confirm->update(['due_at'=>now()->timestamp]);
            $test->attempt($confirm->value('id'));
            $test->attempt($confirm->value('id'));
            $check($confirm->value('state')==='preview' && $mock->calls===2,'retry once');
            User::whereKey($user->id)->update(['status'=>'inactive']);
            $b->notification_revision=(string)Str::uuid();
            $outbox->booking($b,'booking_changed');
            $check(!$rows('booking_changed')->exists(),'inactive account');
            User::whereKey($user->id)->update(['status'=>'active']);
            // Deliver a real revision to a simulated transport that loses its
            // acknowledgement. Repeated workers must leave it for review.
            Booking::whereKey($b->id)->update(['notification_revision'=>$b->notification_revision]);
            $outbox->booking($b,'booking_changed');
            $change = $rows('booking_changed');
            $lost = new class extends NotificationTransport {
                public int $calls = 0;
                public function send(object $row, array $context): string {
                    $this->calls++;
                    throw new \RuntimeException('Missing acknowledgement');
                }
            };
            $worker = new NotificationOutbox(app(NotificationAudience::class),$lost);
            $worker->attempt($change->value('id'));
            $worker->attempt($change->value('id'));
            $check($change->value('state')==='uncertain' && $lost->calls===1,'uncertain handoff');
            Booking::whereKey($b->id)->update(['status'=>'cancelled']);
            $reminder->update(['due_at'=>now()->timestamp]);
            $outbox->attempt($reminder->value('id'));
            $check($reminder->value('state')==='suppressed','cancelled reminder');
            $outbox->booking($b->fresh(),'booking_cancelled');
            $cancel = $rows('booking_cancelled');
            $outbox->attempt($cancel->value('id'));
            $check($cancel->value('state')==='preview','preview transport');
            $this->info('Notification delivery checks passed. Duplicate, schedule, retry, uncertain handoff, access, cancellation and outbound isolation verified.');
            return self::SUCCESS;
        } finally {
            DB::rollBack($level);
        }
    }
}
