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
            $this->payoutChecks($business,$user,$check);
            $this->info('Notification delivery checks passed. Duplicate, schedule, retry, uncertain handoff, access, cancellation and outbound isolation verified.');
            return self::SUCCESS;
        } finally {
            DB::rollBack($level);
        }
    }

    /** Exercise the real state machine with deterministic sandbox responses.
     * All rows, including treasury postings, are in the outer rollback transaction.
     */
    private function payoutChecks(Business $business, User $owner, callable $check): void
    {
        $owner->assignRole(\Spatie\Permission\Models\Role::findOrCreate('provider_admin','web'));
        \App\Models\BusinessMembership::create(['business_id'=>$business->id,'user_id'=>$owner->id,
            'role'=>'owner','scope'=>'all','status'=>'active']);
        $ledger=app(\App\Services\BusinessWalletLedger::class);
        $w=$ledger->wallet($business->id,'AUD');
        $bank=['country'=>'AU','account'=>'12345678','holder'=>'QA Notification','routing'=>'062000'];
        $w->update(['bank_details'=>$bank,'auto_payout'=>true]);
        $gateway=new class extends \App\Services\WiseProviderGateway {
            public string $state='processing';
            public int $created=0;
            public function guard(\App\Models\ProviderWiseTransfer $t): void
            {
                if (!$t->payout->sandbox_only) throw new \LogicException('Unexpected real payout');
            }
            protected function request(string $method,string $path,array $body=[],bool $pdf=false,bool $setup=false,bool $empty=false)
            {
                if ($method==='POST' && $path==='accounts') {
                    $this->created++;
                    return ['id'=>912345678];
                }
                if ($method!=='GET' || $path!=='accounts/912345678') throw new \LogicException('Unexpected Wise request');
                return ['id'=>912345678,'profileId'=>1,'currency'=>'AUD','active'=>true,'isInternal'=>false,
                    'details'=>['accountNumber'=>'12345678','bsbCode'=>'062000'],'name'=>['fullName'=>'QA Notification']];
            }
            public function configured():bool {return true;}
            public function providerStatus(\App\Models\ProviderWiseTransfer $t):array {return ['status'=>$this->state];}
            public function returnEvidence(\App\Models\ProviderWiseTransfer $t):array {
                return ['unfunded'=>$this->state==='cancelled','debit_confirmed'=>true,'returned_minor'=>9800];
            }
        };
        app(\App\Services\BookbollTreasury::class)->account('wise_sandbox');
        $service=new \App\Services\ProviderWisePayouts($gateway,$ledger);
        $reports=app(\App\Services\ProviderWalletReport::class);
        $month=\Carbon\CarbonImmutable::now($w->timezone)->startOfMonth()->subMonth();
        foreach ([0,15] as $offset) {
            $start=$month->addDays($offset);
            $end=$offset ? $month->endOfMonth() : $month->addDays(14)->endOfDay();
            if ($offset===0) $ledger->entry($w,'qa-notify-'.Str::uuid(),'opening',10000,$start->addDay());
            $p=$w->payouts()->create(['cycle'=>$month->format('Y-m'),'period_start'=>$start->toDateString(),
                'period_end'=>$end->toDateString(),'amount_minor'=>10000,'bank_snapshot'=>$bank,'sandbox_only'=>true,
                'statement_snapshot'=>$reports->snapshot($w,$end->utc(),10000,null,$start->toDateString())]);
            $check($reports->payout($w,$p)['total']===10000,'payout snapshot');
            $t=$p->wiseTransfer()->create(['profile_id'=>1,'balance_id'=>1,'request_key'=>Str::uuid(),
                'debit_minor'=>10000,'fee_minor'=>200,'target_minor'=>9800,'bank_snapshot'=>$bank,
                'status'=>'processing','submitted_at'=>now(),'created_by'=>$owner->id]);
            $check($gateway->recipient($t)===912345678 && $gateway->created===1,'new and reused Wise recipients');
            \App\Services\PayoutNotifications::changed($p);
            $delivery=fn($event)=>DB::table(NotificationOutbox::TABLE)->where('source','payout')
                ->where('source_id',$p->id)->where('event','payout_'.$event)->where('recipient_id',$owner->id);
            $check($delivery('approved')->count()===1,'payout approval');
            foreach ($offset ? ['outgoing_payment_sent'=>'sent','bounced_back'=>'bounced','funds_refunded'=>'returned'] : ['cancelled'=>'cancelled'] as $state=>$event) {
                $gateway->state=$state;
                $service->refresh($t);
                $service->refresh($t);
                $row=$delivery($event)->sole();
                app(NotificationOutbox::class)->attempt($row->id);
                $check($delivery($event)->value('state')==='preview','payout '.$event);
            }
            app(NotificationOutbox::class)->attempt($delivery('approved')->value('id'));
            $check($delivery('approved')->value('state')==='suppressed','stale payout email');
        }
        $check((int)$w->entries()->where('type','payout_return')->sum('amount_minor')===9800,'single return');
        $this->info('Payout notification rehearsal passed. Both periods, new/reused recipients, cancellation, sent, bounce, partial return and duplicate status checks with simulated responses.');
    }
}
