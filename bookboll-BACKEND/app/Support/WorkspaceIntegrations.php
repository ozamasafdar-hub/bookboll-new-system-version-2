<?php
namespace App\Support;

use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;

/** Shared review workspace: no real charges or messages, even with copied keys. */
final class WorkspaceIntegrations
{
    public static function disableOutbound(): void
    {
        Event::listen(MessageSending::class, fn () => false);
        Http::globalRequestMiddleware(function ($request) {
            if (!in_array(strtoupper($request->getMethod()), ['GET','HEAD'], true) && !self::allowsWiseSandboxRequest($request)) {
                throw new \RuntimeException('External payments and outbound messages are disabled in the Railway workspace.');
            }
            return $request;
        });
        \Stripe\ApiRequestor::setHttpClient(new WorkspaceStripeClient(new \Stripe\HttpClient\CurlClient()));
    }

    public static function allowsWiseSandboxRequest(RequestInterface $request): bool
    {
        $uri=$request->getUri(); $token=(string)config('bookboll_balance.sandbox_token');
        $profile=(int)config('bookboll_balance.sandbox_profile_id');
        if (!$token || $profile < 1 || !in_array($request->getMethod(),['POST','PUT'],true)
            || $uri->getScheme() !== 'https' || $uri->getHost() !== 'api.wise-sandbox.com'
            || ($uri->getPort() !== null && $uri->getPort() !== 443) || $uri->getUserInfo() || $uri->getQuery()
            || !hash_equals('Bearer '.$token,$request->getHeaderLine('Authorization'))) return false;
        if ($request->getMethod()==='PUT') {
            if (!preg_match('#^/2026Q4/transfers/([1-9][0-9]*)/cancel$#D',$uri->getPath(),$match)) return false;
            $provider = \App\Models\ProviderWiseTransfer::where('external_id',$match[1])->where('profile_id',$profile)
                ->where('balance_id',(int)config('bookboll_balance.sandbox_balance_id'))->whereNotNull('cancel_requested_at')
                ->whereHas('payout',fn($q)=>$q->where('sandbox_only',true))->exists();
            $company = \App\Models\BookbollTreasuryTransfer::where('external_id',$match[1])->whereHas('account',fn($q)=>$q->where('mode','wise_sandbox'))->get()
                ->contains(fn($t)=>($t->quote['cancel_requested_at'] ?? null) && ($t->bank_snapshot['profile_id'] ?? null)===$profile
                    && ($t->bank_snapshot['balance_id'] ?? null)===(int)config('bookboll_balance.sandbox_balance_id'));
            return $provider || $company;
        }
        if ($uri->getPath() === '/2026Q4/accounts') {
            $body = json_decode((string)$request->getBody(), true);
            return is_array($body) && ($body['profile'] ?? null) === $profile && ($body['currency'] ?? '') === 'AUD'
                && ($body['type'] ?? '') === 'australian' && ($body['ownedByCustomer'] ?? null) === false;
        }
        return in_array($uri->getPath(), ['/2026Q4/transfers',"/2026Q4/profiles/$profile/quotes", "/2026Q4/simulation/profiles/$profile/verifications"],true)
            || (bool)preg_match('#^/2026Q4/profiles/'.$profile.'/transfers/[1-9][0-9]*/payments$#D',$uri->getPath())
            || (bool)preg_match('#^/2026Q4/simulation/profiles/'.$profile.'/kyc-reviews/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/verify$#D',$uri->getPath());
    }
}
