<?php

namespace App\Services;

use App\Models\{Booking,CustomerBookingCredit as Credit,GameJoinRequest as Join,HostedGame as Game,User};
use App\Support\{CustomerServiceTerms, Money};
use Illuminate\Support\Facades\DB;

/** IDs only in the outbox. Rebuild the message and recheck participation at read and delivery time. */
final class EventNotices
{
    public const TITLES = [
        'event_hosted'=>'Event published','event_request'=>'Player approval needed','event_joined'=>'Player confirmed',
        'event_pending'=>'Waiting for host approval','event_confirmed'=>'Your spot is confirmed',
        'event_declined'=>'Request declined','event_removed'=>'Your place was removed',
        'event_waitlist'=>'You’re on the waitlist','event_offer'=>'A spot is available',
        'event_payment'=>'Finish joining','event_expired'=>'Spot released',
        'event_left'=>'You left the event','event_departure'=>'Player left',
        'event_cancelled'=>'Event cancelled','event_changed'=>'Event updated',
        'event_reminder'=>'Event reminder','event_earnings'=>'Host credit available',
    ];
    private const FIELDS=['game_date','start_time','end_time','listing_id','location_id','custom_location_name'];

    private static function queue(string $event,Game $g,?Join $r,?string $uuid,string $version='1',?int $due=null): void
    {
        if (!$uuid || !$g->isPublished()) return;
        $id=User::where('uuid',$uuid)->value('id');
        if (!$id) return;
        app(NotificationOutbox::class)->service($event,$r?'event_player':'event_host',$r?->id??$g->id,$version,$id,null,$due);
    }

    private static function start(Game $g)
    {
        return app(EventJoinPaymentService::class)->startsAt($g);
    }

    private static function remind(Game $g,?Join $r): void
    {
        $start=self::start($g)->timestamp;
        if ($start-86400<=now()->timestamp) return;
        self::queue('event_reminder',$g,$r,$r?->joiner_customer_id??$g->host_customer_id,(string)$start,$start-86400);
    }

    public static function offer(Join $r): void
    {
        if ($r->seat_reserved_until) self::queue('event_offer',$r->game,$r,$r->joiner_customer_id,(string)$r->seat_reserved_until->timestamp);
    }

    public static function participant(Join $r): void
    {
        if (!$r->joiner_customer_id || !$r->isDirty(['status','seat_reserved_until','joiner_customer_id','payment_status'])) return;
        $g=$r->game;
        if (!$g || !$g->game_date || !$g->isPublished() || !EventJoinPaymentService::uses($g) || self::closed($g)) return;
        $who=$r->joiner_customer_id;
        $previous=$r->getRawOriginal('status');
        if ($r->status!=='payment_pending' && !$r->isDirty(['status','joiner_customer_id'])) return;
        switch ($r->status) {
            case 'pending':
                self::queue('event_pending',$g,$r,$who);
                self::queue('event_request',$g,$r,$g->host_customer_id);
                break;
            case 'accepted':
                self::queue('event_confirmed',$g,$r,$who);
                if ($previous!=='pending') self::queue('event_joined',$g,$r,$g->host_customer_id);
                self::remind($g,$r);
                break;
            case 'waitlisted':
                self::queue('event_waitlist',$g,$r,$who);
                break;
            case 'payment_pending':
                if ($r->payment_status==='pending' && $r->seat_reserved_until) {
                    self::queue('event_payment',$g,$r,$who,(string)$r->seat_reserved_until->timestamp,now()->timestamp+300);
                } elseif (!$r->seat_reserved_until && $previous==='payment_pending') {
                    self::queue('event_expired',$g,$r,$who,(string)$r->payment_id);
                }
                break;
            case 'rejected':
                self::queue($previous==='accepted'?'event_removed':'event_declined',$g,$r,$who);
                break;
            case 'cancelled':
                if ($r->refund_state==='waitlist_offer_expired') self::queue('event_expired',$g,$r,$who);
                elseif ($r->refund_state==='host_removed') self::queue('event_removed',$g,$r,$who);
                elseif ($r->refund_state!=='event_cancelled') {
                    self::queue('event_left',$g,$r,$who);
                    if (in_array($previous,['accepted','pending'],true)) self::queue('event_departure',$g,$r,$g->host_customer_id);
                }
                break;
        }
    }

    private static function closed(Game $g): bool
    {
        return $g->status==='cancelled' || $g->moderation_status==='removed';
    }

    private static function version(Game $g): string
    {
        return hash('sha256',json_encode($g->only(self::FIELDS)));
    }

