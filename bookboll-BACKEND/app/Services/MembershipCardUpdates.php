<?php

namespace App\Services;

use App\Models\Business;
use App\Models\ClassProgram;
use App\Models\MembershipCardSetup;
use App\Models\MembershipCollection;
use App\Support\MembershipListingPolicy;
use App\Support\StorefrontUrl;
use Illuminate\Support\Facades\DB;

class MembershipCardUpdates
{
    public function __construct(private MembershipCheckoutGateway $gateway) {}

    public static function eligible(array $state): bool
    {
        if (!in_array($state['status'] ?? '', ['trialing','active','past_due','unpaid'], true) || !empty($state['billing_complete'])) return false;
        $end = (int)($state['period_end'] ?? 0);
        return empty($state['cancel_at']) || ($end && $state['cancel_at'] > $end);
    }

    private function owner(int $customer, int $member, ?string $brand): MembershipCollection
    {
        $contract = MembershipCollection::where('customer_id',$customer)->where('member_id',$member)
            ->whereNotNull('stripe_subscription_id')->lockForUpdate()->firstOrFail();
        abort_unless(MembershipListingPolicy::matchesBrand(ClassProgram::findOrFail($contract->program_id), $brand),404);
        return $contract;
    }

    private function subscription(MembershipCollection $contract): array
    {
        $sub = $this->gateway->subscription($contract->stripe_subscription_id);
        abort_unless(($sub['id'] ?? '') === $contract->stripe_subscription_id && !empty($sub['customer'])
            && $sub['customer'] === ($contract->billing_state['stripe_customer'] ?? null)
            && ($sub['metadata']['source'] ?? '') === 'member_subscription' && ($sub['metadata']['reference'] ?? '') === $contract->reference,
            409,'This membership’s Stripe billing details could not be verified.');
        return $sub;
    }

    private function future(MembershipCollection $contract, array $sub): bool
    {
        $end = (int)($sub['current_period_end'] ?? $sub['items']['data'][0]['current_period_end'] ?? 0);
        $stop = !empty($sub['cancel_at_period_end']) ? $end : ($sub['cancel_at'] ?? 0);
        return $contract->status === 'subscribed' && self::eligible(['status'=>$sub['status'],'period_end'=>$end,
            'cancel_at'=>$stop,'billing_complete'=>$contract->billing_state['billing_complete'] ?? false]);
    }

    private function metadata(MembershipCardSetup $setup, MembershipCollection $contract): array
    {
        return ['source'=>'membership_card_setup','reference'=>$setup->reference,'contract'=>$contract->reference,'subscription'=>$setup->stripe_subscription_id];
    }

    private function defaultMethod(array $sub): ?string
    {
        return $sub['default_payment_method'] ?? $sub['default_source'] ?? null;
    }

    public function start(int $customer, int $member, ?string $brand, string $reference): string
    {
        // Commit consent before requesting a hosted session, so a retry can recover a lost Stripe response.
        $setup = DB::transaction(function () use ($customer,$member,$brand,$reference) {
            $contract = $this->owner($customer,$member,$brand);
            $prior = MembershipCardSetup::where('reference',$reference)->first();
            if ($prior) {
                abort_unless((int)$prior->contract_id === (int)$contract->id && (int)$prior->customer_id === $customer,404);
                abort_unless($prior->status === 'open',409,'This card update has already closed. Return to My memberships.');
                return $prior;
            }
            $sub = $this->subscription($contract);
            abort_unless($this->future($contract,$sub),409,'There are no future automatic payments to update.');
            $return = StorefrontUrl::path('/my-memberships', $brand ? Business::find($contract->business_id) : null);
            $return .= (str_contains($return,'?') ? '&' : '?').http_build_query(['card_setup'=>$reference,'member'=>$member]);
            MembershipCardSetup::where('contract_id',$contract->id)->where('status','open')->update(['status'=>'superseded']);
            return MembershipCardSetup::create(['reference'=>$reference,'contract_id'=>$contract->id,'customer_id'=>$customer,
                'stripe_subscription_id'=>$sub['id'],'stripe_customer_id'=>$sub['customer'],'previous_method'=>$this->defaultMethod($sub),
                'return_url'=>$return,'status'=>'open','consent_version'=>'membership-future-charges-v1','consented_at'=>now()]);
        },3);

        return DB::transaction(function () use ($setup) {
            $contract = MembershipCollection::whereKey($setup->contract_id)->lockForUpdate()->firstOrFail();
            $setup = MembershipCardSetup::whereKey($setup->id)->lockForUpdate()->firstOrFail();
            abort_unless($setup->status === 'open',409,'A newer card update has replaced this one.');
            $session = $setup->session_id ? $this->gateway->cardSetup($setup->session_id)
                : $this->gateway->createCardSetup($setup->stripe_customer_id,$contract->currency,$this->metadata($setup,$contract),$setup->return_url);
            $this->checkSession($session,$setup,$contract);
            $url = $session['url'] ?? null;
            abort_unless($session['status'] === 'open' && $url && parse_url($url,PHP_URL_SCHEME) === 'https'
                && parse_url($url,PHP_URL_HOST) === 'checkout.stripe.com',409,'This card setup has closed. Return to My memberships.');
            if (!$setup->session_id) $setup->update(['session_id'=>$session['id']]);
            return $url;
        },3);
    }

