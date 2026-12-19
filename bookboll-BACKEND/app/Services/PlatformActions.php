<?php

namespace App\Services;

use App\Events\AdminAppRefresh;
use App\Models\{Business, BusinessWalletPayout, ClassProgram, Listing, Setting, User, Venue};
use App\Notifications\AdminAlert;
use App\Support\{AccessScope, ApprovalReview, BusinessSupport, Capabilities as C};
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

/** The work list follows source records, independently of inbox read state. */
final class PlatformActions
{
    public const LABELS = [
        'business'=>'Business applications', 'venue'=>'Venues awaiting approval',
        'listing'=>'Listings awaiting approval', 'program'=>'Programs awaiting approval',
        'payout'=>'Payout requests', 'transfer'=>'Transfers to review',
    ];
    public const OPTIONAL = [
        'signup'=>'New business signups', 'listing'=>'Listings awaiting approval',
        'program'=>'Programs awaiting approval', 'venue'=>'Venues awaiting approval',
    ];
    public const SETTING = 'staff_alert_channels';

    public static function routes(): array
    {
        $saved=json_decode(Setting::where('key',self::SETTING)->value('value') ?? '{}',true);
        return array_replace(array_fill_keys(array_keys(self::OPTIONAL),true),array_intersect_key($saved ?: [],self::OPTIONAL));
    }

    public static function types(User $user): array
    {
        if ($user->status!==User::ACTIVE || !AccessScope::isPlatform($user) || BusinessSupport::session()) return [];
        $types=[];
        if ($user->hasCapability(C::APPROVE_LISTINGS)) {
            if (AccessScope::isGlobal($user)) $types[]='business';
            array_push($types,'venue','listing','program');
        }
        if (PayoutNotifications::approver($user)) array_push($types,'payout','transfer');
        return $types;
    }

    public static function preferences(User $u): array
    {
        $inbox=$emails=[];
        $types=self::types($u);
        $channels=$types ? self::routes() : [];
        foreach (self::OPTIONAL as $key=>$label) {
            if (!in_array($key==='signup'?'business':$key,$types,true)) continue;
            $inbox['platform_'.$key]=$label;
            if ($channels[$key] && $u->email_verified_at && ServiceNotices::valid($u->email)) $emails['email_platform_'.$key]=$label;
        }
        return [$inbox,$emails];
    }

    public static function wants(User $u,string $key,bool $email=false): bool
    {
        $prefs=$u->notification_preferences ?? [];
        $enabled=$prefs['platform_'.$key] ?? ($key==='signup' ? ($prefs['platform_provider']??true) : ($prefs['platform_approval']??true));
        return $enabled && (!$email || !empty($prefs['email_platform_'.$key]));
    }

    private static function pending($item): bool
    {
        if ($item instanceof Business) return $item->status===Business::STATUS_PENDING &&
            !DB::table('approval_decisions')->where(['entity_type'=>'business','entity_id'=>$item->id,'review_version'=>ApprovalReview::version($item)])->exists();
        return $item->approval_status==='pending' || (!($item instanceof Venue) && is_array($item->pending_content) && $item->pending_content!==[]);
    }

    private static function revision($item): string
    {
        return hash('sha256',json_encode([$item->getRawOriginal('submitted_at'),$item->approval_status,
            $item->pending_content,$item instanceof Business ? ApprovalReview::version($item) : null]));
    }

    public static function allowed(User $u,string $type,int $id,?string $revision=null): bool
    {
        if (!in_array($type,['business','venue','listing','program'],true) || !in_array($type,self::types($u),true)) return false;
        $item=ApprovalReview::model($type)::find($id);
        if (!$item || ($revision && self::revision($item)!==$revision)) return false;
        try { ApprovalReview::authorize($u,$item); }
        catch (\Symfony\Component\HttpKernel\Exception\HttpException) { return false; }
        return self::pending($item);
    }

