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
        if ($request->isMethod('OPTIONS') || $request->attributes->get('business_support_actor')) return $next($request);
        $provider = $request->is('api/admin/*','api/business/*');
        // Gate reads and writes alike. Authentication, sign-out, agreement and public policy routes stay accessible.
        if (!$provider && !$request->is('api/customer/*', 'api/marketplace/*', 'api/pay/*/checkout', 'api/membership-payment/*/checkout')) {
            return $next($request);
        }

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
}
