<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\BusinessWalletDebt;
use App\Models\BusinessWalletEntry;
use App\Models\ClassProgram;
use App\Models\MembershipCollection;
use App\Models\Payment;
use App\Models\ProviderMember;
use App\Models\ProviderMemberPayment;
use App\Models\User;
use App\Support\AccessScope;
use App\Support\MembershipListingPolicy;
use App\Support\MembershipFinancialAccess;
use App\Support\Money;

final class TransactionRecords
{
    public function member(User $actor, ProviderMember $member, ?int $customerId = null): array
    {
        $account = $this->customer($actor, $customerId);

        return [
            'member_id' => $member->id, 'program_id' => $member->program_id,
            'program_name' => $member->program?->name, 'venue_name' => $member->program?->venue?->name,
            'name' => $member->name, 'email' => $member->email ?: $account?->email,
            'phone' => $member->phone ?: $account?->phone, 'customer_id' => $account?->id,
        ];
    }

    private function customer(User $actor, ?int $id): ?User
    {
        if (! $id || ! $actor->hasAnyCapability(['manage_customers'])) {
            return null;
        }

        return AccessScope::applyCustomerScope(User::whereHas('roles', fn ($roles) => $roles->where('name', 'customer')), $actor)->find($id, ['id', 'name', 'email', 'phone']);
    }

    public function paymentBooking(Payment $payment): ?Booking
    {
        if ($payment->booking || $payment->source_type !== 'wallet_fee') return $payment->booking;
        $id = $payment->financial_context['wallet_booking_id'] ?? null;
        return $id ? Booking::with(['user','listing','venue'])->find($id) : null;
    }

    public function booking(User $actor, Booking $booking): array
    {
        if (!$actor->hasAnyCapability(['view_bookings','manage_bookings','view_calendar'])
            || !AccessScope::canReadBooking($actor, $booking) || !$booking->user) {
            return [];
        }

        $guest = $booking->user;
        return [
            'name' => $guest->name, 'phone' => $guest->phone, 'email' => $guest->email,
            'customer_id' => $this->customer($actor, $guest->id)?->id,
            'booking_customer_id' => $guest->id,
            'listing_name' => $booking->listing?->name, 'venue_name' => $booking->venue?->name,
        ];
    }

    public function payment(User $actor, Payment $payment): array
    {
        return $this->paymentRecord($actor,$payment) + ['reward_sale'=>RewardSettlement::forPayment($payment)];
    }

    private function paymentRecord(User $actor, Payment $payment): array
    {
        $ctx = $payment->financial_context ?? [];
        if ($payment->source_type === 'membership') {
            $member = $this->visibleMember($actor, $ctx['member_id'] ?? null);
            if ($member && (int) $member->program_id === (int) ($ctx['program_id'] ?? 0)) {
                return $this->member($actor, $member, $ctx['customer_id'] ?? null);
            }

            return ['name' => $ctx['member_name'] ?? null, 'program_name' => $ctx['membership_title'] ?? null, 'venue_name' => $ctx['venue_name'] ?? null];
        }
        if ($booking = $this->paymentBooking($payment)) return $this->booking($actor, $booking);
        if ($payment->source_type === 'wallet_fee') return [];
        $account = $this->customer($actor, $payment->subscription?->user_id ?? $payment->user_id);

        return ['name' => $payment->subscription?->customer_name ?: $account?->name,
            'email' => $account?->email, 'phone' => $account?->phone, 'customer_id' => $account?->id,
            'program_name' => $payment->subscription?->program?->name];
    }

    public function document(User $actor, Payment $payment, array $records): ?array
    {
        if ($payment->status !== 'paid') {
            return null;
        }
        $ref = 'PAY-'.str_pad((string) $payment->id, 6, '0', STR_PAD_LEFT);
        if ($payment->source_type === 'membership' && ! empty($records['member_id'])) {
            $receipt = ProviderMemberPayment::where('member_id', $records['member_id'])->where('method', 'stripe')
                ->whereIn('request_id', MembershipCollection::where('payment_id', $payment->id)->select('reference'))->first();
            if ($receipt && (float)$receipt->amount===(float)$payment->amount) {
                return ['member_id' => $records['member_id'], 'receipt_id' => $receipt->id, 'reference' => $ref,
                    'amount' => $payment->amount, 'currency' => $payment->currency];
            }
        }
        if (app(CustomerDocuments::class)->eligible($payment)
            && $actor->hasCapability('accept_payments')) {
            return ['booking_id' => $payment->booking_id, 'payment_id' => $payment->id, 'reference' => $ref,
                'amount' => $payment->amount, 'currency' => $payment->currency ?: $payment->booking?->currency];
        }

        return null;
    }

