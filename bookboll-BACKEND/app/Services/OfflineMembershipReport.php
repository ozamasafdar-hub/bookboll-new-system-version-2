<?php

namespace App\Services;

use App\Models\BusinessWalletDebt;
use App\Models\ClassProgram;
use App\Models\ProviderMemberPayment;
use App\Models\User;
use App\Support\AccessScope;
use App\Support\MembershipListingPolicy;
use App\Support\Money;

/** Project the original receipts into the ledger without posting another payment or wallet movement. */
final class OfflineMembershipReport
{
    public function rows(User $actor): array
    {
        if (!$actor->hasAnyCapability(['view_subscriptions','manage_subscriptions'])) return [];
        $programs = MembershipListingPolicy::scope(ClassProgram::query(), $actor);
        $receipts = ProviderMemberPayment::query()
            ->join('provider_members as member', 'member.id', '=', 'provider_member_payments.member_id')
            ->whereIn('member.program_id', $programs->select('id'))
            ->where('provider_member_payments.method', '!=', 'stripe')
            ->get(['provider_member_payments.*','member.name as member_name','member.email as member_email',
                'member.program_id','member.currency']);
        if ($receipts->isEmpty()) return [];

        $listings = ClassProgram::with('venue')->whereIn('id', $receipts->pluck('program_id')->unique())->get()->keyBy('id');
        $businesses = $listings->map(fn ($program) => MembershipListingPolicy::business($program));
        $debts = BusinessWalletDebt::whereIn('event_key', $receipts->map(fn ($r) => 'member-offline:'.$r->id))
            ->get(['event_key','business_id','wallet_entry_id','voided_at'])->keyBy('event_key');
        $platform = AccessScope::isPlatform($actor);
        $businessId = $platform ? null : AccessScope::businessId($actor);
        $rows = [];
        foreach ($receipts as $receipt) {
            $program = $listings[$receipt->program_id];
            $business = $businesses[$program->id];
            $debt = $debts->get('member-offline:'.$receipt->id);
            if (!$platform && $debt && (int)$debt->business_id !== (int)$businessId) continue;
            $owner = $debt->business_id ?? $business?->id;
            $key = 'member-receipt:'.$receipt->id;
            $reference = 'MR-'.str_pad((string)$receipt->id, 6, '0', STR_PAD_LEFT);
            $fee = (int)$receipt->platform_fee_minor;
            $gross = Money::toMinor($receipt->amount, $receipt->currency);
            $base = [
                'member_receipt_id'=>$receipt->id, 'source_payment_id'=>$key, 'display_reference'=>$reference,
                'created_at'=>$receipt->created_at?->toIso8601String(), 'payment_id'=>$reference, 'payment_date'=>$receipt->paid_on, 'row_kind'=>'allocation',
                'member_id'=>$receipt->member_id, 'program_id'=>(string)$program->id, 'membership_name'=>$program->name,
                'customer_name'=>$receipt->member_name, 'customer_email'=>$receipt->member_email, 'listing_name'=>$program->name,
                'venue_id'=>$program->venue_id ? (string)$program->venue_id : null, 'venue_name'=>$program->venue?->name,
                'business_id'=>$owner, 'business_name'=>$business?->name, 'operator'=>$owner ? 'provider' : 'bookboll',
                'method'=>match($receipt->method) {'bank_transfer'=>'wire_transfer','card_terminal'=>'card',default=>$receipt->method},
                'status'=>$receipt->voided_at ? 'voided' : 'paid', 'collection_kind'=>'direct', 'source'=>'subscription',
                'type'=>'full', 'channel'=>'admin', 'sales_origin'=>'dashboard_unspecified', 'currency'=>$receipt->currency,
                'fee_rate'=>$receipt->platform_fee_rate, 'fee_source'=>$receipt->platform_fee_source,
                'source_receipt_ids'=>[], 'wallet_charge'=>false, 'can_collect'=>false, 'bulk_match'=>false,
                'booking_id'=>null, 'listing_id'=>null, 'subscription_id'=>null, 'sort_id'=>$receipt->id,
            ];
            $rows[] = $base + ['id'=>$key.':collection', 'category'=>$owner ? 'provider_manual' : 'owned_onsite',
                'allocation_type'=>'offline_membership_collection','recipient_kind'=>$owner ? 'provider' : 'bookboll',
                'recipient_label'=>$business?->name ?? 'Bookboll', 'amount'=>Money::toMajor($gross - $fee, $receipt->currency)];
            if ($fee > 0) {
                $rows[] = $base + ['id'=>$key.':fee', 'category'=>'provider_membership_fee', 'recipient_kind'=>'bookboll',
                    'allocation_type'=>'offline_membership_fee', 'recipient_label'=>'Bookboll', 'amount'=>Money::toMajor($fee, $receipt->currency),
                    'fee_posting'=>$receipt->voided_at || $debt?->voided_at ? 'voided' : ($debt?->wallet_entry_id ? 'posted' : ($debt ? 'awaiting_conversion' : 'assessed'))];
            }
        }
        return $rows;
    }
}
