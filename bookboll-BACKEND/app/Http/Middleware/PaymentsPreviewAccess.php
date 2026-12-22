<?php
namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** Private snapshot preview: only its dedicated admin, with no financial writes. */
class PaymentsPreviewAccess
{
    public function handle(Request $request, Closure $next)
    {
        if (!config('preview.enabled')) return $next($request);
        if (config('preview.workspace')) return $this->workspace($request, $next);
        if ($request->is('api/login') && $request->isMethod('POST')) {
            if (strtolower((string)$request->input('email')) !== strtolower(config('preview.admin_email'))) {
                return response()->json(['success'=>false,'message'=>'Use the separate preview administrator account.'],403);
            }
            return $next($request);
        }
        $user = Auth::guard('sanctum')->user();
        if (!$user || $user->email !== config('preview.admin_email')) {
            return response()->json(['success'=>false,'message'=>'Preview sign-in required.'],401);
        }
        if (!in_array($request->method(), ['GET','HEAD','OPTIONS'],true) && !$request->is('api/logout')) {
            return response()->json(['success'=>false,'message'=>'This database snapshot is read-only. Payments, messages and account changes are disabled.'],403);
        }
        return $next($request);
    }

    private function workspace(Request $request, Closure $next)
    {
        // Records cash/card-terminal/bank money already received. It cannot
        // charge Stripe; normal account, capability and receipt checks still run.
        $offlineCollection = $request->isMethod('POST')
            && preg_match('#^api/admin/payments/[1-9][0-9]*/collect-checkout$#D', $request->path());
        // Never expose a live checkout or social login from the copied database.
        if (!$offlineCollection && !\App\Support\WorkspaceStripeSandbox::allowsBookingRoute($request) && $request->is('api/auth/*', 'api/customer/google-login', 'api/customer/apple-login',
            'api/customer/auth/exchange', 'api/*webhook*', 'api/*checkout*', 'api/*create-payment-intent',
            'api/*payment-link', 'api/*generate-link', 'api/*stripe/*', 'api/*notifications/email',
            'api/*notifications/whatsapp', 'api/*campaigns/send', 'api/*email-sender/test',
            'api/*whatsapp/action', 'api/*whatsapp/queue/process', 'api/*forgot-password', 'api/*reset-password')) {
            return response()->json(['success'=>false,'message'=>'This integration is disabled in the Railway workspace. No real payment or message is sent.'], 409);
        }
        // Customer storefronts use ordinary signup and password authentication for
        // every email domain. Do not require a manually flagged workspace identity.
        // Integration restrictions above and normal route authorization still apply.
        if ($request->is('api/customer/login', 'api/register')) return $next($request);
        if ($request->is('api/login')) {
            $allowed = \App\Models\User::where('email', strtolower(trim((string) $request->input('email'))))
                ->where(fn ($q) => $q->where('workspace_access', true)->orWhere('email', config('preview.admin_email')))->exists();
            if (!$allowed) return response()->json(['success'=>false,'message'=>'Use a preview dashboard account. Customers can sign in on the marketplace or provider website.'],403);
            return $next($request);
        }
        if ($request->is('api/business/register', 'api/business/email/*')) {
            // Registration must not reactivate or grant roles to a copied identity.
            if (\App\Models\User::where('email', strtolower(trim((string) $request->input('email'))))->where('workspace_access', false)->exists()) {
                return response()->json(['success'=>false,'message'=>'Use a new email for your workspace test account.'],422);
            }
            return $next($request);
        }
        // Claim links authenticate their own random capability. Customer account
        // ownership checks still apply and deliveries remain disabled in preview.
        if ($request->isMethod('POST') && preg_match('#^api/membership-payment/[0-9a-fA-F-]{36}/checkout$#D', $request->path())) return $next($request);
        if ($request->is('api/customer/booking-claims/inspect', 'api/customer/booking-claims/claim', 'api/customer/booking-payment-links/inspect', 'api/customer/booking-payment-links/checkout')) return $next($request);
        // Read-only invitation preview sends the secret in the body to keep it out of URLs.
        // Joining and managing the link still require an authenticated customer.
        if ($request->isMethod('POST') && $request->is('api/customer/booking-invitations/inspect')) return $next($request);
        if ($request->isMethod('POST') && preg_match('#^api/marketplace/games/[0-9a-fA-F-]{36}/check-player-link$#D', $request->path())) return $next($request);
        $user = Auth::guard('sanctum')->user();
        if (!$user && !in_array($request->method(), ['GET','HEAD','OPTIONS'], true)) {
            return response()->json(['success'=>false,'message'=>'Sign in to save changes.'],401);
        }
        $workspaceActor = $request->attributes->get('business_support_actor') ?? $user;
        if ($workspaceActor && !$workspaceActor->workspace_access && $workspaceActor->email !== config('preview.admin_email')
            && !$request->is(
                'api/customer/*', 'api/marketplace/*', 'api/me', 'api/logout',
                'api/uploads/image', 'api/update-profile', 'api/change-password',
                'api/fetch-time-slots', 'api/lock-slot', 'api/lock-slots',
                'api/unlock-slot', 'api/unlock-all-slots', 'api/extend-slot-lock',
                'api/check-slot-availability', 'api/fetch-addons/*',
                'api/fetch-recurring-booked-slots', 'api/fetch-suggested-listings',
                'api/fetch-listing/*', 'api/promocodes/apply',
                'api/blog-articles', 'api/blog-articles/*', 'api/marketing/unsubscribe'
            )) {
            return response()->json(['success'=>false,'message'=>'This copied account is not enabled in the workspace.'],403);
        }
        // Public marketplace reads remain public; protected routes keep their
        // normal Sanctum, role and capability checks downstream.
        return $next($request);
    }
}
