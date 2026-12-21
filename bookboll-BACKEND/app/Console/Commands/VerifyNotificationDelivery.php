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
            // Roll back all controls with the QA fixtures, even when preview has paused a category.
            DB::table('notification_controls')->where('paused',true)->update(['paused'=>false]);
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
            $check(!in_array('retry',\App\Services\DeliveryOperations::actions($change->first()),true),'uncertain retry blocked');
            $confirm->update(['state'=>'failed']);
            $check(\App\Services\DeliveryOperations::actions($confirm->first())===['retry'],'definite failure recovery');
            DB::table('notification_controls')->where('category','bookings')->update(['paused'=>true]);
            $confirm->update(['state'=>'retry','attempts'=>0]);
            $test->attempt($confirm->value('id'));
            $check($mock->calls===2 && $confirm->value('state')==='pending','category paused');
            DB::table('notification_controls')->where('category','bookings')->update(['paused'=>false]);
            $test->attempt($confirm->value('id'));
            $check($mock->calls===3 && $confirm->value('state')==='preview','category resumed');
            Booking::whereKey($b->id)->update(['status'=>'cancelled']);
            $reminder->update(['due_at'=>now()->timestamp]);
            $outbox->attempt($reminder->value('id'));
            $check($reminder->value('state')==='suppressed','cancelled reminder');
            $outbox->booking($b->fresh(),'booking_cancelled');
            $cancel = $rows('booking_cancelled');
            $outbox->attempt($cancel->value('id'));
            $check($cancel->value('state')==='preview','preview transport');
            $this->serviceChecks($b,$user,$v,$check);
            self::requestChecks($business,$user,$check);
            self::eventChecks($check);
            $this->info('Team permission changes, approval decisions and elapsed host credit release passed.');
            $this->info('Delivery controls and isolated email capture passed. Event notices passed. Private invitations, decisions, waitlist, reminder changes and cancellation verified.');
            // An in-memory role exercises the read projection without granting anyone access.
            $reviewer=new User();
            $reviewer->status=User::ACTIVE;
            $reviewer->setRelation('roles',new \Illuminate\Database\Eloquent\Collection([
                new \Spatie\Permission\Models\Role(['name'=>'super_admin','guard_name'=>'web']),
            ]));
            // New businesses have no approval task. Listings still require review.
            $li->forceFill(['approval_status'=>'pending','submitted_at'=>now()->subDays(3)])->saveQuietly();
            $contains=static fn($type,$id)=>collect(\App\Services\PlatformActions::queue($reviewer)['items'])
                ->contains(fn($r)=>$r['type']===$type && $r['id']===$id);
            $check(!$contains('business',$business->id) && $contains('listing',$li->id),'listing-only staff reviews');
            $li->forceFill(['approval_status'=>'approved'])->saveQuietly();
            $check(!$contains('business',$business->id) && !$contains('listing',$li->id),'resolved staff reviews');
            $this->payoutChecks($business,$user,$check,$contains);
            $this->info('Staff queue checks passed for signups, listings, pending payout and processing transitions.');
            self::rolloutChecks($check);
            $this->info('Six category rollout and rollback checks passed.');
            $this->info('Notification delivery checks passed. Duplicate, schedule, retry, uncertain handoff, access, cancellation and outbound isolation verified.');
            return self::SUCCESS;
        } finally {
            DB::rollBack($level);
        }
    }

    public static function rolloutChecks(callable $check): void
    {
        $controls=DB::table('notification_controls');
        $events=['bookings'=>'booking_reminder','memberships'=>'member_started','events'=>'event_confirmed',
            'refunds'=>'refund_sent','team'=>'team_invite','payouts'=>'payout_ready'];
        $out=app(NotificationOutbox::class);
        $key=Str::random(20);
        foreach ($events as $category=>$event) {
            $out->service($event,'gate_check',0,$key,null,null);
            $check(\App\Services\DeliveryOperations::category($event)===$category,'routing for '.$category);
        }
        $rows=DB::table(NotificationOutbox::TABLE)->where(['source'=>'gate_check','revision'=>$key]);
        $check($rows->count()===count($events),'one probe per category');
        // Within the surrounding rollback only. Never run the worker on the shared queue.
        $controls->update(['paused'=>true]);
        foreach ($events as $category=>$enabled) {
            $control=(clone $controls)->where('category',$category);
            $control->update(['paused'=>false]);
            $check(array_values(array_diff(array_keys($events),\App\Services\DeliveryOperations::paused()))===[$category],
                'only '.$category.' enabled');
            foreach ((clone $rows)->where('event','!=',$enabled)->pluck('id') as $id) $out->attempt($id);
            $control->update(['paused'=>true]);
        }
        $check($rows->where(['state'=>'pending','attempts'=>0,'reason'=>'category_paused'])->count()===count($events),
            'all paused messages held without handoff');
    }

    public static function requestChecks(Business $business, User $owner, callable $check): void
    {
        $outbox=app(NotificationOutbox::class);
        $staff=User::withoutEvents(fn()=>User::forceCreate(['name'=>'Invite QA','email'=>'qa-'.Str::uuid().'@example.com',
            'password'=>bcrypt(Str::random(40)),'status'=>'active']));
        $membership=\App\Models\BusinessMembership::create(['business_id'=>$business->id,'user_id'=>$staff->id,
            'role'=>'staff','scope'=>'all','status'=>'active','version'=>1,'created_by'=>$owner->id]);
        $row=fn($event,$id)=>DB::table(NotificationOutbox::TABLE)->where('business_id',$business->id)
            ->where('event',$event)->where('source_id',$id);
        $invite=fn($revision)=>$outbox->service('team_invite','team_access',$staff->id,$revision,$staff->id,$business->id);
        $invite('1');
        $invite('1');
        $q=$row('team_invite',$staff->id);
        $message=\App\Services\RequestNotices::resolve($q->sole());
        $check($message['to']===$staff->email && str_ends_with($message['body'],'/login'),'team invitation destination');
        $outbox->attempt($q->value('id'));
        $check($q->value('state')==='preview','one invitation');
        $invite('2');
        $membership->update(['status'=>'revoked','revoked_at'=>now()]);
        $again=$q->where('revision','2');
        $outbox->attempt($again->value('id'));
        $check($again->value('state')==='suppressed','revoked invitation');

        $venue=Venue::withoutEvents(fn()=>Venue::forceCreate(['name'=>'QA review venue','status'=>'active','business_id'=>$business->id,
            'owner_user_id'=>$owner->id,'approval_status'=>'approved']));
        $listing=Listing::withoutEvents(fn()=>Listing::forceCreate(['name'=>'QA review listing','venue_id'=>$venue->id,
            'status'=>'active','base_price'=>100,'capacity'=>4,'slot_duration'=>60,'payment_options'=>[]]));
        $decision=function($status) use($business,$owner,$listing){
            $id=DB::table('approval_decisions')->insertGetId(['business_id'=>$business->id,'entity_type'=>'listing',
                'entity_id'=>$listing->id,'review_version'=>hash('sha256',Str::random(32)),'decision'=>$status,
                'reason'=>'QA review','actor_id'=>$owner->id,'reviewed'=>'{}','created_at'=>now()]);
            \App\Services\RequestNotices::decision($id);
            return $id;
        };
        $first=$row('review_changes',$decision('changes_requested'));
        $latest=$row('review_approved',$decision('approved'));
        $outbox->attempt($first->value('id'));
        $check($first->value('state')==='suppressed','superseded decision');
        $message=\App\Services\RequestNotices::resolve($latest->sole());
        $check($message['to']===$owner->email && str_ends_with($message['body'],'/listings?type=venue'),'current approval destination');
        $outbox->attempt($latest->value('id'));
        $check($latest->value('state')==='preview','approval to current owner');
        $stale=$row('review_changes',$decision('changes_requested'));
        $business->forceFill(['owner_id'=>null])->saveQuietly();
        $outbox->attempt($stale->value('id'));
        $check($stale->value('state')==='suppressed','previous owner excluded');
        $business->forceFill(['owner_id'=>$owner->id])->saveQuietly();
    }

    // A synthetic settlement with a short real wait tests the clock without changing preview time.
    private static function hostReleaseCheck($host,$player,$game,$join,callable $check): void
    {
        $key='qa'.Str::lower(Str::random(12));
        $p=\App\Models\Payment::withoutEvents(fn()=>\App\Models\Payment::forceCreate([
            'payment_id'=>$key,'user_id'=>$player->id,'type'=>'full','method'=>'online','status'=>'paid','amount'=>10,
            'currency'=>'AUD','paid_at'=>now()->subDays(5),'charge_id'=>'ch_'.$key,
            'processing_cost'=>['status'=>'confirmed','settlement_currency'=>'AUD','balance_transaction_id'=>'txn_'.$key]]));
        $account=app(\App\Services\BookbollTreasury::class)->account('wise_sandbox');
        DB::table('stripe_wallet_payouts')->insert(['payout_id'=>$key,'automatic'=>true,'currency'=>'AUD','status'=>'paid',
            'reconciliation_status'=>'completed','transactions_synced_at'=>now(),'payout_created_at'=>now()->subDay(),'checked_at'=>now()]);
        DB::table('stripe_wallet_payout_items')->insert(['payout_id'=>$key,'balance_transaction_id'=>'txn_'.$key,'charge_id'=>'ch_'.$key,'currency'=>'AUD']);
        DB::table('bookboll_wise_deposits')->insert(['account_id'=>$account->id,'wise_reference'=>$key,'stripe_payout'=>$key,
            'wise_balance'=>'qa','received_minor'=>1000,'company_minor'=>100,'received_at'=>now()->subMinute()]);
        $past=$game->replicate();
        $past->forceFill(['uuid'=>(string)Str::uuid(),'game_date'=>now()->subDays(4)->toDateString()])->saveQuietly();
        $seat=$join->replicate();
        $seat->forceFill(['uuid'=>(string)Str::uuid(),'game_id'=>$past->id,'payment_status'=>'paid'])->saveQuietly();
        $credit=\App\Models\CustomerBookingCredit::create(['user_id'=>$host->id,'payment_id'=>$p->id,'game_id'=>$past->id,
            'request_id'=>$seat->id,'source_type'=>'event_earnings','currency'=>'AUD','amount_minor'=>900,'available_at'=>now()->addSeconds(2)]);
        \App\Services\EventNotices::earned($credit);
        \App\Services\EventNotices::earned($credit);
        $row=DB::table(NotificationOutbox::TABLE)->where('source','event_credit')->where('source_id',$credit->id);
        $id=$row->sole()->id;
        $outbox=app(NotificationOutbox::class);
        $outbox->attempt($id);
        $visible=fn()=>collect(\App\Services\EventNotices::inbox($host))->where('event','event_earnings')->count();
        $check($row->value('state')==='pending' && !$visible(),'no premature host credit');
        sleep(2);
        $outbox->attempt($id);
        $outbox->attempt($id);
        $message=\App\Services\EventNotices::resolve($row->sole());
        $check($row->value('state')==='preview' && $row->value('attempts')==1 && $visible()===1
            && $message['to']===$host->email && str_ends_with($message['body'],'/my-credit-wallet'),'one cleared host credit alert');
    }

    public static function eventChecks(callable $check): void
    {
        $account=fn()=>User::withoutEvents(fn()=>User::forceCreate(['name'=>'Event QA','uuid'=>(string)Str::uuid(),
            'email'=>'qa-'.Str::uuid().'@example.com','password'=>bcrypt(Str::random(40)),'status'=>'active']));
        [$host,$player,$second,$waiting]=[$account(),$account(),$account(),$account()];
        $g=\App\Models\HostedGame::forceCreate(['uuid'=>(string)Str::uuid(),'host_customer_id'=>$host->uuid,
            'title'=>'Roster QA','sport'=>'Badminton','currency'=>'QAR','game_date'=>now()->addDays(4)->toDateString(),
            'start_time'=>'10:00','end_time'=>'11:00','status'=>'open','max_players'=>2,'published_at'=>now(),
            'payment_mode'=>'full_online','payment_model_version'=>2,'payment_policy'=>['online_minor'=>10000]]);
        $links=app(\App\Services\GamePlayerLinks::class);
        $inbox=fn($user)=>collect(\App\Services\EventNotices::inbox($user))->keyBy('event');
        $row=fn($user,$event)=>DB::table(NotificationOutbox::TABLE)->where('recipient_id',$user->id)->where('event',$event);
        $token=$links->settings($host,$g->uuid,['auto_approve'=>false])->getData(true)['data']['token'];
        $check($links->preview($g->uuid,$token)->getStatusCode()===200,'signed out invitation');
        $links->join($player,$g->uuid,$token,false);
        $links->join($player,$g->uuid,$token,false);
        $check($row($host,'event_request')->count()===1 && $inbox($host)['event_request']['action'],'one host action');
        $check($inbox($player)->has('event_pending') && !$inbox($second)->count(),'player isolation');
        $request=\App\Models\GameJoinRequest::where('game_id',$g->id)->firstOrFail();
        $links->decide($host,$request,'accepted');
        try {
            $links->decide($host,$request,'accepted');
            $check(false,'duplicate decision');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $check($e->getStatusCode()===409,'duplicate approval rejected');
        }
        $check(!$inbox($host)->has('event_request') && $row($player,'event_confirmed')->count()===1,'approval closes action');
        $delivery=$row($player,'event_confirmed')->first();
        $message=\App\Services\EventNotices::resolve($delivery);
        $check($message && !str_contains(json_encode($message),$token),'private link omitted');
        $capture=new \Illuminate\Mail\Transport\ArrayTransport();
        $mail=new \Illuminate\Mail\Mailer('capture',app('view'),$capture);
        $mail->raw($message['body'],fn($m)=>$m->from('capture@example.com')->to($message['to'])->subject($message['subject']));
        $sent=$capture->messages()->sole()->getOriginalMessage();
        $check($sent->getTo()[0]->getAddress()===$player->email && str_contains($sent->getTextBody(),'/games/'.$g->uuid)
            && !str_contains($sent->getTextBody(),$token),'isolated email capture');
        app(NotificationOutbox::class)->attempt($delivery->id);
        $check($row($player,'event_confirmed')->value('state')==='preview','confirmation isolated');
        self::hostReleaseCheck($host,$player,$g,$request,$check);
        $links->settings($host,$g->uuid,['auto_approve'=>true]);
        $links->join($second,$g->uuid,$token,true);
        $check($inbox($second)->has('event_confirmed') && $inbox($host)->has('event_joined'),'auto acceptance');
        $g->update(['start_time'=>'10:30']);
        $check($inbox($second)->has('event_changed') && $row($player,'event_reminder')->count()===2,'time change');
        $check(!\App\Services\EventNotices::resolve($row($player,'event_reminder')->orderBy('id')->first()),'old reminder retired');
        $wait=\App\Models\GameJoinRequest::create(['game_id'=>$g->id,'joiner_customer_id'=>$waiting->uuid,
            'status'=>'waitlisted','joiner_name'=>'Waiting QA','payment_status'=>'awaiting_payment']);
        $check($inbox($waiting)->has('event_waitlist'),'waitlist');
        $links->decide($host,$request,'rejected');
        app(\App\Services\EventJoinPaymentService::class)->promoteWaitlist($g->id);
        $check($inbox($waiting)['event_offer']['action'] && $inbox($player)->has('event_removed'),'offer after removal');
        $wait->refresh()->update(['seat_reserved_until'=>now()->subMinute()]);
        $check(!$inbox($waiting)->has('event_offer'),'expired offer');
        $wait->update(['status'=>'cancelled','refund_state'=>'waitlist_offer_expired']);
        $check($inbox($waiting)->has('event_expired'),'expired notice');
        $g->update(['status'=>'cancelled']);
        $check($inbox($second)->has('event_cancelled') && $inbox($host)->has('event_cancelled')
            && !$inbox($player)->has('event_cancelled') && !$inbox($waiting)->has('event_cancelled'),'cancellation recipients');
    }

    private function serviceChecks(Booking $fixture, User $user, Venue $venue, callable $check): void
    {
        $out = app(NotificationOutbox::class);
        $delivery = app(\App\Services\DocumentDelivery::class);
        $rows = fn($source,$id,$event)=>DB::table(NotificationOutbox::TABLE)->where([
            'source'=>$source,'source_id'=>$id,'event'=>$event,'channel'=>'email','audience'=>'client',
        ]);
        $run = function ($q,$expected='preview') use ($out,$check) {
            $check($q->count()===1,'one '.$expected.' message');
            $row = $q->first();
            $out->attempt($row->id);
            $check(DB::table(NotificationOutbox::TABLE)->where('id',$row->id)->value('state')===$expected,$row->event.' '.$expected);
        };
        $intent = 'pi_qa_'.Str::random(16);
        foreach ([1,2] as $i) {
            $b = $fixture->replicate(['uuid','booking_id','notification_revision']);
            $b->uuid = (string)Str::uuid();
            $b->booking_id='QA-'.Str::random(10);
            $b->status='pending';
            $b->save();
            $request = $rows('booking',$b->id,'booking_requested');
            $request->update(['due_at'=>now()->timestamp]);
            if ($i===1) $run($request);
            $b->update(['status'=>'confirmed']);
            if ($i===2) $run($request,'suppressed');
            $p = \App\Models\Payment::withoutEvents(fn()=>\App\Models\Payment::create([
                'booking_id'=>$b->id,'user_id'=>$user->id,'currency'=>'QAR','date'=>now()->toDateString(),
                'type'=>'deposit','amount'=>40,'status'=>'paid','method'=>'online','payment_intent_id'=>$intent,
                'payment_id'=>'PAY-'.Str::random(12),
            ]));
            $delivery->prepare('payment',$p->id);
            $delivery->prepare('payment',$p->id);
            $check($rows('booking',$b->id,'booking_confirmation')->value('state')==='suppressed','confirmation bundled');
            if ($i===1) $doc = \App\Models\CustomerDocument::where(['kind'=>'payment','source_id'=>$p->id])->firstOrFail();
        }
        $bundle = \App\Services\ReceiptNotices::content($doc);
        $check(count($bundle['items'])===2 && str_contains($bundle['items'][0]['line'],'Balance due QAR 60.00'),'grouped deposit receipts');
        $html = view('documents.email',$bundle+['doc'=>$doc,'d'=>$doc->snapshot,'url'=>$doc->link(),'notice'=>null])->render();
        $check(substr_count($html,'/api/documents/')===2 && str_contains($html,'Bookings confirmed'),'linked email');
        $run($rows('document',$doc->id,'payment_receipt'));
        $later = $p->replicate(['payment_id','payment_intent_id']);
        $later->forceFill(['payment_id'=>'PAY-'.Str::random(12),'method'=>'cash','amount'=>60,'type'=>'remaining','status'=>'pending']);
        $later->saveQuietly();
        $item = \App\Models\BookingOnlineCollection::create(['uuid'=>Str::uuid(),'booking_id'=>$b->id,'source_payment_id'=>$later->id,
            'currency'=>'QAR','amount_minor'=>6000,'outstanding_minor'=>6000,'fee_minor'=>0,'fee_rate'=>0,'fee_source'=>'qa',
            'context'=>[],'status'=>'offered','expires_at'=>now()->addDay()]);
        $link = \App\Models\BookingPaymentLink::create(['actor_id'=>$user->id,'token_hash'=>hash('sha256',Str::random(32)),
            'token_encrypted'=>encrypt(Str::random(32),false),'collection_ids'=>[$item->id],'status'=>'offered','expires_at'=>now()->addDay()]);
        $item->update(['booking_payment_link_id'=>$link->id]);
        \App\Services\ServiceNotices::bookingLink($link,$b);
        $run($rows('booking_link',$link->id,'booking_payment'));
        $later->status='paid';
        $later->saveQuietly();
        $delivery->prepare('payment',$later->id);
        $cash = \App\Models\CustomerDocument::where(['kind'=>'payment','source_id'=>$later->id])->firstOrFail();
        $check(\App\Services\ReceiptNotices::content($cash)['title']==='Booking receipt','separate collection');
        $run($rows('document',$cash->id,'payment_receipt'));
        $link->update(['expires_at'=>now()->subMinute()]);
        $expired = $rows('booking_link',$link->id,'booking_link_expired');
        $expired->update(['due_at'=>now()->timestamp]);
        $run($expired,'suppressed');

        $program = \App\Models\ClassProgram::create(['name'=>'QA membership','venue_id'=>$venue->id,'owner_user_id'=>(string)$user->id,
            'mapped_owner_user_id'=>$user->id,'status'=>'active','currency'=>'QAR','monthly_price'=>100,'billing_interval'=>'monthly']);
        $m = \App\Models\ProviderMember::create(['program_id'=>$program->id,'name'=>'Notification QA','email'=>$user->email,
            'currency'=>'QAR','starts_on'=>today()->subMonth()->toDateString(),'created_at'=>now()->subWeek(),
            'next_due_on'=>today('Asia/Qatar')->addDay()->toDateString(),'billing_interval'=>'monthly','agreed_fee'=>100,'status'=>'active','created_by'=>$user->id]);
        $notice = fn($event)=>$rows('member_access',$m->id,'member_'.$event);
        $run($notice('started'));
        \App\Services\ServiceNotices::schedule($m);
        \App\Services\ServiceNotices::schedule($m);
        $check(str_contains(\App\Services\ServiceNotices::resolve($notice('renewal')->first())['body'],'Manual payment due'),'manual reminder');
        $m->update(['status'=>'paused']);
        $run($notice('renewal'),'suppressed');
        $run($notice('paused'));
        $m->update(['status'=>'active']);
        $run($notice('restored'));
        $m->update(['ends_on'=>today('Asia/Qatar')->toDateString()]);
        \App\Services\ServiceNotices::endsAfterPeriod($m);
        \App\Services\ServiceNotices::endsAfterPeriod($m);
        $scheduled = $notice('cancelling');
        $body = \App\Services\ServiceNotices::resolve($scheduled->first())['body'];
        $check(str_contains($body,'Access through') && !str_contains($body,'payment due'),'manual cancellation');
        $run($scheduled);
        $m->update(['ends_on'=>null]);
        $contract = \App\Models\MembershipCollection::create(['reference'=>Str::uuid(),'member_id'=>$m->id,'customer_id'=>$user->id,
            'program_id'=>$program->id,'title'=>$program->name,'channel'=>'marketplace','currency'=>'QAR','amount_minor'=>10000,
            'interval'=>'monthly','terms'=>['sale_quote'=>['timezone'=>'Asia/Qatar']],'status'=>'subscribed',
            'billing_state'=>['status'=>'trialing','period_end'=>now()->addDay()->timestamp]]);
        $m->update(['automatic_contract_id'=>$contract->id]);
        \App\Services\ServiceNotices::schedule($m);
        $check(str_contains(\App\Services\ServiceNotices::resolve($notice('trial')->first())['body'],'Next automatic payment'),'automatic trial');
        $run($notice('trial'));
        $contract->update(['billing_state'=>['status'=>'past_due','latest_invoice'=>'in_qa']]);
        $run($notice('failed'));
        $contract->update(['billing_state'=>['status'=>'active','period_end'=>now()->addDay()->timestamp,'cancel_at'=>now()->addDay()->timestamp]]);
        $run($notice('cancelling')->where('state','pending'));
        $m->update(['status'=>'cancelled']);
        $run($notice('cancelled'));
        $offline = $m->replicate(['automatic_contract_id','ends_on','next_due_on']);
        $offline->status='active';
        $offline->ends_on=today('Asia/Qatar')->addWeek()->toDateString();
        $offline->save();
        $charge=$offline->charges()->create(['period_start'=>$offline->starts_on,'period_end'=>$offline->ends_on,
            'amount'=>100,'currency'=>'QAR','due_on'=>today()->toDateString()]);
        $order = \App\Models\MembershipCollection::create(['reference'=>Str::uuid(),'member_id'=>$offline->id,'charge_id'=>$charge->id,
            'program_id'=>$program->id,'title'=>$program->name,'channel'=>'dashboard','currency'=>'QAR','amount_minor'=>10000,
            'interval'=>'monthly','terms'=>[],'status'=>'open','expires_at'=>now()->addDay()]);
        \App\Services\ServiceNotices::memberLink($order);
        $run($rows('member_link',$order->id,'member_payment'));
        $order->update(['status'=>'expired','expires_at'=>now()->subMinute()]);
        $expiry=$rows('member_link',$order->id,'member_link_expired');
        $expiry->update(['due_at'=>now()->timestamp]);
        $run($expiry);
        $receipt=$offline->payments()->create(['request_id'=>Str::uuid(),'charge_id'=>$charge->id,'amount'=>100,
            'method'=>'cash','paid_on'=>today()->toDateString(),'recorded_by'=>$user->id]);
        $delivery->prepare('member',$receipt->id);
        $doc=\App\Models\CustomerDocument::where(['kind'=>'member','source_id'=>$receipt->id])->firstOrFail();
        $check(\App\Services\ReceiptNotices::content($doc)['title']==='Membership confirmed · Receipt','offline enrolment receipt');
        $run($rows('document',$doc->id,'membership_receipt'));
        $offline->update(['ends_on'=>today('Asia/Qatar')->subDay()->toDateString()]);
        \App\Services\ServiceNotices::schedule($offline);
        $run($rows('member_access',$offline->id,'member_expired'));
        $this->info('Booking and membership notification checks passed. Linked receipts, balance, schedule, cancellation and recovery verified.');
    }

    /** Exercise the real state machine with deterministic sandbox responses.
     * All rows, including treasury postings, are in the outer rollback transaction.
     */
    private function payoutChecks(Business $business, User $owner, callable $check, callable $contains): void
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
            $check($contains('payout',$p->id),'pending payout action');
            $t=$p->wiseTransfer()->create(['profile_id'=>1,'balance_id'=>1,'request_key'=>Str::uuid(),
                'debit_minor'=>10000,'fee_minor'=>200,'target_minor'=>9800,'bank_snapshot'=>$bank,
                'status'=>'processing','submitted_at'=>now(),'created_by'=>$owner->id]);
            $check(!$contains('payout',$p->id),'submitted payout leaves approval queue');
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
