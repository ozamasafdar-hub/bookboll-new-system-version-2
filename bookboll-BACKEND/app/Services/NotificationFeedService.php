<?php

namespace App\Services;

use App\Notifications\AdminAlert;
use App\Support\{AccessScope,Capabilities as C};
use App\Models\{Booking,Payment};
use Illuminate\Support\Facades\DB;

/**
 * The dashboard notification bell.
 *
 * Notifications are stored (Laravel's `notifications` table) and written the
 * moment something happens — see App\Support\AdminAlerts. This service only
 * reads them back for the signed-in user, so the bell shows exactly what was
 * raised, and read state is shared across their devices.
 */
class NotificationFeedService
{
    private const LIMIT = 30;

    public function feed()
    {
        $user = auth()->user();
        if (! $user) {
            return sendSuccess('Notifications', ['items' => [], 'unread' => 0]);
        }

        $rows = $user->notifications()
            ->where('type', AdminAlert::class)
            ->latest('created_at')
            ->limit(self::LIMIT)
            ->get();

        // Old bell entries have no record id. Never expose their details to a
        // member who now has a narrower assignment.
        $restricted = AccessScope::pinnedVenueIds($user) || AccessScope::pinnedListingIds($user) || AccessScope::pinnedProgramIds($user);
        $ids = $rows->map(function ($row) {
            parse_str(parse_url($row->data['link'] ?? '', PHP_URL_QUERY) ?? '', $args);
            return [(int)($args['booking'] ?? 0),(int)($args['payment'] ?? 0)];
        });
        $payments=Payment::whereIn('id',$ids->pluck(1))->pluck('booking_id','id');
        $bookings=Booking::whereIn('id',$ids->pluck(0)->merge($payments->values()))->get()->keyBy('id');
        $types=PlatformActions::types($user);
        $actions=$types ? PlatformActions::queue($user) : ['counts'=>[],'items'=>[]];
        $links=array_column($actions['items'],'to');
        $due=in_array(true,array_column($actions['items'],'overdue'),true);
        $rows=$rows->filter(function ($n,$i) use ($user,$restricted,$ids,$bookings,$payments,$links,$due,$actions) {
            $kind=$n->data['kind'] ?? '';
            $link=$n->data['link']??'';
            if (isset($n->data['signup_business'])) {
                return PlatformActions::allowed($user,'business',(int)$n->data['signup_business'],$n->data['staff_revision'] ?? null);
            }
            if (isset($n->data['staff_due'])) return $due && $n->data['staff_due']===now('UTC')->toDateString();
            // Unscoped legacy links cannot establish an active review for this user.
            if (($link==='/approvals' && $kind==='approval') || ($link==='/team' && $kind==='provider')) return false;
            if (str_starts_with($link,'/approvals?')) {
                parse_str(parse_url($link,PHP_URL_QUERY)??'',$args);
                if (isset($args['review'])) return in_array($link,$links,true) && (!isset($n->data['staff_revision']) ||
                    PlatformActions::allowed($user,(string)($args['type']??''),(int)$args['review'],$n->data['staff_revision']));
            }
            $cap=match($kind) {
                'wallet'=>C::VIEW_WALLET,'payment'=>C::VIEW_PAYMENTS,'booking'=>C::VIEW_BOOKINGS,
                'member'=>C::VIEW_SUBSCRIPTIONS,default=>null,
            };
            if ($cap && !$user->hasCapability($cap)) return false;
            if (array_key_exists('refund_business',$n->data)) {
                $business=$n->data['refund_business'];
                return $business ? PayoutNotifications::provider($user) && (int)AccessScope::businessId($user)===(int)$business
                    : RefundNotifications::operator($user);
            }
            if (array_key_exists('payout_business',$n->data)) {
                $business=$n->data['payout_business'];
                if (!$business && isset($n->data['review_kind'])) {
                    $target=collect($actions['items'])->firstWhere('to',$link);
                    if (!$target || $target['type']!==$n->data['review_kind']) return false;
                }
                return $business ? PayoutNotifications::provider($user) && (int)AccessScope::businessId($user)===(int)$business
                    : PayoutNotifications::approver($user) && (!str_contains($link,'reviewPayout=') || in_array($link,$links,true));
            }
            [$booking,$payment]=$ids[$i];
            if (!$booking && !$payment) return !$restricted || !in_array($kind,['payment','booking','member'],true);
            $b=$bookings->get($booking ?: $payments->get($payment));
            return $b && AccessScope::canAccessBooking($user,$b) &&
                (!($pins=AccessScope::pinnedProgramIds($user)) || in_array((int)$b->program_id,$pins,true));
        });
        return sendSuccess('Notifications', [
            'actionCounts'=>$actions['counts'],
            'digest'=>(bool)($user->notification_preferences['daily_digest']??false),
            'operations'=>DeliveryOperations::operator($user) ? DB::table(NotificationOutbox::TABLE)
                ->whereIn('state',DeliveryOperations::ATTENTION)->count() : 0,
            'items'  => $rows->map(fn ($n) => [
                'id'    => (string) $n->id,
                'kind'  => $n->data['kind'] ?? 'info',
                'tone'  => $n->data['tone'] ?? 'info',
                'title' => $n->data['title'] ?? '',
                'sub'   => $n->data['sub'] ?? '',
                'to'    => isset($n->data['signup_business'])
                    ? PlatformActions::destination($user,'business',(int)$n->data['signup_business'])
                    : ($n->data['link'] ?? '/admin'),
                'ts'    => optional($n->created_at)?->toIso8601String(),
                'read'  => (bool) $n->read_at,
                'action'=> !isset($n->data['signup_business']) && (array_key_exists('refund_business',$n->data) ? !$n->data['refund_business']
                    : ($n->data['tone'] ?? '')==='warn' || (($n->data['tone'] ?? '')==='info' &&
                    in_array($n->data['kind'] ?? '',['approval','provider','wallet'],true))),
            ])->values(),
            'unread' => $rows->whereNull('read_at')->count(),
        ]);
    }

    /** Mark every bell notification read (the "Mark all read" action). */
    public function markAllRead()
    {
        $user = auth()->user();
        if ($user) {
            $user->unreadNotifications()
                ->where('type', AdminAlert::class)
                ->update(['read_at' => now()]);
        }

        return sendSuccess('Marked read', ['unread' => 0]);
    }
}
