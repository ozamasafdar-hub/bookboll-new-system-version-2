<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('notifications:deliver')->everyMinute()->withoutOverlapping(10);
Schedule::command('chat:send-alerts')->everyMinute()->withoutOverlapping();

Artisan::command('bookings:expire-payment-links', function () {
    $this->info('Cancelled unpaid bookings: '.app(\App\Services\BookingPaymentDeadlines::class)->sweep());
})->purpose('Cancel opted-in unpaid bookings after safely expiring their online checkout');
Schedule::command('bookings:expire-payment-links')->everyMinute()->withoutOverlapping();

Schedule::command('slot-locks:clear')->everyFiveMinutes();

// Not at 00:00: that minute already carries the five-minute, hourly and
// every-minute tasks in one schedule:run, and on shared hosting the account's
// memory limit is shared by all of them plus the queue worker. A pile-up there
// got a task SIGKILLed by the host. The reminders only queue mail now, but they
// still walk the customer base, so they get a quiet minute of their own.
Schedule::command('send-booking-reminders')->everyMinute()->withoutOverlapping();

// withoutOverlapping() for the same reason its sibling below has it: a run that
// outlasts its minute would otherwise have the next one start alongside it, and
// every concurrent run holds its own MySQL connection out of the account's 30.
Schedule::command('bookings:auto-cancel-unpaid-deposit')->everyMinute()->withoutOverlapping();

// The same timeout, for hosted events whose host walked away from Stripe: their
// courts have to go back on sale like any other unpaid booking's would.
Schedule::command('games:discard-unpaid --apply')->everyMinute()->withoutOverlapping();

// Provider earnings sit in `pending_balance` until their hold period is up.
// Without this they never reach `available_balance`, so the wallet reads empty
// and no withdrawal can ever be requested against the money.
Schedule::command('wallet:release-holds --apply')->dailyAt('02:00');

Artisan::command('business-wallets:month-end', function () {
    if (!\App\Services\BusinessWalletLedger::enabled()) return;
    $ledger=app(\App\Services\BusinessWalletLedger::class);
    \App\Models\BusinessWallet::where('auto_payout',true)->chunkById(200,function($wallets)use($ledger){
        foreach($wallets as $wallet) {
            if ($wallet->bank_details) $ledger->requestDue($wallet);
            // Preview runs this command every minute. Recheck upcoming notices hourly.
            if (!\Illuminate\Support\Facades\Cache::add('payout-notice:'.$wallet->id,1,3600)) continue;
            try { \App\Services\PayoutNotifications::scheduled($wallet); }
            catch (\Throwable $e) { report($e); }
        }
    });
})->purpose('Create due provider payout requests for approval. No bank transfers.');
Schedule::command('business-wallets:month-end')->hourlyAt(5)->withoutOverlapping();
Artisan::command('venues:activate-business-changes',function(){
    \App\Models\VenueBusinessTransfer::where('status','scheduled')->where('effective_at','<=',now())->orderBy('id')->chunkById(50,function($rows){
        foreach($rows as $row) app(\App\Services\VenueReassignmentService::class)->activate($row);
    });
})->purpose('Activate reviewed operating-business changes without moving bank funds');
Schedule::command('venues:activate-business-changes')->everyFiveMinutes()->withoutOverlapping();
Artisan::command('memberships:sync-payments', function () {
    \App\Models\MembershipCollection::whereIn('status',['open','settling','invoice_due'])
        ->where(fn ($q) => $q->whereNotNull('session_id')->orWhereNotNull('stripe_invoice_id')->orWhereNotNull('stripe_subscription_id'))
        ->chunkById(100,function ($orders) {
            foreach ($orders as $order) {
                try { app(\App\Services\MembershipCollections::class)->refresh($order); }
                catch (\Throwable $e) { report($e); }
            }
        });
    \App\Models\MembershipCollection::where('status', 'subscribed')->whereNotNull('stripe_subscription_id')
        ->where(fn ($q) => $q->where(fn ($due) => $due->whereNotNull('billing_state->next_sync')->where('billing_state->next_sync', '<=', now()->timestamp))
            ->orWhere(fn ($ended) => $ended->whereNull('billing_state->next_sync')
                ->where('billing_state->status', 'canceled')->whereNotNull('terms->sale_quote->package_months')
                ->whereNull('billing_state->terminal_invoices_checked_at')))
        ->chunkById(100, function ($contracts) {
            foreach ($contracts as $contract) {
                try { app(\App\Services\AutomaticMembershipBilling::class)->reconcile($contract); }
                catch (\Throwable $e) { report($e); }
            }
        });
});
Schedule::command('memberships:sync-payments')->everyFiveMinutes()->withoutOverlapping();
Artisan::command('memberships:expire-payment-links', function () {
    \App\Models\MembershipCollection::where('status','open')->where('expires_at','<=',now())->chunkById(100,function($orders) {
        foreach($orders as $order) {
            try { app(\App\Services\MembershipCollections::class)->expireDue($order); }
            catch(\Throwable $e) { report($e); }
        }
    });
})->purpose('Close timed membership checkouts without cancelling existing access');
Schedule::command('memberships:expire-payment-links')->everyMinute()->withoutOverlapping();
Schedule::command('business-wallets:sync-wise')->everyFiveMinutes()->withoutOverlapping();

