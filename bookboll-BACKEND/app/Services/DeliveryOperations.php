<?php

namespace App\Services;

use App\Models\{Business,ClassProgram,CustomerCreditBankRefund,Listing,ProviderWiseTransfer,User,Venue};
use App\Support\{AccessScope,BusinessSupport,Capabilities as C};
use Illuminate\Support\Facades\{Cache,DB};

final class DeliveryOperations
{
    public const ATTENTION=['failed','bounced','uncertain'];
    public const LABELS=['bookings'=>'Bookings and receipts','memberships'=>'Memberships',
        'events'=>'Events','refunds'=>'Refunds and credit','payouts'=>'Payouts','team'=>'Team and approvals'];

    public static function operator(User $user): bool
    {
        return !BusinessSupport::session() && $user->status===User::ACTIVE
            && $user->hasRole('super_admin') && AccessScope::isGlobal($user);
    }

    public static function titles(): array
    {
        return NotificationOutbox::EVENTS + ServiceNotices::TITLES + EventNotices::TITLES
            + PayoutNotifications::TITLES + RefundNotifications::TITLES + RequestNotices::TITLES;
    }

    public static function category(string $event): string
    {
        return match(true) {
            isset(EventNotices::TITLES[$event])=>'events',
            isset(PayoutNotifications::TITLES[$event])=>'payouts',
            isset(RequestNotices::TITLES[$event])=>'team',
            str_starts_with($event,'member')=>'memberships',
            isset(RefundNotifications::TITLES[$event]) || str_starts_with($event,'refund_')=>'refunds',
            default=>'bookings',
        };
    }

    public static function events(array $categories): array
    {
        return array_values(array_filter(array_keys(self::titles()),fn($k)=>in_array(self::category($k),$categories,true)));
    }

    public static function paused(): array
    {
        return DB::table('notification_controls')->where('paused',true)->pluck('category')->all();
    }

    public static function scope(User $u)
    {
        abort_if(BusinessSupport::session() || $u->status!==User::ACTIVE,403);
        $q=DB::table(NotificationOutbox::TABLE)->whereIn('channel',['email','whatsapp']);
        if (self::operator($u)) return $q;
        if (AccessScope::isPlatform($u)) {
            return $q->where('recipient_id',$u->id)->where('audience','provider')->whereNull('business_id');
        }
        $biz=AccessScope::business($u);
        abort_unless($biz && NotificationTeam::belongs($u,$biz),403);
        $q->where('business_id',$biz->id);
        $categories=[];
        if ($u->hasCapability(C::VIEW_BOOKINGS)) $categories[]='bookings';
        if ($u->hasCapability(C::VIEW_SUBSCRIPTIONS)) $categories[]='memberships';
        if (PayoutNotifications::provider($u)) $categories[]='payouts';
        if (NotificationTeam::manages($u,C::MANAGE_TEAM)) $categories[]='team';
        else $q->where('recipient_id',$u->id)->where('audience','provider');
        if (!$u->hasCapability(C::VIEW_PAYMENTS)) $q->whereNotIn('event',['payment_receipt','membership_receipt','member_payment']);
        return $q->whereIn('event',self::events($categories));
    }

    public static function stamp(object $row): string
    {
        return hash('sha256',implode('|',[$row->id,$row->state,$row->attempts,$row->recoveries,$row->updated_at]));
    }

    public static function actions(object $row): array
    {
        return match($row->state) {
            'failed'=>$row->recoveries<3 ? ['retry'] : [],
            'accepted','uncertain'=>['delivered','bounced'],
            default=>[],
        };
    }

