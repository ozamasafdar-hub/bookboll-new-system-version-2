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
    public function terms(ProviderMember $member): array
    {
        $owner=\App\Support\MembershipContractOwner::snapshot($member);
        $business=!empty($owner['business_id']) ? Business::findOrFail($owner['business_id']) : null;
        $fee=$business ? ($owner['offline_platform_fee'] ?? \App\Support\CommissionPolicy::membershipRate($member->program,'offline',$business))
            : ['rate'=>0.0,'source'=>'bookboll_owned'];
        return ['business'=>$business,'owner'=>$owner,'rate'=>(float)$fee['rate'],'source'=>$fee['source']];
    }

    public function record(ProviderMember $member, ProviderMemberPayment $receipt, ?float $expectedRate = null): void
    {
        \Illuminate\Support\Facades\DB::transaction(fn()=> $this->recordLocked($member,$receipt,$expectedRate),3);
    }

    private function recordLocked(ProviderMember $member, ProviderMemberPayment $receipt, ?float $expectedRate): void
    {
        $receipt=ProviderMemberPayment::whereKey($receipt->id)->lockForUpdate()->firstOrFail();
        if (($receipt->financial_context['version'] ?? null) === 1) return;
        $terms=$this->terms($member);$business=$terms['business'];
        abort_if($expectedRate !== null && $expectedRate !== $terms['rate'],409,'The offline membership fee changed. Refresh the membership and review the fee.');
        $fee = Money::percentOf(Money::toMinor($receipt->amount, $member->currency), $terms['rate']);
        $receipt->update(['platform_fee_minor' => $fee, 'platform_fee_rate' => $terms['rate'], 'platform_fee_source' => $terms['source'],
            'financial_context'=>['version'=>1,'business_id'=>$business?->id,'business_name'=>$business?->name ?? 'Bookboll','operator'=>$business?'provider':'bookboll',
                'program_id'=>$member->program_id,'venue_id'=>$member->program->venue_id,'contract_owner'=>$terms['owner'],
                'currency'=>$member->currency,'total_minor'=>Money::toMinor($receipt->amount,$member->currency),'fee_minor'=>$fee,
                'fee_rate'=>$terms['rate'],'fee_source'=>$terms['source'],'recorded_at'=>now()->toIso8601String()]]);
        if (! $business || ! $fee) {
            return;
        }
        Business::whereKey($business->id)->lockForUpdate()->firstOrFail();
        $debt = BusinessWalletDebt::create(['business_id' => $business->id, 'event_key' => 'member-offline:'.$receipt->id,
            'type' => 'membership_fee', 'currency' => $member->currency, 'amount_minor' => $fee]);
        app(SettlementWalletLedger::class)->postKnownDebt($debt);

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
        SystemFeeCollections::schedule($businessId);
    }
}