Schedule::command('backup:run --only-db')->daily()->at('01:30');

// Every scheduled minute in this file is a multiple of five. The host's cron cannot fire more
// often than every five minutes, so schedule:run only ever sees :00, :05, :10
// and so on; a task due at :17 or :41 is never due at any of them and is
// silently skipped for ever. tests/Feature/ScheduleFitsFiveMinuteCronTest.php
// pins this.

// Stripe's hosted invoice/receipt link for payments it collected. Membership
// invoices store theirs straight from the webhook; one-off charges are resolved
// here instead of during checkout, so a booking can never fail because a Stripe
// lookup did. Hourly means a new charge has its receipt within the hour, and
// history fills in over the first passes. Off the hour, and capped at 100 rows
// (up to two Stripe calls each), so a pass stays well under a minute and never
// lands on top of the midnight tasks.
Schedule::command('payments:backfill-stripe-urls --limit=100')->hourlyAt(35)->withoutOverlapping();

// Upload records whose file is already gone. Deletes no files, so it is safe to
// run unattended. The unreferenced-file sweep is deliberately NOT scheduled:
// it needs --delete-unreferenced and a human who has read its --dry-run first.
Schedule::command('uploads:prune')->dailyAt('03:10');

Schedule::call(function () {
    \App\Models\Business::where('plan_override', 'premium')->where('plan_override_expires_on', '<', now()->toDateString())
        ->eachById(fn ($business) => \App\Support\ComplimentaryPlanExpiry::expire($business));
})->everyMinute()->name('complimentary-premium-expiry')->withoutOverlapping();

// Contract uploads nobody attached to an agreement. Only unlinked rows are
// ever considered, so a contract in use is never at risk.
Schedule::command('contracts:prune-temporary')->dailyAt('03:25');

// A closed browser must not leave an open support audit/session indefinitely.
Schedule::call(function () {
    \App\Models\BusinessSupportSession::whereNull('ended_at')->where('expires_at', '<=', now())
        ->eachById(fn ($session) => $session->finish('expired'));
})->everyMinute()->name('business-support-expiry')->withoutOverlapping();

