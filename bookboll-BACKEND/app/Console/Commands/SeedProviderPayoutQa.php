<?php

namespace App\Console\Commands;

use App\Models\{Booking, Business, BusinessMembership, BusinessWallet, Payment, PaymentRefund, User, Venue, Listing};
use App\Services\{BusinessWalletLedger, StripeProcessingFees};
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\{Auth, DB, Hash, Http, Storage};
use Spatie\Permission\Models\Role;

/** Explicit, one-time fixtures. Never calls Stripe or Wise or changes existing businesses. */
class SeedProviderPayoutQa extends Command
{
    protected $signature = 'preview:seed-provider-payout-qa';
    protected $description = 'Create two labelled, simulated provider payout fixtures in the Railway preview only';

    public function handle(): int
    {
        if (!config('preview.enabled') || !config('preview.workspace')
            || config('database.connections.mysql.database') !== 'bookboll_preview'
            || strlen((string)config('preview.admin_password')) < 20) {
            $this->error('Only the isolated bookboll_preview workspace is allowed.');
            return 1;
        }
        $marker = 'qa/provider-payout-20261130.json';
        if (Storage::disk('local')->exists($marker)) {
            $this->info('Provider payout QA already prepared; no records changed.');
            return 0;
        }
        Http::preventStrayRequests();
        $clock = CarbonImmutable::now();
        $previous = CarbonImmutable::parse('2026-10-10 09:00:00', 'UTC');
        $ledger = app(BusinessWalletLedger::class);
        try {
            $report = DB::transaction(function () use ($clock, $previous, $ledger) {
                $result = ['fixture' => 'Simulated QA only; no processor payment or bank transfer', 'providers' => []];
                Role::findOrCreate('provider_admin', 'web');
                foreach (['a', 'b'] as $key) {
                    $email = 'qa-payout-'.$key.'-20261130@example.com';
                    if (User::where('email', $email)->exists() || Business::where('username', 'qa-payout-'.$key.'-20261130')->exists()) {
                        throw new \RuntimeException('QA identity already exists without its completion marker; refusing to modify it.');
                    }
                    $owner = User::create(['name'=>'QA Payout '.strtoupper($key).' — 30 Nov', 'email'=>$email, 'status'=>'active',
                        'password'=>Hash::make(hash_hmac('sha256', $email, config('preview.admin_password'))), 'marketing_email'=>false, 'marketing_sms'=>false, 'marketing_whatsapp'=>false]);
                    $owner->assignRole('provider_admin');
                    $business = Business::create(['name'=>'QA Payout '.strtoupper($key).' — SIMULATED 30 Nov', 'username'=>'qa-payout-'.$key.'-20261130', 'owner_id'=>$owner->id, 'status'=>'active', 'plan'=>'free']);
                    BusinessMembership::create(['business_id'=>$business->id, 'user_id'=>$owner->id, 'role'=>'owner', 'scope'=>'all', 'status'=>'active']);
                    $venue = Venue::forceCreate(['name'=>'QA payout '.$key.' — private simulation', 'status'=>'active', 'business_id'=>$business->id, 'owner_user_id'=>$owner->id, 'operator_type'=>'provider', 'currency_override'=>'QAR', 'timezone_override'=>'Asia/Qatar']);
                    $listing = Listing::create(['name'=>'QA payout '.$key.' — NOT BOOKABLE', 'venue_id'=>$venue->id, 'status'=>'draft', 'base_price'=>100, 'capacity'=>1, 'slot_duration'=>60, 'payment_options'=>[], 'show_on_customer'=>false, 'show_on_marketplace'=>false, 'show_on_provider_site'=>false]);
                    Auth::setUser($owner);
                    request()->merge(['offline_fee_accepted'=>true]);
                    Carbon::setTestNow($previous); CarbonImmutable::setTestNow($previous);
                    $offline = $this->booking($owner, $venue, $listing, 'manual_admin');
                    $offline->update(['status'=>'cancelled']);
                    $ledger->offline($offline->fresh());
                    $cases = [['full', 'marketplace', null], ['full', 'site', $key === 'a' ? 'bookboll' : 'provider'], ['deposit', 'marketplace', 'provider'], ['deposit', 'site', 'bookboll']];
                    if ($key === 'b') $cases[] = ['full', 'site', null];
                    $rows = [];
                    foreach ($cases as [$method, $channel, $refundBy]) {
                        $b = $this->booking($owner, $venue, $listing, $channel === 'site' ? 'provider_site' : 'bookboll_web', $method);
                        $p = $this->receipt($b, $method);
                        $this->settle($p, $method === 'full' ? 4000 : 400, $method === 'full' ? 200 : 50);
                        if ($refundBy) {
                            $r = PaymentRefund::create(['source_payment_id'=>$p->id, 'requested_by'=>$owner->id, 'charge_id'=>$p->charge_id,
                                'idempotency_key'=>'qa-payout-refund-'.$p->id, 'amount_minor'=>(int)round($p->amount*100), 'currency'=>'QAR',
                                'status'=>'succeeded', 'requested_for'=>$refundBy, 'reason'=>'requested_by_customer', 'payment_ids'=>[$p->id], 'before'=>[]]);
                            $p->forceFill(['payment_refund_id'=>$r->id, 'status'=>'refunded'])->saveQuietly();
                            $ledger->refund($r, 'succeeded');
                            $b->update(['status'=>'cancelled']);
                        }
                        $rows[] = ['booking_id'=>$b->id, 'payment_id'=>$p->id, 'method'=>$method, 'channel'=>$channel, 'refund_by'=>$refundBy];
                    }
                    Carbon::setTestNow($clock); CarbonImmutable::setTestNow($clock);
                    $recent = $this->booking($owner, $venue, $listing, 'provider_site');
                    $recentPayment = $this->receipt($recent, 'full');
                    $this->settle($recentPayment, 4000, 200);
                    $w = BusinessWallet::where('business_id', $business->id)->where('currency','AUD')->sole();
                    $w->update(['bank_details'=>['country'=>'AU', 'bank_name'=>'QA simulated bank — no transfer', 'holder'=>$business->name, 'account'=>$key==='a'?'12345678':'23456789', 'routing'=>'062000'], 'bank_country'=>'AU', 'bank_last4'=>$key==='a'?'5678':'6789', 'auto_payout'=>true]);
                    $before = $ledger->balances($w);
                    $payout = $ledger->requestMonthEnd($w);
                    // Synthetic charges are deliberately not Stripe clearing evidence.
                    // They stay under process until independently verified; never invent a bank payout.
                    $result['providers'][] = ['key'=>$key, 'business_id'=>$business->id, 'owner_id'=>$owner->id, 'email'=>$email, 'venue_id'=>$venue->id, 'listing_id'=>$listing->id,
                        'wallet_id'=>$w->id, 'payout_id'=>$payout?->id, 'offline_booking_id'=>$offline->id, 'cases'=>$rows, 'recent_booking_id'=>$recent->id, 'recent_payment_id'=>$recentPayment->id,
                        'before_request'=>$before, 'after_request'=>$ledger->balances($w)];
                }
                return $result;
            });
            Storage::disk('local')->put($marker, json_encode($report, JSON_PRETTY_PRINT));
            $this->info(json_encode($report));
            return 0;
        } finally {
            Carbon::setTestNow(); CarbonImmutable::setTestNow(); Auth::forgetUser();
        }
    }