    private function visibleMember(User $actor, ?int $id): ?ProviderMember
    {
        if (! $id || ! $actor->hasAnyCapability(['view_subscriptions', 'manage_subscriptions'])) {
            return null;
        }

        return MembershipFinancialAccess::financeQuery($actor)->with('program.venue')->find($id);
    }

    /** Resolve links once per statement page, including fees posted before the payment ID was stored on the entry. */
    public function attachWalletLinks(User $actor, $entries): void
    {
        if ($entries->isEmpty() || ! $actor->hasCapability('accept_payments')) {
            return;
        }

        $fees = BusinessWalletDebt::whereIn('wallet_entry_id', $entries->where('type', 'offline_fee')->pluck('id'))
            ->whereNotNull('charge_record_id')->pluck('charge_record_id', 'wallet_entry_id');
        $ids = $entries->mapWithKeys(fn ($entry) => [$entry->id => $entry->metadata['credit_payment_id'] ?? $entry->metadata['charge_record_id'] ?? $fees->get($entry->id) ?? $entry->payment_id]);
        $visible = app(PaymentReportService::class)->authorizedQuery($actor)->whereKey($ids->filter()->unique()->values()->all())->pluck('id')->flip();
        $receipts = $this->offlineReceiptMembers($actor, $entries->pluck('metadata.member_payment_id'));
        foreach ($entries as $entry) {
            $id = $ids->get($entry->id);
            $entry->setAttribute('source_payment_id', $visible->has($id) ? $id : null);
            $entry->setAttribute('receipt_member_id', $receipts->get($entry->metadata['member_payment_id'] ?? null));
        }
    }

    public function offlineReceiptMembers(User $actor, $receiptIds)
    {
        if (! $actor->hasCapability('accept_payments') || ! $actor->hasAnyCapability(['view_subscriptions', 'manage_subscriptions']) || $receiptIds->filter()->isEmpty()) {
            return collect();
        }

        return ProviderMemberPayment::whereKey($receiptIds->filter()->unique()->values()->all())
            ->whereIn('member_id', MembershipFinancialAccess::financeQuery($actor)->select('id'))->get()
            ->filter(fn($receipt)=>$this->canReadReceipt($actor,$receipt))->pluck('member_id','id');
    }

    public function walletEntry(User $actor, BusinessWalletEntry $entry): array
    {
        if ($entry->payment_id) {
            $p = app(PaymentReportService::class)->authorizedQuery($actor)->find($entry->metadata['credit_payment_id'] ?? $entry->payment_id);

            if (!$p) return [];
            $records = $this->payment($actor, $p);
            if (in_array($entry->type, ['online_payment','refund','retained_fee','fee_reversal'], true)) {
                $ids = app(BusinessWalletStatement::class)->paymentIdsForEntry($entry);
                $receipts = app(PaymentReportService::class)->authorizedQuery($actor)
                    ->whereKey($ids)->with('paymentRefund')->get();
                $records['refund_breakdown'] = \App\Support\ReceiptRefundEvidence::summary($receipts);
            }
            return $records;
        }
        if ($id = $entry->metadata['member_payment_id'] ?? null) {
            $receipt = ProviderMemberPayment::find($id);
            $member = $this->visibleMember($actor, $receipt?->member_id);
            if ($member && $this->canReadReceipt($actor,$receipt,$member)) {
                return $this->member($actor, $member) + ['receipt_id' => $receipt->id];
            }
        }
        $paymentId = $entry->metadata['charge_record_id'] ?? null;
        if (! $paymentId && $entry->type === 'offline_fee' && $entry->booking_id) {
            $paymentId = BusinessWalletDebt::where('wallet_entry_id', $entry->id)->value('charge_record_id');
        }
        if ($paymentId) {
            $payment = app(PaymentReportService::class)->authorizedQuery($actor)->find($paymentId);
            if ($payment) {
                return $this->payment($actor, $payment) + ['payment_id' => $payment->id];
            }
        }
        $u = $this->customer($actor, $entry->booking?->user_id);

        return $u ? ['name' => $u->name, 'customer_id' => $u->id, 'email' => $u->email, 'phone' => $u->phone] : [];
    }

