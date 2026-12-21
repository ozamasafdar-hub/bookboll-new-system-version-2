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
    public function rows(User $actor, array &$creditReferences = [], ?array &$settledFees = null): array
    {
        if (!$actor->hasAnyCapability(['view_subscriptions','manage_subscriptions'])) return [];
        $programs = MembershipListingPolicy::scope(ClassProgram::query(), $actor);
        $platform = AccessScope::isPlatform($actor);
        $businessId = $platform ? null : AccessScope::businessId($actor);
        $receipts = ProviderMemberPayment::query()
            ->join('provider_members as member', 'member.id', '=', 'provider_member_payments.member_id')
            ->where(function($q) use($programs,$actor,$businessId) {
                $q->whereIn('member.program_id',$programs->select('id'));
                if($actor->hasRole('provider_admin') && $businessId) $q->orWhere('provider_member_payments.financial_context->business_id',$businessId)
                    ->orWhereExists(fn($d)=>$d->selectRaw('1')->from('business_wallet_debts')->where('business_id',$businessId)
                        ->whereRaw("event_key = CONCAT('member-offline:', provider_member_payments.id)"));
            })
            ->where('provider_member_payments.method', '!=', 'stripe')
            ->get(['provider_member_payments.*','member.name as member_name','member.email as member_email',
                'member.program_id','member.currency']);
        if ($receipts->isEmpty()) return [];

        $listings = ClassProgram::with('venue')->whereIn('id', $receipts->pluck('program_id')->unique())->get()->keyBy('id');
        $debts = BusinessWalletDebt::whereIn('event_key', $receipts->map(fn ($r) => 'member-offline:'.$r->id))
            ->get(['event_key','business_id','wallet_entry_id','voided_at','conversion'])->keyBy('event_key');
        $businesses = \App\Models\Business::whereIn('id',$debts->pluck('business_id')->merge($receipts->map(fn($r)=>$r->financial_context['business_id'] ?? null))->filter()->unique())->get()->keyBy('id');
        // A credit checkout already has a payment. One or several period receipts
        // point to that same tender. Keep their MR numbers as search aliases only.
        $references = $receipts->where('method', 'account_credit')->pluck('reference')->filter()->unique();
        $sources = \App\Models\Payment::where('method', 'account_credit')->where('source_type', 'membership')
            ->whereIn('payment_id', $references)->get(['id','payment_id','financial_context'])->keyBy('payment_id');
        $rows = [];
        foreach ($receipts as $receipt) {
            $program = $listings[$receipt->program_id];
            $debt = $debts->get('member-offline:'.$receipt->id);
            $context=$receipt->financial_context ?? [];
            $isCredit = $receipt->method === 'account_credit';
            if ($isCredit) {
                $source = $sources->get($receipt->reference);
                if ($source && (int)($source->financial_context['member_id'] ?? 0) === (int)$receipt->member_id) {
                    $creditReferences[$source->id][] = 'MR-'.str_pad((string)$receipt->id, 6, '0', STR_PAD_LEFT);
                    continue;
                }
            }
            $correction = $context['report_owner'] ?? [];
            $verified = !$isCredit && (array_key_exists('business_id',$context) || $debt !== null || array_key_exists('business_id',$correction));
            $owner = array_key_exists('business_id',$context) ? $context['business_id'] : ($debt?->business_id ?? $correction['business_id'] ?? null);
            if (!$platform && (!$verified || (int)$owner !== (int)$businessId)) continue;
            $business=$owner ? $businesses->get($owner) : null;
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
                'business_id'=>$owner, 'business_name'=>$context['business_name'] ?? $business?->name ?? $correction['business_name'] ?? null, 'operator'=>$verified ? ($owner ? 'provider' : 'bookboll') : 'unknown',
                'method'=>match($receipt->method) {'bank_transfer'=>'wire_transfer','card_terminal'=>'card',default=>$receipt->method},
                'status'=>$receipt->voided_at ? 'voided' : 'paid', 'collection_kind'=>$isCredit ? 'other' : 'direct', 'source'=>'subscription',
                'type'=>'full', 'channel'=>'admin', 'sales_origin'=>'dashboard_unspecified', 'currency'=>$receipt->currency,
                'fee_rate'=>$receipt->platform_fee_rate, 'fee_source'=>$receipt->platform_fee_source,
                'source_receipt_ids'=>[], 'wallet_charge'=>false, 'can_collect'=>false, 'bulk_match'=>false,
                'booking_id'=>null, 'listing_id'=>null, 'subscription_id'=>null, 'sort_id'=>$receipt->id,
            ];
            if (!$verified) {
                $rows[]=$base+['id'=>$key.':review','category'=>'unclassified','recipient_kind'=>'unknown','recipient_label'=>'Needs review',
                    'allocation_type'=>$isCredit ? 'membership_credit' : 'offline_membership_collection','amount'=>Money::toMajor($gross,$receipt->currency),
                    'review_reason'=>$isCredit ? 'Credit payment not linked. Check the membership payment history.' : 'Original seller missing. Review the membership contract.'];
                continue;
            }
            $rows[] = $base + ['id'=>$key.':collection', 'category'=>$owner ? 'provider_manual' : 'owned_onsite',
                'allocation_type'=>'offline_membership_collection','recipient_kind'=>$owner ? 'provider' : 'bookboll',
                'recipient_label'=>$business?->name ?? $correction['business_name'] ?? 'Bookboll', 'amount'=>Money::toMajor($gross - $fee, $receipt->currency)];
            if ($fee > 0) {
                if ($settledFees !== null && $debt?->wallet_entry_id && !$debt->voided_at) {
                    $amount = \App\Support\PlatformFeeRevenue::postedMinor($debt->conversion, $receipt->currency, $fee);
                    if ($amount !== null) $settledFees[$key.':fee'] = $amount;
                }
                $rows[] = $base + ['id'=>$key.':fee', 'category'=>'provider_membership_fee', 'recipient_kind'=>'bookboll',
                    'allocation_type'=>'offline_membership_fee', 'recipient_label'=>'Bookboll', 'amount'=>Money::toMajor($fee, $receipt->currency),
                    'fee_posting'=>$receipt->voided_at || $debt?->voided_at ? 'voided' : ($debt?->wallet_entry_id ? 'posted' : ($debt ? 'awaiting_conversion' : 'assessed'))];
            }
        }
        return $rows;
    }
}
