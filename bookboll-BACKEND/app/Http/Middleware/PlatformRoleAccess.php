<?php
namespace App\Http\Middleware;

use App\Support\{AccessScope,Capabilities as C,RoleGrantGuard};
use Closure;
use Illuminate\Http\Request;

/** Role ceilings guard direct URLs as well as controllers with older gates. */
class PlatformRoleAccess
{
    public function handle(Request $r,Closure $next) {
        $u=$r->user();if(!$u || !AccessScope::isPlatform($u))return app(ProviderRoleAccess::class)->handle($r,$next);
        abort_unless($u->status===\App\Models\User::ACTIVE,403,'Your account is inactive.');
        $role=RoleGrantGuard::primaryTeamRole($u);if($role==='super_admin')return $next($r);
        if (!$r->is('api/admin/*')) {
            // Personal/customer actions use their own ownership gates; they cannot administer the platform.
            if (in_array($r->path(),['api/me','api/logout','api/business-support/exit','api/subscribe-onesignal'],true)) return $next($r);
            if ($r->is('api/customer/*')) return $next($r);
            abort_unless($role!=='data_room' && $role!=='platform_viewer' && !str_starts_with($r->path(),'api/business/'),403,'This action is not included in your role.');
            return $next($r);
        }
        $path=preg_replace('#^api/admin/?#','',$r->path());$read=in_array($r->method(),['GET','HEAD','OPTIONS'],true)
            || ($r->isMethod('POST') && $r->is('api/admin/bookings/export/*','api/admin/provider-members/export/*','api/admin/payments/export/*'));
        if($role==='data_room') {
            abort_unless($read && $path==='data-room/analytics',403,'Data Room accounts can view analytics only.');
            return $next($r);
        }
        // All dashboard members can read their own inbox and adjust personal alerts.
        // Team and template changes have separate capability checks in the controller.
        if ($r->is('api/admin/notifications/center','api/admin/notifications/read/*',
            'api/admin/notifications/read-all','api/admin/notifications/feed','api/admin/notifications/sample')) return $next($r);
        if($role==='platform_viewer')abort_unless($read,403,'Viewer accounts are read-only.');
        $group=explode('/',$path)[0];
        // Download flags and legacy invoice actions must pass the same gate as exports,
        // including treasury routes that return before the general module checks.
        if(preg_match('#(^|/)(export|download|receipt|invoice|generate-invoice|fee-report)(/|$)#',$path) || $r->boolean('export') || $r->boolean('download')) {
            $export=match($group){'bookings'=>C::EXPORT_BOOKINGS,'customers'=>C::EXPORT_CUSTOMERS,'provider-members','subscriptions'=>C::EXPORT_SUBSCRIPTIONS,'events','hosted-games','games'=>C::EXPORT_EVENTS,'dashboard'=>C::EXPORT_ANALYTICS,default=>C::EXPORT_PAYMENTS};
            abort_unless($u->hasCapability($export),403,'Export permission is required.');
        }
        if($read && in_array($path,['reference-data','settings','service-rules','mobile-app-status'],true))return $next($r);
        if(preg_match('#^(roles|business-support|payment-connections|platform-fees|security|tracking|email-sender|whatsapp)(/|$)#',$path))abort(403,'This action requires Superadmin.');
        if (preg_match('#^payments/[0-9]+/review(?:-preview)?$#', $path)) {
            abort_unless(\App\Support\PaymentRefundAccess::allows($u),403,'Only platform admins can resolve payment reviews.');
        }
        if(str_starts_with($path,'bookboll-balance')) {
            abort_unless(in_array($role,['admin','country_admin'],true) && AccessScope::isGlobal($u),403,'Platform treasury requires entire-platform administration access.');
            abort_unless($u->hasCapability($read?C::VIEW_WALLET:C::MANAGE_PAYOUTS),403);
            return $next($r);
        }
        if(str_starts_with($path,'customer-wallets')) {
            $cap=match(true){str_contains($path,'bank-refund')=>C::REFUND_STRIPE,str_ends_with($path,'/hold') || $path==='customer-wallets/refresh'=>C::MANAGE_CREDIT_HOLDS,default=>C::VIEW_CUSTOMER_WALLETS};
            abort_unless($u->hasCapability($cap),403,'This customer-wallet action is not included in your permissions.');
            return $next($r);
        }
        if($path==='notifications/sweep' || $path==='notifications/sweep/sent')abort_unless($u->hasCapability(C::MANAGE_BOOKINGS),403);
        if($path==='overview' && !AccessScope::isGlobal($u))abort(403,'Use scoped analytics.');
        if($read && $path==='promocodes/options')abort_unless($u->hasAnyCapability([C::MANAGE_PROMOCODES,C::MANAGE_BOOKINGS,C::MANAGE_SUBSCRIPTIONS]),403);
        $caps=match($group){
            'overview','dashboard','data-room'=>[C::VIEW_ANALYTICS,C::VIEW_ANALYTICS],
            'bookings','calendar','booking-activity'=>[C::VIEW_BOOKINGS,C::MANAGE_BOOKINGS],
            'provider-members','membership-suite','membership-calendar','membership-schedule','membership-classes','membership-plans','offline-membership-receipts','subscriptions'=>[C::VIEW_SUBSCRIPTIONS,C::MANAGE_SUBSCRIPTIONS],
            'payments','payment-records'=>[C::VIEW_PAYMENTS,C::ACCEPT_PAYMENTS],
            'customers'=>[C::VIEW_CUSTOMERS,C::MANAGE_CUSTOMERS],
            'hosted-games','games','events','moderation','communities','event-moderation'=>[C::VIEW_EVENTS,C::MODERATE_EVENTS],
            'business-wallets','wallet','wallet-payouts'=>[C::VIEW_WALLET,C::MANAGE_PAYOUTS],
            'users','team','registrations','business-team','businesses'=>[C::MANAGE_TEAM,C::MANAGE_TEAM],
            'countries','cities','geography'=>[C::MANAGE_GEOGRAPHY,C::MANAGE_GEOGRAPHY],
            'listings','venues','membership-listings','programs','class-programs','special-days','resources','add-ons'=>[C::VIEW_BOOKINGS,C::MANAGE_LISTINGS],
            'promocodes'=>[C::MANAGE_PROMOCODES,C::MANAGE_PROMOCODES],
            'platform-policies'=>[C::DRAFT_POLICIES,C::DRAFT_POLICIES],
            'notifications'=>[C::VIEW_BOOKINGS,C::MANAGE_BOOKINGS],
            'checkin'=>[C::VIEW_SUBSCRIPTIONS,C::MANAGE_SUBSCRIPTIONS],
            'locations','fetch-venues'=>[C::VIEW_BOOKINGS,C::MANAGE_LISTINGS],
            'business-wallet-banks','business-payouts'=>[C::VIEW_WALLET,C::MANAGE_PAYOUTS],
            'approvals'=>[C::APPROVE_LISTINGS,C::APPROVE_LISTINGS],
            'states','commission-rates'=>[C::MANAGE_GEOGRAPHY,C::MANAGE_GEOGRAPHY],
            'loyalty-programs'=>[C::MANAGE_LOYALTY,C::MANAGE_LOYALTY],
            'audit-logs'=>[C::PLATFORM_ADMIN,C::PLATFORM_ADMIN],
            default=>null,
        };
        if(preg_match('#/(refund|refund-preview|refund-review|refund-refresh)$#',$path))$caps=[C::REFUND_CREDIT,C::REFUND_CREDIT];
        if(preg_match('#/(combined-link|online-link|close-link|shared-payment-link|payment-link|collect|collect-checkout|payments|advance-periods)(/|$)#',$path) && !$read)$caps=[C::ACCEPT_PAYMENTS,C::ACCEPT_PAYMENTS];
        if($caps)abort_unless($u->hasCapability($caps[$read?0:1]),403,'This action is not included in your permissions.');
        else abort_unless(in_array($role,['admin','country_admin'],true) && AccessScope::isGlobal($u),403,'This action requires wider administration access.');
        // Legacy detail/confirm/complete/collection endpoints predate controller scope
        // checks. Resolve every explicit record before handing them to a controller.
        if (in_array($group,['bookings','payments'],true)) {
            $bookingIds=[];
            if (preg_match('#^bookings/(\d+)(?:/|$)#',$path,$match)) $bookingIds[]=(int)$match[1];
            if (!$read) {
                if ($r->filled('booking_id')) $bookingIds[]=(int)$r->input('booking_id');
                foreach (['booking_ids','cancel_booking_ids'] as $key) {
                    foreach ((array)$r->input($key,[]) as $id) if (is_scalar($id)) $bookingIds[]=(int)$id;
                }
                foreach ((array)$r->input('selected_due_bookings',[]) as $row) if (is_array($row) && isset($row['id'])) $bookingIds[]=(int)$row['id'];
                if ($r->filled('venue_id') && is_scalar($r->input('venue_id'))) abort_unless(AccessScope::canTouchVenue($u,(int)$r->input('venue_id')),403,'This venue is outside your assigned scope.');
            }
            foreach (array_unique(array_filter($bookingIds)) as $id) {
                $booking=\App\Models\Booking::findOrFail($id);
                abort_unless(AccessScope::canReadBooking($u,$booking),403,'This booking is outside your assigned scope.');
            }
            if (preg_match('#^payments/(\d+)(?:/|$)#',$path,$match)) {
                app(\App\Services\PaymentReportService::class)->authorizedQuery($u)->findOrFail((int)$match[1]);
            }
        }
        return $next($r);
    }
}