    public function receipts(User $actor, ProviderMember $member)
    {
        if(!MembershipFinancialAccess::canReadMoney($actor,$member)) return collect();
        $receipts = $member->payments()->latest('id')->get();
        $orders = MembershipCollection::where('member_id', $member->id)->where('program_id', $member->program_id)
            ->whereIn('reference', $receipts->map(fn($r)=>$r->collection_reference ?: $r->request_id))->whereNotNull('payment_id')->get()->keyBy('reference');
        $visible=app(PaymentReportService::class)->authorizedQuery($actor)->whereKey($orders->pluck('payment_id')->all())->pluck('id')->flip();
        $receipts=$receipts->filter(fn($receipt)=>($order=$orders->get($receipt->collection_reference ?: $receipt->request_id))
            ? $visible->has($order->payment_id) : $this->canReadReceipt($actor,$receipt,$member));
        $entries = collect();
        $businessId=AccessScope::businessId($actor);
        if ($actor->hasAnyCapability(['view_wallet', 'manage_payouts']) && (AccessScope::isPlatform($actor)||$businessId)) {
            $entries = BusinessWalletEntry::with('wallet:id,business_id,currency')
                ->when(!AccessScope::isPlatform($actor),fn($q)=>$q->whereHas('wallet',fn($w)=>$w->where('business_id',$businessId)))
                ->where(function ($q) use ($orders, $receipts) {
                    $q->where(fn ($online) => $online->where('type', 'online_payment')->whereIn('payment_id', $orders->pluck('payment_id')))
                        ->orWhere(fn ($offline) => $offline->where('type', 'offline_fee')->where('amount_minor', '<', 0)->whereIn('metadata->member_payment_id', $receipts->modelKeys()));
                })->oldest('id')->get();
        }
        $online = $entries->whereNotNull('payment_id')->keyBy('payment_id');
        $offline = $entries->whereNull('payment_id')->keyBy(fn ($entry) => $entry->metadata['member_payment_id'] ?? '');

        $recorders = User::whereIn('id', $receipts->pluck('recorded_by')->filter()->unique())->pluck('name','id');
        $discounts = \Illuminate\Support\Facades\DB::table('provider_reward_sales')->where('kind','memberships')
            ->whereIn('source_id',$orders->pluck('id'))->pluck('discount_minor','source_id');
        return $receipts->map(function ($receipt) use ($orders, $online, $offline, $member, $recorders, $discounts) {
            $order = $orders->get($receipt->collection_reference ?: $receipt->request_id);
            $payment = $order?->payment_id;
            $entry = $payment ? $online->get($payment) : $offline->get($receipt->id);

            $origin = $order ? [
                'channel' => $order->channel === 'dashboard' ? ($order->terms['dashboard_origin'] ?? 'dashboard') : $order->channel,
                'reward_discount' => Money::toMajor((int)$discounts->get($order->id,0),$order->currency),
                'discounted_total' => Money::toMajor($order->amount_minor,$order->currency),
                'subscription_invoice' => (bool) ($order->contract_id && $order->stripe_invoice_id),
                'customer_id' => $order->customer_id,
                'link_creator_id' => $order->channel === 'dashboard' ? $order->actor_id : null,
            ] : null;

            return $receipt->toArray() + ['collection_origin'=>$origin, 'recorded_by_name'=>$recorders->get($receipt->recorded_by), 'payment_id' => $payment, 'platform_fee' => $receipt->platform_fee_minor === null ? null : Money::toMajor($receipt->platform_fee_minor, $member->currency),
                'wallet_record' => $entry ? ['id' => $entry->id, 'wallet' => $entry->wallet_id, 'business' => $entry->wallet->business_id, 'currency' => $entry->wallet->currency] : null];
        });
    }

    /** Offline receipts belong to the financial owner when recorded, never today's venue operator. */
    public function canReadReceipt(User $actor,ProviderMemberPayment $receipt,?ProviderMember $member=null): bool
    {
        if(AccessScope::isPlatform($actor)) return true;
        $business=AccessScope::businessId($actor);if(!$business)return false;
        if($receipt->method==='stripe' && ($payment=MembershipCollection::where('member_id',$receipt->member_id)
            ->where('reference',$receipt->collection_reference ?: $receipt->request_id)->whereNotNull('payment_id')->value('payment_id')))
            return app(PaymentReportService::class)->authorizedQuery($actor)->whereKey($payment)->exists();
        $context=$receipt->financial_context;
        if(is_string($context))$context=json_decode($context,true);
        if(is_array($context)&&array_key_exists('business_id',$context))return (int)$context['business_id']===(int)$business;
        $debt=BusinessWalletDebt::where('event_key','member-offline:'.$receipt->id)->first();
        if($debt)return (int)$debt->business_id===(int)$business;
        $contract=\App\Models\FinancialContract::where('subject_type','member')->where('subject_id',$receipt->member_id)->first();
        if($contract){
            $assignment=$contract->assignments()->where('effective_at','<=',$receipt->created_at)->latest('version')->first();
            $owner=$assignment ? (($assignment->terms['scope']??'')==='future_obligations'
                ? ($assignment->terms['financial_snapshot']['business_id']??null) : $assignment->business_id) : $contract->original_business_id;
            return (int)$owner===(int)$business;
        }
        $member??=ProviderMember::find($receipt->member_id);
        return $member && MembershipFinancialAccess::canReadMoney($actor,$member);
    }
}