    public static function rows($rows,User $u): array
    {
        $operator=self::operator($u);
        $paused=self::paused();
        $titles=self::titles();
        return $rows->map(function($row) use($operator,$paused,$titles,$u) {
            $category=self::category($row->event);
            $held=in_array($category,$paused,true) && in_array($row->state,['pending','retry','failed'],true);
            $ref=str_replace('_',' ',ucfirst($row->source)).' #'.$row->source_id;
            $audience=$row->audience==='provider'?'Team':($category==='team'?'Account':'Customer');
            // The delivery captured an account ID, never an immutable contact address.
            $recipient=$row->recipient_id==$u->id?'You':$audience.($row->recipient_id?' ••'.substr((string)$row->recipient_id,-2):'');
            return [
                'id'=>$row->id,'reference'=>$ref,'category'=>$category,'label'=>$titles[$row->event]??'Service message',
                'recipient'=>$recipient,'channel'=>$row->channel,'state'=>$row->state,'paused'=>$held,
                'due'=>$row->due_at,'at'=>\Carbon\Carbon::parse($row->updated_at)->toIso8601String(),
                'attempts'=>$row->attempts,'recoveries'=>$row->recoveries,
                'version'=>self::stamp($row),'actions'=>$operator && !$held?self::actions($row):[],
                'reason'=>match($row->reason) {
                    'preparation_error'=>'Could not prepare this message.',
                    'worker_interrupted'=>'The delivery worker stopped.',
                    'operator_retry'=>'An operator requested another attempt.',
                    'temporary_rejection'=>'Temporary sender rejection.',
                    'retry_limit'=>'Automatic retries exhausted.',
                    'check_transport'=>'No reliable sender response.',
                    'ineligible_or_outdated'=>'Recipient or message no longer eligible.',
                    'sender_verified'=>'Checked against the sender’s record.',
                    default=>str_starts_with((string)$row->reason,'included_in_')?'Included with another message.':null,
                },
            ];
        })->values()->all();
    }

    // Only aggregate counts are cached. The wallet remains the source of truth.
    public static function issues(User $actor): array
    {
        abort_unless(self::operator($actor),403);
        $counts=Cache::remember('delivery-ops:v2:'.$actor->id,300,function() use($actor) {
            $late=now()->subHours(48);
            // Match the review queue. A routine edit must not restart the submission clock.
            $pending=Venue::where('approval_status','pending')
                ->whereRaw('COALESCE(submitted_at, created_at, updated_at) <= ?',[$late])->count()
                + Business::where('status',Business::STATUS_PENDING)->whereRaw('COALESCE(created_at, updated_at) <= ?',[$late])->get()
                    ->filter(fn($biz)=>RequestNotices::pending($actor,'business',$biz->id))->count();
            foreach ([Listing::class,ClassProgram::class] as $model) {
                $pending+=$model::whereRaw("COALESCE(submitted_at, CASE WHEN approval_status='pending' THEN created_at ELSE updated_at END, created_at) <= ?",[$late])
                    ->where(fn($q)=>$q->where('approval_status','pending')
                    ->orWhereJsonLength('pending_content','>',0))->count();
            }
            $pool=null;
            try {
                $report=app(CustomerCreditPoolReport::class)->show([],$actor);
                $pool=(int)($report['difference_minor'] || $report['activity_difference_minor'] || $report['pool']['unverified_reserves']);
            } catch (\Throwable $e) { report($e); }
            return [
                'payouts'=>ProviderWiseTransfer::whereIn('status',['failed','needs_review','return_pending'])->whereNull('resolved_at')->count(),
                'refunds'=>CustomerCreditBankRefund::whereIn('status',['unknown','requires_action'])->count(),
                'pool'=>$pool,'approvals'=>$pending,
            ];
        });
        $counts['messages']=DB::table(NotificationOutbox::TABLE)->whereIn('state',self::ATTENTION)
            ->where('channel','!=','prepare')->count();
        $counts['preparation']=DB::table(NotificationOutbox::TABLE)->whereIn('state',self::ATTENTION)->where('channel','prepare')->count();
        $counts['overdue']=DB::table(NotificationOutbox::TABLE)->whereIn('state',['pending','retry'])
            ->where('due_at','<',now()->subMinutes(15)->timestamp)->whereNotIn('event',self::events(self::paused()))->count();
        return $counts;
    }
}
