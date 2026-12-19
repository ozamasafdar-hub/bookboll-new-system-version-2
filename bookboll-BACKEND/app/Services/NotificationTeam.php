<?php

namespace App\Services;

use App\Models\{Booking,Business,User};
use App\Support\{AccessScope,Capabilities as C,ProviderNotifications,RoleGrantGuard};

final class NotificationTeam
{
    public const EVENTS = [
        'booking_confirmation'=>'booking_new', 'booking_cancelled'=>'booking_cancelled',
        'payment_receipt'=>'payment_received','booking_changed'=>null,'booking_reminder'=>null,
    ];

    public static function manages(User $u, string $cap): bool
    {
        return $u->hasCapability($cap) && !AccessScope::pinnedVenueIds($u)
            && !AccessScope::pinnedListingIds($u) && !AccessScope::pinnedProgramIds($u)
            && !in_array(RoleGrantGuard::primaryTeamRole($u),['provider_viewer','guard','platform_viewer','data_room'],true);
    }

    public static function members(Business $biz)
    {
        return User::with(['roles','activeBusinessMembership'])->where('status',User::ACTIVE)
            ->where(function ($q) use ($biz) {
                $q->whereHas('activeBusinessMembership',fn($m)=>$m->where('business_id',$biz->id));
                if ($biz->owner_id) $q->orWhere('id',$biz->owner_id)->orWhere('owner_user_id',$biz->owner_id);
            })->orderBy('name')->get()->filter(fn($u)=>self::belongs($u,$biz))->values();
    }

    public static function belongs(User $u, Business $biz): bool
    {
        if ($u->status !== User::ACTIVE || AccessScope::isPlatform($u)
            || (!AccessScope::isProviderScoped($u) && !$u->hasRole('provider_staff'))) return false;
        if ($u->activeBusinessMembership) return (int)$u->activeBusinessMembership->business_id === (int)$biz->id;
        return !$u->businessMemberships()->exists() && AccessScope::businessId($u)===(int)$biz->id;
    }

    public static function role(User $u, Business $biz): string
    {
        return (int)$u->id === (int)$biz->owner_id ? 'owner' : (string)RoleGrantGuard::primaryTeamRole($u);
    }

    public static function selected(User $u,Business $biz,string $event): bool
    {
        $rule = $biz->notification_routes[$event] ?? ['roles'=>['owner']];
        return in_array((int)$u->id,$rule['people'] ?? [],true) ||
            in_array(self::role($u,$biz),$rule['roles'] ?? [],true);
    }

    public static function ids(?Business $biz,string $event): array
    {
        if (!$biz) return [];
        if (!isset($biz->notification_routes[$event])) return array_filter([$biz->owner_id]);
        return self::members($biz)->filter(fn($u)=>self::selected($u,$biz,$event))->pluck('id')->all();
    }

    public static function eligible(User $u,string $event): bool
    {
        return $u->hasCapability($event==='payment_receipt'?C::VIEW_PAYMENTS:C::VIEW_BOOKINGS)
            && ProviderNotifications::allows($u,self::EVENTS[$event] ?? null);
    }

    public static function allows(User $u, Booking $b, Business $biz,string $event): bool
    {
        if (!self::belongs($u,$biz) || !self::selected($u,$biz,$event) || !self::eligible($u,$event)) return false;
        if (!AccessScope::canAccessBooking($u,$b)) return false;
        $pins = AccessScope::pinnedProgramIds($u);
        return !$pins || in_array((int)$b->program_id,$pins,true);
    }

    public static function email(User $u,string $event): bool
    {
        return ($u->notification_preferences['email_'.$event] ?? true) === true
            && filter_var($u->email,FILTER_VALIDATE_EMAIL) && !preg_match('/\.(local|invalid|test)$/i',$u->email);
    }

    public static function routeBell(Booking $booking,string $event,string $kind,string $tone,string $title,string $sub,string $link): void
    {
        $biz = app(NotificationAudience::class)->business($booking);
        if (!$biz) return;
        $users = User::whereIn('id',self::ids($biz,$event))->get()
            ->filter(fn($user)=>self::allows($user,$booking,$biz,$event));
        \App\Support\AdminAlerts::toUsers($users,$kind,$tone,$title,$sub,$link,self::EVENTS[$event]);
    }
}
