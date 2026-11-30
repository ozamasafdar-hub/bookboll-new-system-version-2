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
        if (!$token || $profile < 1 || $request->getMethod() !== 'POST'
            || $uri->getScheme() !== 'https' || $uri->getHost() !== 'api.wise-sandbox.com'
            || ($uri->getPort() !== null && $uri->getPort() !== 443) || $uri->getUserInfo() || $uri->getQuery()
            || !hash_equals('Bearer '.$token,$request->getHeaderLine('Authorization'))) return false;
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