    public static function queue(User $user): array
    {
        $types=self::types($user);
        $rows=[];
        $add=static function ($kind,$item,$business,$date,$link) use (&$rows) {
            $stamp=$date ? \Carbon\CarbonImmutable::parse($date) : null;
            $rows[]=['type'=>$kind,'id'=>$item->id,'business'=>$business ?: 'Bookboll',
                'name'=>$item instanceof BusinessWalletPayout ? '#'.$item->id : $item->name,
                'since'=>$stamp?->toIso8601String(),'overdue'=>$stamp?->lte(now()->subHours(48)) ?? false,'to'=>$link];
        };
        if (in_array('listing',$types,true)) {
            $venues=AccessScope::allowedVenueIds($user);
            foreach (['business'=>Business::class,'venue'=>Venue::class,'listing'=>Listing::class,'program'=>ClassProgram::class] as $kind=>$model) {
                if (!in_array($kind,$types,true)) continue;
                $q=$model::query();
                if ($kind!=='business') {
                    $q->select('id','name','approval_status','created_at','updated_at','submitted_at');
                    if ($kind==='venue') $q->addSelect('business_id');
                    else $q->addSelect('venue_id','pending_content');
                }
                if ($kind==='business') $q->where('status',Business::STATUS_PENDING);
                else {
                    if ($venues!==null) $q->whereIn($kind==='venue'?'id':'venue_id',$venues);
                    $q->where(function ($q) use ($kind) {
                        $q->where('approval_status','pending');
                        if ($kind!=='venue') $q->orWhereNotNull('pending_content');
                    });
                    if ($kind!=='venue') $q->with('venue:id,business_id');
                }
                $items=$q->get()->filter(fn($i)=>self::pending($i));
                if ($items->isEmpty()) continue;
                $ids=$items->map(fn($i)=>ApprovalReview::venue($i)?->business_id)->filter()->unique();
                $businesses=Business::whereIn('id',$ids)->pluck('name','id');
                foreach ($items as $item) {
                    $business=$kind==='business' ? $item->name : $businesses->get(ApprovalReview::venue($item)?->business_id);
                    $date=$kind==='business' ? $item->created_at : ($item->submitted_at ??
                        ($item->approval_status==='pending' ? $item->created_at : $item->updated_at));
                    $add($kind,$item,$business,$date ?? $item->created_at ?? $item->updated_at,"/approvals?type=$kind&review=".$item->id);
                }
            }
        }
        if (in_array('payout',$types,true)) {
            $exceptions=['failed','needs_review','return_pending','awaiting_funding'];
            $requests=BusinessWalletPayout::select('id','wallet_id','status','created_at')->with([
                'wallet:id,business_id','wallet.business:id,name','wiseTransfer:id,payout_id,status,resolved_at,submitted_at,history',
            ])->where(function ($q) use ($exceptions) {
                $q->where('status','pending')->orWhereHas('wiseTransfer',fn($t)=>$t->whereIn('status',$exceptions)->whereNull('resolved_at'));
            })->get();
            foreach ($requests as $p) {
                $t=$p->wiseTransfer;
                $issue=$t && !$t->resolved_at && in_array($t->status,$exceptions,true);
                if (!$p->wallet || (!$issue && ($t?->submitted_at || ($t && $t->status!=='quoted')))) continue;
                // A sync updates updated_at even when Wise reports the same state.
                $since=$p->created_at;
                if ($issue) {
                    $transition=collect($t->history ?? [])->last(fn($h)=>($h['status']??null)===$t->status);
                    $since=$transition['at'] ?? $t->submitted_at ?? $since;
                }
                $add($issue?'transfer':'payout',$p,$p->wallet->business?->name,$since,
                    '/payment-setup?payouts=1&business='.$p->wallet->business_id.'&wallet='.$p->wallet_id.'&reviewPayout='.$p->id);
            }
        }
        usort($rows,fn($a,$b)=>[$a['since'],$a['id']]<=>[$b['since'],$b['id']]);
        return ['counts'=>array_replace(array_fill_keys($types,0),array_count_values(array_column($rows,'type'))),'items'=>$rows];
    }

    public static function submission(string $type,int $id): void
    {
        $item=ApprovalReview::model($type)::find($id);
        if (!$item || !self::pending($item)) return;
        $revision=self::revision($item);
        $key=$type==='business'?'signup':$type;
        $link="/approvals?type=$type&review=$id";
        $email=self::routes()[$key];
        foreach (User::whereHas('roles',fn($q)=>$q->whereIn('name',C::platformRoles()))->where('status',User::ACTIVE)->get() as $user) {
            if (!self::wants($user,$key) || !self::allowed($user,$type,$id,$revision)) continue;
            $alert=new AdminAlert($type==='business'?'provider':'approval','info',self::OPTIONAL[$key],$item->name ?? '',$link);
            self::bell($user,"$type/$id/$revision",$alert->toArray($user)+['staff_revision'=>$revision]);
            if ($email && self::wants($user,$key,true) && $user->email_verified_at && ServiceNotices::valid($user->email)) {
                app(NotificationOutbox::class)->staff($type,$id,$revision,$user->id);
            }
        }
    }

    public static function message(object $row): ?array
    {
        $u=User::find($row->recipient_id);
        $type=$row->source;
        $key=$type==='business'?'signup':$type;
        if (!$u || !$u->email_verified_at || !ServiceNotices::valid($u->email) ||
            !self::wants($u,$key,true) || !(self::routes()[$key]??false) ||
            !self::allowed($u,$type,$row->source_id,$row->revision)) return null;
        $url=rtrim(config('app.admin_url'),'/')."/approvals?type=$type&review=".$row->source_id;
        return ['service'=>true,'to'=>$u->email,'subject'=>self::OPTIONAL[$key],
            'body'=>self::OPTIONAL[$key]." · #".$row->source_id."\n\nReview in Bookboll\n".$url];
    }

    // One reminder per reviewer per UTC day, independent of read state and retries.
    public static function remind(): void
    {
        $day=now('UTC')->toDateString();
        foreach (User::whereHas('roles',fn($q)=>$q->whereIn('name',C::platformRoles()))->where('status',User::ACTIVE)->get() as $user) {
            if (!self::types($user) || DB::table('notifications')->where('id',self::bellId($user,"due/$day"))->exists()) continue;
            foreach (self::queue($user)['items'] as $row) {
                if (!$row['overdue']) continue;
                $alert=new AdminAlert('approval','warn','Reviews overdue','Waiting over 48 hours','/notifications?tab=operations');
                self::bell($user,"due/$day",$alert->toArray($user)+['staff_due'=>$day]);
                break;
            }
        }
    }

    private static function bellId(User $u,string $key): string
    {
        return (string)Uuid::uuid5(Uuid::NAMESPACE_URL,'bookboll/staff/'.$key.'/'.$u->id);
    }

    private static function bell(User $u,string $key,array $data): void
    {
        $added=DB::table('notifications')->insertOrIgnore([
            'id'=>self::bellId($u,$key),'type'=>AdminAlert::class,'notifiable_type'=>$u->getMorphClass(),'notifiable_id'=>$u->id,
            'data'=>json_encode($data,JSON_THROW_ON_ERROR),'created_at'=>now(),'updated_at'=>now(),
        ]);
        if ($added) rescue(fn()=>broadcast(new AdminAppRefresh((int)$u->id,['reason'=>'notification'])));
    }
}