    public static function event(Game $g): void
    {
        if (!$g->game_date || !$g->isPublished() || !EventJoinPaymentService::uses($g)) return;
        if ($g->isDirty('published_at') && !self::closed($g)) {
            self::queue('event_hosted',$g,null,$g->host_customer_id);
            self::remind($g,null);
            return;
        }
        $closed=self::closed($g);
        if (!$g->isDirty($closed?['status','moderation_status']:self::FIELDS)) return;
        $g=$g->fresh() ?? $g;
        if ($closed) self::queue('event_cancelled',$g,null,$g->host_customer_id);
        else self::remind($g,null);
        foreach ($g->joinRequests()->whereIn('status',['pending','accepted','payment_pending','waitlisted'])
            ->whereNotNull('joiner_customer_id')->get() as $r) {
            self::queue($closed?'event_cancelled':'event_changed',$g,$r,$r->joiner_customer_id,$closed?'1':self::version($g));
            if (!$closed && $r->status==='accepted') self::remind($g,$r);
        }
    }

    public static function earned(Credit $credit): void
    {
        if ($credit->source_type==='event_earnings' && $credit->game_id && $credit->available_at) {
            app(NotificationOutbox::class)->service('event_earnings','event_credit',$credit->id,'1',$credit->user_id,null,
                max(now()->timestamp,$credit->available_at->timestamp));
        }
    }

