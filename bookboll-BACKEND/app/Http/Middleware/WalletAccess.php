<?php

namespace App\Http\Middleware;

use App\Models\BusinessMembership;
use App\Models\User;
use App\Support\BusinessSupport;
use App\Support\PaymentRefundAccess;
use Closure;
use Illuminate\Http\Request;

/** Financial access must not survive account or business membership revocation. */
class WalletAccess
{
    public function handle(Request $request, Closure $next, string $scope = 'business')
    {
        $actor = $request->user();
        abort_unless($actor && $actor->status === User::ACTIVE, 403, 'An active account is required to access financial records.');

        $memberships = $actor->businessMemberships();
        abort_if(!PaymentRefundAccess::allows($actor) && $memberships->exists() && !(clone $memberships)->where('status', BusinessMembership::STATUS_ACTIVE)->exists(),
            403, 'Your business access has ended.');

        // These older endpoints have no tenant scoping and include balance/KYC
        // writes. A view-wallet or provider-granted permission is not sufficient.
        if ($scope === 'customer') {
            abort_unless(\App\Support\AccessScope::isPlatform($actor) && $actor->hasCapability(\App\Support\Capabilities::VIEW_CUSTOMER_WALLETS) && !BusinessSupport::session(),403,'Customer wallet access is not enabled for your account.');
        }
        if ($scope === 'platform') {
            abort_unless(PaymentRefundAccess::allows($actor) && \App\Support\AccessScope::isGlobal($actor) && !BusinessSupport::session(),
                403, 'Only Bookboll administrators can access wallet administration.');
        }

        return $next($request);
    }
}
