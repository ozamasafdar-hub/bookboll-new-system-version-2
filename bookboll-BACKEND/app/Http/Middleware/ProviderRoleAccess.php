<?php
namespace App\Http\Middleware;

use App\Models\{Booking,User};
use App\Support\{AccessScope,Capabilities as C,RoleGrantGuard};
use Closure;
use Illuminate\Http\Request;

/** Tenant and action checks also protect legacy dashboard endpoints. */
class ProviderRoleAccess
{
    public function handle(Request $r,Closure $next)
    {
        $u=$r->user();
        if (!$u || !AccessScope::isProviderScoped($u)) return $next($r);
        abort_unless($u->status===User::ACTIVE,403,'Your account is inactive.');
        abort_if($u->businessMemberships()->exists() && !$u->businessMemberships()->where('status','active')->exists(),403,'Your business access has ended.');
        $read=in_array($r->method(),['GET','HEAD','OPTIONS'],true)
            || ($r->isMethod('POST') && $r->is('api/admin/bookings/export/*','api/admin/provider-members/export/*','api/admin/payments/export/*'));
        $role=RoleGrantGuard::primaryTeamRole($u);
        if (!$r->is('api/admin/*') && !$r->is('api/business/*')) return $next($r);
        // All dashboard members can read their own inbox and adjust personal alerts.
        // Team and template changes have separate capability checks in the controller.
        if ($r->is('api/admin/notifications/center','api/admin/notifications/read/*',
            'api/admin/notifications/read-all','api/admin/notifications/feed','api/admin/notifications/sample')) return $next($r);
        if (in_array($role,['provider_viewer','guard'],true)) abort_unless($read,403,'Viewer accounts are read-only.');
        if ($r->is('api/business/*')) return $next($r); // Business controllers enforce ownership and capabilities.
        $path=preg_replace('#^api/admin/?#','',$r->path());
        $group=explode('/',$path)[0];
        // Personal app endpoints check audience and ownership in MobileAppAdoptionService.
        if (in_array($path, ['mobile-app/sessions','mobile-app-preferences','mobile-app/adoption-report'], true)) return $next($r);
        if ($group === 'payment-connections') {
            // Legacy Stripe Connect setup is unavailable for wallet-based settlement.
            abort_unless(!config('business_wallet.enabled') && $role === 'provider_admin' && $u->hasCapability(C::MANAGE_PAYOUTS)
                && !AccessScope::pinnedVenueIds($u) && !AccessScope::pinnedListingIds($u) && !AccessScope::pinnedProgramIds($u)
                && preg_match('#^payment-connections(?:/[0-9]+/(?:connect|refresh))?$#', $path),403);
            // ProviderStripeService also checks the target business before any write.
            return $next($r);
        }
        if (preg_match('#^(bookboll-balance|customer-wallets|wallet-payouts|data-room|roles|business-support|platform-fees|security|countries|cities|states|geography|commission-rates|loyalty-programs|audit-logs|approvals|registrations)(/|$)#',$path)) return sendError('This action is available to the platform team only.', [], 403);
        if (preg_match('#(^|/)(export|download|receipt|invoice|generate-invoice|fee-report)(/|$)#',$path) || $r->boolean('export') || $r->boolean('download')) {
            $export=match($group){'provider-rewards'=>C::EXPORT_REWARDS,'bookings'=>C::EXPORT_BOOKINGS,'customers','marketing'=>C::EXPORT_CUSTOMERS,'provider-members','subscriptions','offline-membership-receipts'=>C::EXPORT_SUBSCRIPTIONS,'events','hosted-games','games'=>C::EXPORT_EVENTS,'dashboard'=>C::EXPORT_ANALYTICS,'listings','venues','programs','class-programs','membership-listings'=>C::EXPORT_CATALOG,default=>C::EXPORT_PAYMENTS};
            abort_unless($u->hasCapability($export),403,'Export permission is required.');
        }
        if (in_array($group,['business-wallets','business-wallet-banks','business-payouts','wallet'],true)) {
            abort_if(AccessScope::pinnedVenueIds($u) || AccessScope::pinnedListingIds($u) || AccessScope::pinnedProgramIds($u),403,'Business wallets include every location. Ask an owner with whole-business access to review the wallet.');
        }
        if ($read && in_array($path,['reference-data','settings','service-rules','commercial-terms','mobile-app-status','plan','plan/booking-fees','custom-types'],true)) return $next($r);
        $caps=match($group){
            'dashboard','dashboard-data','overview'=>[C::VIEW_ANALYTICS,C::VIEW_ANALYTICS],
            'bookings','calendar','booking-activity'=>[C::VIEW_BOOKINGS,C::MANAGE_BOOKINGS],
            'provider-members','membership-suite','membership-calendar','membership-schedule','membership-classes','membership-plans','offline-membership-receipts','subscriptions','checkin'=>[C::VIEW_SUBSCRIPTIONS,C::MANAGE_SUBSCRIPTIONS],
            'payments','payment-records'=>[C::VIEW_PAYMENTS,C::ACCEPT_PAYMENTS],
            'customers'=>[C::VIEW_CUSTOMERS,C::MANAGE_CUSTOMERS],
            'hosted-games','games','events','moderation','communities','event-moderation'=>[C::VIEW_EVENTS,C::MODERATE_EVENTS],
            'business-wallets','business-wallet-banks','business-payouts','wallet'=>[C::VIEW_WALLET,C::MANAGE_PAYOUTS],
            'users','team','business-team','businesses'=>[C::MANAGE_TEAM,C::MANAGE_TEAM],
            'storefront-sort','custom-types','listings','venues','membership-listings','programs','class-programs','special-days','resources','add-ons','locations','fetch-venues'=>[C::VIEW_BOOKINGS,C::MANAGE_LISTINGS],
            'provider-rewards'=>[C::VIEW_REWARDS,C::VIEW_REWARDS],
            'promocodes'=>[C::MANAGE_PROMOCODES,C::MANAGE_PROMOCODES],
            'notifications'=>[C::VIEW_BOOKINGS,C::MANAGE_BOOKINGS],
            'plan','site-settings','website','website-settings','tracking','email-sender','whatsapp','brand','banners','domains','website-domain','website-embed'=>[C::MANAGE_WEBSITE,C::MANAGE_WEBSITE],
            'site-blog','website-blog'=>[C::MANAGE_WEBSITE_BLOG,C::MANAGE_WEBSITE_BLOG],
            default=>null,
        };
        if (preg_match('#^marketing/campaigns(?:/|$)#', $path)
            || in_array($path, ['whatsapp/campaign-readiness','whatsapp/campaign-templates'], true)) {
            $caps = [C::MANAGE_CUSTOMERS, C::MANAGE_CUSTOMERS];
        }
        if (preg_match('#^payments/[0-9]+/review(?:-preview)?$#', $path)) abort(403, 'Only platform admins can resolve payment reviews.');
        if (!$read && (str_starts_with($path,'subscriptions/programs') || in_array($group,['membership-plans','membership-classes','membership-schedule'],true))) $caps=[C::MANAGE_LISTINGS,C::MANAGE_LISTINGS];
        if ($read && $path==='promocodes/options') $caps=[C::MANAGE_BOOKINGS,C::MANAGE_BOOKINGS];
        if (preg_match('#/(refund|refund-preview|refund-review|refund-refresh)$#',$path)) abort(403, 'Arrange any refund directly with the customer offline.');
        $collect=(bool)preg_match('#/(combined-link|online-link|close-link|shared-payment-link|payment-link|collect|collect-checkout|payments|advance-periods|charge|retry-charge)(/|$)#',$path);
        if ($collect && !$read) $caps=[C::ACCEPT_PAYMENTS,C::ACCEPT_PAYMENTS];
        abort_unless($caps && $u->hasCapability($caps[$read?0:1]),403,'This action is not included in your permissions.');
        if (in_array($group,['bookings','payments'],true)) {
            $ids=[];
            if (preg_match('#^bookings/(\d+)(?:/|$)#',$path,$m)) $ids[]=(int)$m[1];
            if (!$read) {
                if ($r->filled('booking_id')) $ids[]=(int)$r->input('booking_id');
                foreach (['booking_ids','cancel_booking_ids'] as $key) foreach ((array)$r->input($key,[]) as $id) if (is_scalar($id)) $ids[]=(int)$id;
                foreach ((array)$r->input('selected_due_bookings',[]) as $row) if (is_array($row) && isset($row['id'])) $ids[]=(int)$row['id'];
                foreach (['venue_id','location_id'] as $field) if ($r->filled($field) && is_scalar($r->input($field))) abort_unless(AccessScope::canTouchVenue($u,(int)$r->input($field)),403,'This venue is outside your access.');
                if ($r->filled('listing_id')) {
                    $listing=\App\Models\Listing::findOrFail((int)$r->input('listing_id'));
                    $pins=AccessScope::pinnedListingIds($u);
                    abort_unless(AccessScope::canTouchVenue($u,(int)$listing->venue_id) && (!$pins || in_array((int)$listing->id,$pins,true)),403,'This listing is outside your assigned access.');
                }
            }
            foreach (array_unique(array_filter($ids)) as $id) {
                $booking=Booking::findOrFail($id);
                $method=$read?'canReadBooking':($collect?'canCollectBooking':'canAccessBooking');
                if ($read && $path === "bookings/{$id}/crm" && \App\Support\BookingFulfillment::allowed($u, $booking)) continue;
                abort_unless(AccessScope::$method($u,$booking),403,'This booking is outside your assigned access.');
            }
            if (preg_match('#^payments/(\d+)(?:/|$)#',$path,$m)) app(\App\Services\PaymentReportService::class)->authorizedQuery($u)->findOrFail((int)$m[1]);
        }
        return $next($r);
    }
}