    public static function resolve(object $row,?User $viewer=null,?array $models=null): ?array
    {
        $user=$viewer??User::find($row->recipient_id);
        if (!$user || !$user->uuid || $user->id!==(int)$row->recipient_id || $user->status!==User::ACTIVE) return null;
        if (!$viewer && !ServiceNotices::valid($user->email)) return null;
        $event=$row->event;
        $r=$row->source==='event_player'?($models ? $models['players']->get($row->source_id) : Join::find($row->source_id)):null;
        $c=$row->source==='event_credit'?($models ? $models['credits']->get($row->source_id) : Credit::find($row->source_id)):null;
        $gameId=$row->source==='event_host'?$row->source_id:($r?->game_id??$c?->game_id);
        $g=$gameId?($models ? $models['games']->get($gameId) : Game::find($gameId)):null;
        if (!$g || !EventJoinPaymentService::uses($g) || !$g->game_date) return null;
        if ($row->source==='event_player' && !$r) return null;
        $host=!$r || in_array($event,['event_request','event_joined','event_departure'],true);
        if ($user->uuid!==($host?$g->host_customer_id:$r->joiner_customer_id)) return null;
        if ($event!=='event_cancelled' && self::closed($g)) return null;
        $start=self::start($g);
        $active=$start->isFuture();
        $status=$r?->status;
        $player=trim($r?->joiner_name??'') ?: 'A player';
        $link='/games/'.$g->uuid.($host?'/requests':'');
        $action=false;
        $body=null;
        $mode = $r && !$host ? CustomerServiceTerms::eventMode($r) : null;
        switch ($event) {
            case 'event_hosted':
                if ($active) $body='Invite players or manage your roster.';
                break;
            case 'event_request':
                if ($active && $status==='pending' && !$g->request_deadline?->isPast()) {
                    $body=$player.($r->host_added?' requested a no-payment spot.':' requested a spot.').' Review the request.';
                    $action=true;
                }
                break;
            case 'event_joined':
                if ($status==='accepted') $body=$player.' joined'.($r->host_added?' by invitation.':'.');
                break;
            case 'event_pending':
                if ($active && $status==='pending' && !$g->request_deadline?->isPast()) $body='The host will review your invitation. No payment is needed.';
                break;
            case 'event_confirmed':
                if ($status==='accepted') $body=$r->host_added?'You joined by invitation. No payment is needed.'
                    :($r->payment_status==='paid'?(($mode==='deposit'?'Deposit paid. Pay the rest on arrival. ':'Paid online. ').CustomerServiceTerms::event($g, $mode, $r)):'No payment is needed.');
                break;
            case 'event_waitlist':
                if ($active && $status==='waitlisted') $body='No payment taken. We’ll let you know when a spot opens.';
                break;
            case 'event_offer':
            case 'event_payment':
                $end=$r?->seat_reserved_until;
                if (!$active || $status!=='payment_pending' || !$end?->isFuture() || (string)$end->timestamp!==$row->revision
                    || ($event==='event_offer' && (empty($r->payment_snapshot['waitlist_offer']) || $r->payment_status!=='awaiting_payment'))
                    || ($event==='event_payment' && $r->payment_status!=='pending')) break;
                $body='Complete payment by '.$end->copy()->setTimezone($start->timezone)->format('j M, H:i T').'. Your place is held until then.';
                $action=true;
                break;
            case 'event_expired':
                if (($status==='cancelled' && $r->refund_state==='waitlist_offer_expired')
                    || ($status==='payment_pending' && !$r->seat_reserved_until && $row->revision===(string)$r->payment_id)) {
                    $body='The payment window closed. Check the event for available spots.';
                }
                break;
            case 'event_declined':
                if ($status==='rejected') $body='The host declined your invitation request. No payment was taken.';
                break;
            case 'event_removed':
                if (in_array($status,['rejected','cancelled'],true)) $body='The host removed your unpaid place.';
                break;
            case 'event_departure':
                if ($status==='cancelled') $body=$player.' withdrew. Check your roster.';
                break;
            case 'event_left':
                if ($status!=='cancelled') break;
                $paid=in_array($r->payment_status,['paid','refunded','refund_pending'],true);
                $body=!$paid?'No payment was taken.':($r->payment_status==='refunded'?'Check My Wallet for your refund.'
                    :($mode==='full_online'?'The refund deadline had passed.':'Deposits are non-refundable when you leave.'));
                if ($r->payment_status==='refund_pending') $body='Your refund is being processed. Check My Wallet for updates.';
                if (in_array($r->payment_status,['refunded','refund_pending'],true)) $link='/my-credit-wallet';
                break;
            case 'event_changed':
                if ($active && in_array($status,['pending','accepted','waitlisted','payment_pending'],true)
                    && self::version($g)===$row->revision) $body='Check the latest event details.';
                break;
            case 'event_cancelled':
                if (!self::closed($g)) break;
                if ($host) {
                    $booking=Booking::find($g->booking_id);
                    $body=$booking?->status==='cancelled'?'The venue booking was also cancelled.'
                        :($booking?'The venue booking is separate. Check its status in My bookings.':'Joining is closed.');
                    $link=$booking ? '/my-bookings?booking='.$booking->id : '/my-bookings?event='.$g->uuid;
                } else {
                    $paid=in_array($r->payment_status,['paid','refunded','refund_pending'],true);
                    $body=$paid?'Online payments, including deposits, are refundable. Check My Wallet for updates.':'Your place was cancelled. No payment was taken.';
                    $link=$paid?'/my-credit-wallet':'/games';
                }
                break;
            case 'event_reminder':
                if (!$active || (string)$start->timestamp!==$row->revision || (!$host && $status!=='accepted')
                    || !($user->notification_preferences[$host?'host_reminders':'event_reminders']??true)) break;
                $body=$host?'Check your roster before the event.':'Check the time and meeting place.';
                break;
            case 'event_earnings':
                if (!$c || $c->user_id!=$user->id || $c->source_type!=='event_earnings' || $c->blocked_at || $c->revoked_at) break;
                $wallet=app(CustomerBookingCredit::class);
                if (!$c->available_at || $c->amount_minor<=0 || !$c->payment || $c->payment->status!=='paid') break;
                if (!$wallet->ready($c)) return $viewer?null:['due'=>now()->addHours(3)->timestamp];
                $left=$wallet->nativeBreakdown($c)['remaining_minor'];
                if ($left<=0) break;
                $code=$c->native_currency?:$c->currency;
                $body=$code.' '.number_format(Money::toMajor($left,$code),Money::exponent($code)).' available for bookings. Host earnings stay in My Wallet.';
                $link='/my-credit-wallet';
                break;
        }
        if (!$body) return null;
        $title=self::TITLES[$event];
        $name=preg_replace('/[\r\n]+/',' ',(string)$g->title);
        $subject=$title.' · '.$name;
        if ($viewer) return ['game'=>$g->uuid,'request'=>$r?->uuid,'id'=>'event_'.$row->id,'action'=>$action,'link'=>$link,'title'=>$subject,'body'=>$body,
            'event'=>$event,'at'=>\Carbon\Carbon::parse($row->created_at)->setTimestamp(max(strtotime($row->created_at),$row->due_at))->toIso8601String()];
        $when=$start->format('D j M Y, H:i T');
        return ['service'=>true,'to'=>$user->email,'subject'=>$subject,
            'body'=>implode("\n\n",[$subject,$when,$body,rtrim(config('app.frontend_url'),'/').$link])];
    }

    public static function inbox(User $user): array
    {
        $rows=DB::table(NotificationOutbox::TABLE)->where('recipient_id',$user->id)
            ->whereIn('source',['event_host','event_player','event_credit'])
            ->where('due_at','<=',now()->timestamp)->where('due_at','>=',now()->subDays(30)->timestamp)
            ->orderByDesc('due_at')->orderByDesc('id')->limit(35)->get();
        if ($rows->isEmpty()) return [];
        $players=Join::with('payment:id,type,financial_context')->whereIn('id',$rows->where('source','event_player')->pluck('source_id'))->get()->keyBy('id');
        $credits=Credit::with('payment')->whereIn('id',$rows->where('source','event_credit')->pluck('source_id'))->get()->keyBy('id');
        $games=Game::with('eventVenue:id,timezone_override')->whereIn('id',$rows->where('source','event_host')->pluck('source_id')
            ->concat($players->pluck('game_id'))->concat($credits->pluck('game_id'))->unique())->get()->keyBy('id');
        foreach ($players as $player) $player->setRelation('game', $games->get($player->game_id));
        $models=compact('players','credits','games');
        return $rows->map(fn($row)=>self::resolve($row,$user,$models))->filter()->values()->all();
    }
}