    private function booking(User $owner, Venue $venue, Listing $listing, string $origin, string $method = 'full'): Booking
    {
        return Booking::create(['user_id'=>$owner->id, 'created_by'=>$owner->id, 'venue_id'=>$venue->id, 'listing_id'=>$listing->id, 'date'=>now()->addDay()->toDateString(),
            'start_time'=>'17:00', 'end_time'=>'18:00', 'subtotal'=>100, 'total_price'=>100, 'currency'=>'QAR', 'status'=>'pending', 'origin'=>$origin,
            'commission_channel'=>$origin==='provider_site'?'site':'marketplace', 'commission_effective_pct'=>10, 'commission_fee_minor'=>1000, 'commission_currency'=>'QAR',
            'payment_method'=>$origin==='manual_admin'?'payment_skipped':($method==='full'?'online_payment':'deposit_remaining_on_arrival'),
            'notes'=>'QA PAYOUT SIMULATION — no real Stripe charge or bank transfer. Synthetic settlement evidence for hold and payout tests.']);
    }

    private function receipt(Booking $b, string $method): Payment
    {
        return Payment::create(['booking_id'=>$b->id, 'user_id'=>$b->user_id, 'amount'=>$method==='full'?100:10, 'currency'=>'QAR', 'type'=>$method, 'method'=>'online', 'status'=>'paid',
            'paid_at'=>now(), 'date'=>now(), 'charge_id'=>'qa_simulated_payout_'.$b->id, 'payment_id'=>'QA-SIMULATED-'.$b->id, 'notes'=>'QA simulation, not a Stripe payment']);
    }

    private function settle(Payment $p, int $gross, int $fee): void
    {
        app(StripeProcessingFees::class)->record(['id'=>$p->charge_id, 'currency'=>'qar', 'amount'=>(int)round($p->amount*100), 'paid'=>true, 'captured'=>true,
            'balance_transaction'=>['id'=>'qa_simulated_balance_'.$p->id, 'currency'=>'aud', 'amount'=>$gross, 'fee'=>$fee, 'net'=>$gross-$fee, 'exchange_rate'=>0.4,
                'fee_details'=>[['amount'=>$fee, 'currency'=>'aud', 'type'=>'stripe_fee', 'description'=>'QA simulated processing cost — not processor evidence']]]]);
        $p->refresh();
        $p->forceFill(['processing_cost'=>array_merge($p->processing_cost, ['source'=>'QA simulation — NOT Stripe API evidence'])])->saveQuietly();
    }
}