    private function checkSession(array $session, MembershipCardSetup $setup, MembershipCollection $contract): void
    {
        abort_unless(str_starts_with($session['id'] ?? '', 'cs_') && (!$setup->session_id || $session['id'] === $setup->session_id)
            && ($session['mode'] ?? '') === 'setup' && ($session['customer'] ?? '') === $setup->stripe_customer_id
            && !array_diff_assoc($this->metadata($setup,$contract),$session['metadata'] ?? []),409,'Stripe card setup does not match this membership.');
    }

    public function confirm(int $customer, int $member, ?string $brand, string $reference, bool $cancelled): array
    {
        return DB::transaction(function () use ($customer,$member,$brand,$reference,$cancelled) {
            $contract = $this->owner($customer,$member,$brand);
            $setup = MembershipCardSetup::where('contract_id',$contract->id)->where('customer_id',$customer)
                ->where('reference',$reference)->lockForUpdate()->firstOrFail();
            return $this->resolve($contract,$setup,$cancelled);
        },3);
    }

    public function webhook(string $reference,string $sessionId): void
    {
        DB::transaction(function () use ($reference,$sessionId) {
            $record = MembershipCardSetup::where('reference',$reference)->firstOrFail();
            $contract = MembershipCollection::whereKey($record->contract_id)->lockForUpdate()->firstOrFail();
            $setup = MembershipCardSetup::whereKey($record->id)->lockForUpdate()->firstOrFail();
            if ($setup->status !== 'open') return;
            abort_unless($setup->session_id && $setup->session_id === $sessionId,409,'The saved card session is not ready or does not match.');
            $this->resolve($contract,$setup,false);
        },3);
    }

    // Called under the contract and setup locks by the authenticated return and by signed Stripe events.
    private function resolve(MembershipCollection $contract, MembershipCardSetup $setup, bool $cancelled): array
    {
        if ($setup->status === 'open') {
            abort_unless($setup->session_id && $setup->consented_at && $setup->consent_version === 'membership-future-charges-v1',409,'This card update is not ready.');
            $session = $this->gateway->cardSetup($setup->session_id);
            $this->checkSession($session,$setup,$contract);
            if ($session['status'] === 'expired' || ($cancelled && $session['status'] === 'open')) {
                $setup->update(['status'=>$session['status'] === 'expired' ? 'expired' : 'cancelled']);
            } elseif ($session['status'] === 'complete') {
                $this->apply($contract,$setup,$session);
            }
        }
        return ['status'=>$setup->status,'card_brand'=>$setup->card_brand,'card_last4'=>$setup->card_last4];
    }

    private function apply(MembershipCollection $contract, MembershipCardSetup $setup, array $session): void
    {
        $intent = $session['setup_intent'] ?? [];
        $method = $intent['payment_method'] ?? [];
        $sub = $this->subscription($contract);
        abort_unless(is_array($intent) && ($intent['status'] ?? '') === 'succeeded' && ($intent['usage'] ?? '') === 'off_session'
            && ($intent['customer'] ?? '') === $setup->stripe_customer_id && is_array($method) && ($method['type'] ?? '') === 'card'
            && str_starts_with($method['id'] ?? '', 'pm_') && ($method['customer'] ?? '') === $setup->stripe_customer_id
            && !array_diff_assoc($this->metadata($setup,$contract),$intent['metadata'] ?? [])
            && $sub['id'] === $setup->stripe_subscription_id && $sub['customer'] === $setup->stripe_customer_id
            && is_bool($sub['livemode'] ?? null) && $sub['livemode'] === ($session['livemode'] ?? null)
            && $sub['livemode'] === ($intent['livemode'] ?? null) && $sub['livemode'] === ($method['livemode'] ?? null),
            409,'Stripe has not confirmed this card for the membership’s future charges.');
        if (!$this->future($contract,$sub)) {
            $setup->update(['status'=>'ended']);
            return;
        }
        $current = $this->defaultMethod($sub);
        if ($current !== $method['id'] && $current !== $setup->previous_method) {
            $setup->update(['status'=>'superseded']);
            return;
        }
        if ($current !== $method['id']) {
            $updated = $this->gateway->updateSubscriptionCard($sub['id'],$method['id'],$setup->reference);
            abort_unless(($updated['id'] ?? '') === $sub['id'] && ($updated['customer'] ?? '') === $sub['customer']
                && ($updated['default_payment_method'] ?? '') === $method['id'],409,'Stripe has not confirmed the updated subscription card.');
        }
        $setup->update(['status'=>'applied','applied_at'=>now(),'card_brand'=>$method['card']['brand'] ?? null,'card_last4'=>$method['card']['last4'] ?? null]);
    }
}

