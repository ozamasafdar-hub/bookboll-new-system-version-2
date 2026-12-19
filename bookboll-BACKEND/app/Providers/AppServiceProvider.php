<?php
namespace App\Providers;

use App\Observers\ClassSubscriptionObserver;
use App\Observers\PaymentObserver;
use App\Support\GeoSoftDeletes;
use App\Support\TenantOrigins;
use App\Observers\BookingObserver;
use App\Models\ClassSubscription;
use App\Models\Payment;
use App\Models\Booking;
use App\Models\PersonalAccessToken;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Pagination\Paginator;
use Laravel\Sanctum\Sanctum;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(\App\Support\PaymentReleaseGate::class);
        $this->app->scoped(\App\Support\MarketSettings::class);
    }

    public function boot(): void
    {
        Paginator::useTailwind();

        // Carries the client address and device on every API session, which the
        // admin panel's session list reads and Sanctum's own model has no room
        // for. Must be registered before the first token is issued or read.
        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);

        // One per request: the invoice registry must be shared between the
        // helpers that write invoices and the listener that decides whether to.
        $this->app->singleton(\App\Support\BookingPaymentSync::class);

        // Render just the glyphs needed for this document, including non-Latin names.
        config(['dompdf.options.enable_font_subsetting'=>true]);
        Booking::observe(BookingObserver::class);
        ClassSubscription::observe(ClassSubscriptionObserver::class);
        \App\Models\ProviderMember::saved(\App\Services\ServiceNotices::memberSaved(...));
        ClassSubscription::saved(\App\Services\ServiceNotices::memberSaved(...));
        \App\Models\MembershipCollection::saved(\App\Services\ServiceNotices::contractSaved(...));
        Payment::observe(PaymentObserver::class);
        \App\Models\Venue::saved(fn ($venue) => \App\Services\RequestNotices::venue($venue));
        \App\Models\GameJoinRequest::saved(fn ($r) => \App\Services\EventNotices::participant($r));
        \App\Models\HostedGame::saved(fn ($game) => \App\Services\EventNotices::event($game));
        \App\Models\CustomerBookingCredit::created(fn ($credit) => \App\Services\EventNotices::earned($credit));
        Payment::saved(function (Payment $payment) {
            if ($payment->status==='paid' && ($payment->wasRecentlyCreated || $payment->wasChanged('status'))) {
                app(\App\Services\DocumentDelivery::class)->capture('payment',$payment->id);
            }
        });
        \App\Models\PaymentRefund::saved(function ($refund) {
            if ($refund->status==='succeeded' && ($refund->wasRecentlyCreated || $refund->wasChanged('status'))) {
                app(\App\Services\DocumentDelivery::class)->capture('refund',$refund->id);
            } elseif ($refund->status==='succeeded' && $refund->wasChanged('credit_context')
                && isset($refund->credit_context['decision'])) {
                $version=hash('sha256',json_encode($refund->credit_context['decision']));
                app(\App\Services\NotificationOutbox::class)->refundUpdate($refund->id,$version);
            }
        });
        \App\Models\CustomerCreditBankRefund::saved(function ($row) {
            if (!$row->isDirty('status') && !$row->wasChanged('status')) return;
            $credit=$row->credit;
            if (empty($credit?->metadata['decision_required']) || !$credit->refund_id) return;
            $state=$row->getRawOriginal('status')==='succeeded' && in_array($row->status,['failed','canceled'],true)
                ? 'reversed' : $row->status;
            app(\App\Services\NotificationOutbox::class)->refundUpdate($credit->refund_id,$state.'-'.$row->id);
        });
        \App\Models\CustomerBookingCreditUse::updated(function ($use) {
            if ($use->state==='returned' && $use->wasChanged('state')
                && in_array($use->getRawOriginal('state'),['spent','refund_pending'],true) && $use->credit?->user_id) {
                app(\App\Services\NotificationOutbox::class)->service('credit_restored','credit_return',
                    $use->payment_id,'1',$use->credit->user_id,null);
            }
        });
        \App\Models\ProviderMemberPayment::created(fn($row)=>app(\App\Services\DocumentDelivery::class)->capture('member',$row->id));
        \Illuminate\Support\Facades\DB::listen(\App\Support\PaymentReportCache::written(...));
        if (config('preview.workspace')) \App\Support\WorkspaceIntegrations::disableOutbound();
        else \Stripe\ApiRequestor::setHttpClient(new \App\Support\ReleaseGuardedStripeClient(new \Stripe\HttpClient\CurlClient()));
        // Workers cannot continue financial bookkeeping during an unverified
        // cutover. Throw before the job runs; do not delete/acknowledge its work.
        \Illuminate\Support\Facades\Queue::before(function () {
            app(\App\Support\PaymentReleaseGate::class)->assertReady();
        });
        \Illuminate\Support\Facades\Queue::looping(function () {
            try { app(\App\Support\PaymentReleaseGate::class)->assertReady(); return true; }
            catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) { return false; }
        });

        Gate::define('viewLogViewer', function ($user = null) {
            return $user?->hasRole('super_admin') ?? false;
        });

        $key    = trim((string) config('services.stripe.key'));
        $secret = trim((string) config('services.stripe.secret'));

        if ($key !== '') {
            config(['cashier.key' => $key]);
        }

        if ($secret !== '') {
            config(['cashier.secret' => $secret]);
        }

        GeoSoftDeletes::register();

        $this->allowCorsFromProviderDomains();
        $this->nameFailedScheduledTasks();
    }

    /**
     * The scheduler reports a failed task as a bare exception — "signaled with
     * signal 9" says nothing about which command died. This fires just before
     * that report, so the log names the task next to the error.
     */
    private function nameFailedScheduledTasks(): void
    {
        Event::listen(ScheduledTaskFailed::class, function (ScheduledTaskFailed $event) {
            Log::error('Scheduled task failed', [
                'command' => $event->task->command,
                'error'   => $event->exception->getMessage(),
            ]);
        });
    }

    /**
     * Let storefronts on a provider's own domain call the API from a browser.
     *
     * config/cors.php can pattern-match *.bookboll.com but not the domains providers
     * buy and connect at runtime, so without this a paid custom domain is blocked by
     * CORS on every request — including the Google sign-in handshake, which is half
     * the reason the broker exists.
     *
     * Read from the same cached list as RestrictApiOrigin, so "allowed to call us" and
     * "allowed to be sent a session" cannot drift apart. Failure is swallowed on
     * purpose: a cache or database hiccup must not take down every CORS preflight, and
     * the configured origins still work.
     *
     * Only consulted for an Origin config/cors.php does not already answer. This runs
     * in boot(), before routing, so an unconditional lookup made every request — a
     * preflight, a webhook, a health check, a 404 — read the cache, and on shared
     * hosting that meant opening a MySQL connection and holding it for the life of
     * the request. Thirty of those is the whole connection allowance.
     */
    private function allowCorsFromProviderDomains(): void
    {
        if ($this->app->runningInConsole()) {
            return;
        }

        $origin = trim((string) request()->headers->get('Origin'));

        // No Origin header is not a cross-origin call, so CORS answers nothing here.
        if ($origin === '' || $this->corsAlreadyAllows($origin)) {
            return;
        }

        try {
            $origins = array_map(fn ($domain) => 'https://'.$domain, TenantOrigins::customDomains());

            if ($origins !== []) {
                config(['cors.allowed_origins' => array_values(array_unique(
                    array_merge(config('cors.allowed_origins', []), $origins)
                ))]);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Whether the statically configured CORS rules already cover this origin —
     * the marketplace, the dashboards, localhost, and every white-label
     * <slug>.bookboll.com storefront. Same two tests the CORS handler itself
     * applies, so an origin that passes here needs no custom-domain lookup.
     */
    private function corsAlreadyAllows(string $origin): bool
    {
        $allowed = config('cors.allowed_origins', []);

        if (in_array('*', $allowed, true)) {
            return true;
        }

        foreach ($allowed as $candidate) {
            if (strcasecmp($origin, (string) $candidate) === 0) {
                return true;
            }
        }

        foreach (config('cors.allowed_origins_patterns', []) as $pattern) {
            if (preg_match($pattern, $origin)) {
                return true;
            }
        }

        return false;
    }
}
