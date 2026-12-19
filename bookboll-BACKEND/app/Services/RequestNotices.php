<?php

namespace App\Services;

use App\Models\{Business, BusinessMembership, User, Venue};
use App\Support\{AdminAlerts, ApprovalReview};
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class RequestNotices
{
    public const TITLES = ['staff_submission'=>'Platform review','team_invite'=>'Team invitation','access_changed'=>'Your access changed',
        'review_approved'=>'Approved','review_changes'=>'Changes requested'];

    public static function pending(User $user, string $type, int $id): bool
    {
        if (!in_array($type,['business','venue','listing','program'],true) || $user->status!==User::ACTIVE) return false;
        $item=ApprovalReview::model($type)::find($id);
        if (!$item) return false;
        try { ApprovalReview::authorize($user,$item); }
        catch (HttpException) { return false; }
        if ($item instanceof Business) return $item->status===Business::STATUS_PENDING &&
            !DB::table('approval_decisions')->where(['entity_type'=>$type,'entity_id'=>$id,'review_version'=>ApprovalReview::version($item)])->exists();
        return $item->approval_status==='pending' || !empty($item->pending_content);
    }

    public static function venue(Venue $venue): void
    {
        if (!$venue->isDirty('approval_status') || $venue->approval_status!=='pending') return;
        AdminAlerts::toPlatform('approval','info','Venue awaiting review',$venue->name??'',
            '/approvals?type=venue&review='.$venue->id,$venue->country_id);
    }

    public static function decision(int $id): void
    {
        $d=DB::table('approval_decisions')->find($id);
        $owner=Business::find($d->business_id)?->owner_id;
        if (!$owner) return;
        $event=$d->decision==='approved'?'review_approved':'review_changes';
        app(NotificationOutbox::class)->service($event,'approval_decision',$id,'1',$owner,$d->business_id);
        // Listing and program handlers already add a bell item.
        if (in_array($d->entity_type,['business','venue'],true)) {
            AdminAlerts::toUser($owner,'approval',$event==='review_approved'?'ok':'warn',
                ucfirst($d->entity_type).' · '.self::TITLES[$event],str($d->reason??'')->limit(120)->toString(),
                $d->entity_type==='business'?'/settings':'/listings?type=venue');
        }
    }

    public static function resolve(object $row): ?array
    {
        if ($row->event==='staff_submission') return PlatformActions::message($row);
        $user=User::find($row->recipient_id);
        if (!$user || $user->status!==User::ACTIVE || !ServiceNotices::valid($user->email)) return null;
        $subject=self::TITLES[$row->event];
        $url=rtrim(config('app.admin_url'),'/');
        if ($row->event==='access_changed') {
            $body='Your Bookboll permissions have changed. Sign in to check your access. Contact your administrator if this was unexpected.';
            $url.='/login';
        } else {
            $business=Business::find($row->business_id);
            if (!$business) return null;
            if ($row->event==='team_invite') {
                if (!BusinessMembership::where(['business_id'=>$business->id,'user_id'=>$user->id,'status'=>BusinessMembership::STATUS_ACTIVE])->exists()) return null;
                $body='You’ve been invited to manage '.$business->name.'. Choose Forgot password and enter this email address to set up access.';
                $url.='/login';
            } else {
                $d=DB::table('approval_decisions')->where('business_id',$business->id)->find($row->source_id);
                if (!$d || (int)$business->owner_id!==$user->id || DB::table('approval_decisions')
                    ->where(['entity_type'=>$d->entity_type,'entity_id'=>$d->entity_id])->where('id','>',$d->id)->exists()) return null;
                $item=ApprovalReview::model($d->entity_type)::find($d->entity_id);
                if (!$item || (int)($item instanceof Business?$item->id:ApprovalReview::venue($item)?->business_id)!==$business->id) return null;
                $body=ucfirst($d->entity_type).' · '.($item->name?:$business->name)."\n".($d->decision==='approved'?'Your submission was approved.':$d->reason);
                $url.=$d->entity_type==='business'?'/settings':'/listings?type='.$d->entity_type;
            }
        }
        return ['service'=>true,'to'=>$user->email,'subject'=>$subject,'body'=>$body."\n\n".$url];
    }
}
