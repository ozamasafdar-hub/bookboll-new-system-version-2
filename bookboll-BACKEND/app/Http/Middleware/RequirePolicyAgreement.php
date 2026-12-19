<?php

namespace App\Http\Middleware;

use App\Services\PolicyAgreements;
use App\Support\AccessScope;
use Closure;
use Illuminate\Http\Request;

final class RequirePolicyAgreement
{
    public function __construct(private PolicyAgreements $agreements) {}

    public function handle(Request $request, Closure $next)
    {
        if ($request->isMethodSafe() || $request->attributes->get('business_support_actor')) return $next($request);
        $provider = $request->is('api/admin/*','api/business/*');
        if ($provider ? $this->providerExempt($request) : !$this->customerAction($request)) return $next($request);

        // Public payment links can also be used by a guest without an account.
        $user = $request->user('sanctum');
        if (!$user || ($provider && (!AccessScope::isProviderScoped($user) || AccessScope::isPlatform($user)))) {
            return $next($request);
        }

        $document = $provider ? 'provider' : 'customer';
        // A preview header can add a test requirement, never skip a real one.
        foreach (array_unique(['main',$this->agreements->workspace($request)]) as $workspace) {
            $current = $this->agreements->current($workspace,$document);
            if (!$current) continue;
            $subject = $this->agreements->subject($user,$document);
            if ($this->agreements->pending($current,$subject['id'])) {
                return response()->json([
                    'success'=>false, 'code'=>'policy_required',
                    'message'=>$subject['can_sign'] ? 'Review the updated terms before continuing.' : 'A business owner needs to accept the updated terms.',
                    'data'=>['document'=>$document,'version'=>$current->version],
                ],428)->header('Cache-Control','private, no-store');
            }
        }
        return $next($request);
    }

    private function customerAction(Request $request): bool
    {
        if ($request->is('api/marketplace/my-online-memberships/*/state')) {
            return $request->input('action') === 'resume';
        }
        return $request->is(
            'api/customer/bookings/create','api/customer/bookings/confirm','api/customer/bookings/*/update',
            'api/customer/payments/create-*','api/customer/booking-payment-links/checkout',
            'api/customer/programs/*/enroll','api/customer/programs/subscriptions/*/resume',
            'api/customer/games','api/customer/games/*/join','api/customer/games/*/join-by-link',
            'api/customer/games/*/claim-invitation','api/customer/games/*/checkout','api/customer/tournaments',
            'api/customer/communities/*/join','api/customer/gift-cards/redeem',
            'api/marketplace/programs/*/trial','api/marketplace/programs/*/purchase',
            'api/marketplace/my-online-memberships/*/pay','api/membership-payment/*/checkout','api/pay/*/checkout'
        );
    }

    private function providerExempt(Request $request): bool
    {
        return $request->is(
            'api/business/settings/account','api/business/settings/notifications','api/admin/mobile-app/*',
            'api/admin/notifications/*','api/admin/*/export/*','api/admin/*/receipt/document',
            'api/admin/*/cancel','api/admin/*/pause','api/admin/*/refund','api/admin/*/refund-*',
            'api/admin/bookings/dashboard-cancel','api/admin/subscriptions/dashboard/bulk-cancel',
            'api/admin/payments/confirm','api/admin/payments/*/fee-report'
        );
    }
}