Artisan::command('payments:sync-processing-costs {--limit=50}', function () {
    $ids = \App\Models\Payment::where(fn($q)=>$q->where('financial_context->processing_fee_policy', \App\Services\StripeProcessingFees::POLICY)
        ->orWhere(fn($q)=>$q->where('source_type','hosted_game')->whereNull('booking_id')->where('type','commission')->where('recipient','@bookboll')))
        ->where('method','online')->whereNotNull('charge_id')->whereIn('type',['full','remaining','deposit','commission'])
        ->where(fn($q)=>$q->whereNull('processing_cost')->orWhere('processing_cost->status','!=','confirmed'))
        ->orderBy('id')->limit(min(200,max(1,(int)$this->option('limit'))))->pluck('charge_id')->unique();
    foreach($ids as $id) { try { app(\App\Services\StripeProcessingFees::class)->sync($id); } catch(\Throwable $e) { report($e); $this->warn('Processing cost pending for '.$id); } }
})->purpose('Reconcile actual Stripe costs for new-policy bookings only');
Schedule::command('payments:sync-processing-costs')->everyMinute()->withoutOverlapping();

Artisan::command('payments:sync-customer-refunds', function () {
    app(\App\Services\RefundCardDelivery::class)->run();
    $service = app(\App\Services\CustomerBookingCancellation::class);
    $ids = \Illuminate\Support\Facades\DB::table($service::TABLE)->where('next_attempt_at','<=',now())
        ->orderBy('next_attempt_at')->limit(50)->pluck('booking_id');
    foreach ($ids as $id) {
        try { $service->process($id); } catch (\Throwable $e) { report($e); }
    }
    $bankRefunds=\App\Models\CustomerCreditBankRefund::whereNotIn('status',['succeeded','failed','canceled'])->orderBy('updated_at')->limit(50)->get();
    foreach($bankRefunds as $refund) {
        try { app(\App\Services\CustomerCreditBankRefunds::class)->sync($refund); } catch(\Throwable $e) { report($e); }
    }
})->purpose('Reconcile outstanding customer booking and credit bank refunds');
Schedule::command('payments:sync-customer-refunds')->everyMinute()->withoutOverlapping();

// Polling covers missed webhooks and Stripe clearing changes. This only reads Stripe.
Artisan::command('business-wallets:sync-stripe {--limit=100}', function () {
    $result = app(\App\Services\StripeWalletAvailability::class)->reconcile(min(500, max(1, (int)$this->option('limit'))));
    $this->info(json_encode($result));
    return $result['errors'] ? 1 : 0;
})->purpose('Reconcile wallet receipt availability and automatic Stripe payouts without moving money');
Schedule::command('business-wallets:sync-stripe')->everyFiveMinutes()->withoutOverlapping();

Artisan::command('customer-wallets:reconcile', function () {
    $service=app(\App\Services\CustomerBookingCredit::class);
    \App\Models\CustomerBookingCredit::with('payment')->where('amount_minor',0)->eachById(function($credit)use($service){
        try { if($credit->payment)$service->syncPayment($credit->payment); } catch(\Throwable $e){report($e);}
    });
    $service->reconcileReturns();
})->purpose('Reconcile customer credit and funded returns without moving money');
Schedule::command('customer-wallets:reconcile')->everyFiveMinutes()->withoutOverlapping();

Artisan::command('business-wallets:reconcile-system-fees {--business=}', function () {
    $result = app(\App\Services\SystemFeeCollections::class)->reconcile($this->option('business') ? (int) $this->option('business') : null);
    $this->info(json_encode($result));
    return $result['errors'] ? 1 : 0;
})->purpose('Post system fees once and reconcile collected fees into company cash without moving money');
Schedule::command('business-wallets:reconcile-system-fees')->everyFiveMinutes()->withoutOverlapping();

// Card-sized copies of uploaded photos (see ImageVariantService). New uploads
// get theirs at upload time; this catches photos written by the admin panel or
// imports, and works through the pre-existing backlog a few hundred at a time.
// Off the hour and withoutOverlapping for the same reasons as the Stripe sweep.
Schedule::command('images:variants --limit=300')->hourlyAt(45)->withoutOverlapping();

Artisan::command('events:expire-waitlist-offers', function () {
    $this->info('Expired offers: '.app(\App\Services\EventJoinPaymentService::class)->expireWaitlistOffers());
})->purpose('Release unanswered event places and notify the next waiting player');
Schedule::command('events:expire-waitlist-offers')->everyMinute()->withoutOverlapping();
