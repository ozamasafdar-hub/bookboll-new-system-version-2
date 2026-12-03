<?php

namespace App\Services;

use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\BusinessWalletDebt;
use App\Models\BusinessWalletEntry;
use App\Models\ProviderMember;
use App\Models\ProviderMemberPayment;
use App\Support\MembershipListingPolicy;
use App\Support\Money;

class MembershipOfflineFees
{
    public function record(ProviderMember $member, ProviderMemberPayment $receipt, ?float $expectedRate = null): void
    {
        $business = MembershipListingPolicy::business($member->program);
        $terms = \App\Support\CommissionPolicy::membershipRate($member->program, 'offline', $business);
        abort_if($expectedRate !== null && $expectedRate !== $terms['rate'],409,'The offline membership fee changed. Refresh the membership and review the fee.');
        $fee = Money::percentOf(Money::toMinor($receipt->amount, $member->currency), $terms['rate']);
        $receipt->update(['platform_fee_minor' => $fee, 'platform_fee_rate' => $terms['rate'], 'platform_fee_source' => $terms['source']]);
        if (! $business || ! $fee) {
            return;
        }
        Business::whereKey($business->id)->lockForUpdate()->firstOrFail();
        $debt = BusinessWalletDebt::create(['business_id' => $business->id, 'event_key' => 'member-offline:'.$receipt->id,
            'type' => 'membership_fee', 'currency' => $member->currency, 'amount_minor' => $fee]);
        $wallet = BusinessWallet::where('business_id', $business->id)->where('currency', $member->currency)
            ->whereHas('entries', fn ($q) => $q->where('type', 'online_payment')->where('metadata->settlement_version', 2))
            ->lockForUpdate()->first();
        if ($wallet) {
            $entry = app(BusinessWalletLedger::class)->entry($wallet, 'debt:'.$debt->id, 'offline_fee', -$fee, now(), [
                'description' => 'Offline membership fee', 'channel' => 'admin', 'metadata' => ['fee_type'=>'membership_fee','member_payment_id' => $receipt->id, 'fee_rate' => $terms['rate']]]);
            $debt->update(['wallet_entry_id' => $entry->id, 'converted_at' => now(), 'conversion' => ['currency' => $member->currency, 'amount_minor' => $fee, 'exchange_rate' => 1]]);
        }
    }

    public function void(ProviderMember $member, ProviderMemberPayment $receipt): void
    {
        $query = BusinessWalletDebt::where('event_key', 'member-offline:'.$receipt->id);
        $businessId = (clone $query)->value('business_id');
        if (! $businessId) {
            return;
        }
        Business::whereKey($businessId)->lockForUpdate()->firstOrFail();
        $debt = $query->lockForUpdate()->firstOrFail();
        if ($debt->wallet_entry_id) {
            $entry = BusinessWalletEntry::findOrFail($debt->wallet_entry_id);
            $wallet = BusinessWallet::whereKey($entry->wallet_id)->lockForUpdate()->firstOrFail();
            app(BusinessWalletLedger::class)->entry($wallet, 'member-void:'.$receipt->id, 'offline_fee', -$entry->amount_minor, now(), [
                'description' => 'Voided membership collection', 'channel' => 'admin', 'metadata' => $entry->metadata]);
        }
        $debt->update(['voided_at' => now()]);
    }
}
