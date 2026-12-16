<?php

namespace App\Http\Controllers\Admin;

use App\Models\{Business, BusinessWalletDebt, ClassProgram, FinancialContract, ProviderMember, ProviderMemberPayment};
use App\Services\PaymentReportService;
use App\Support\{AccessScope, AccountAdministration, BusinessSupport, MembershipContractOwner, MembershipListingPolicy, Money, PaymentRefundAccess};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class MemberReceiptReviewController
{
    public function __invoke(Request $request, int $id, PaymentReportService $report)
    {
        $actor = $request->user();
        abort_unless(PaymentRefundAccess::allows($actor) && !BusinessSupport::session()
            && $actor->hasAnyCapability(['view_subscriptions','manage_subscriptions']), 403);
        $save = $request->isMethod('post');
        if ($save) $request->validate(['reason'=>'required|string|min:8|max:500', 'proof'=>'required|string|size:64']);

        return DB::transaction(function () use ($request, $actor, $save, $id, $report) {
            $receipt = ProviderMemberPayment::whereKey($id)->when($save, fn($q)=>$q->lockForUpdate())->firstOrFail();
            $member = ProviderMember::findOrFail($receipt->member_id);
            MembershipListingPolicy::scope(ClassProgram::query(), $actor)->whereKey($member->program_id)->firstOrFail();
            $pinned = AccessScope::pinnedProgramIds($actor);
            abort_if($pinned && !in_array($member->program_id, $pinned), 404);
            $context = $receipt->financial_context ?? [];
            $result = function ($state, $message, $extra = []) use ($save) {
                abort_if($save, 409, 'Review changed. Reopen the receipt.');
                return ['data'=>['state'=>$state, 'message'=>$message] + $extra];
            };
            if ($receipt->method === 'account_credit') {
                $payment = $receipt->reference ? $report->authorizedQuery($actor)
                    ->where('payments.method','account_credit')->where('payments.source_type','membership')
                    ->where('payments.payment_id',$receipt->reference)->first() : null;
                if ($payment && (int)($payment->financial_context['member_id'] ?? 0) === (int)$member->id) {
                    return $result('resolved','Included in the original credit payment.', ['reference'=>$receipt->reference]);
                }
                return $result('open','Check the credit reference against the member’s payment history. Do not collect again.');
            }
            if ($receipt->method === 'stripe' || array_key_exists('business_id',$context)
                || isset($context['report_owner']) || BusinessWalletDebt::where('event_key','member-offline:'.$id)->exists()) {
                return $result('resolved','Original payment already classified.');
            }
            if (!AccessScope::isGlobal($actor)) {
                return $result('open','Ask an unrestricted platform admin to verify the original seller.');
            }
            $contract = FinancialContract::where('subject_type','member')->where('subject_id',$member->id)
                ->where('created_at','<=',$receipt->created_at)->when($save, fn($q)=>$q->lockForUpdate())->first();
            // A backdated collection has no reliable time of day. Do not use a later owner.
            if ($contract && $receipt->paid_on !== $receipt->created_at->toDateString()
                && (!$receipt->paid_on || $receipt->paid_on > $receipt->created_at->toDateString()
                    || $contract->created_at->toDateString() >= $receipt->paid_on
                    || $contract->assignments()->where('effective_at','>=',$receipt->paid_on)->where('effective_at','<=',$receipt->created_at)->exists())) {
                $contract = null;
            }
            $owner = $contract ? MembershipContractOwner::effective($contract, $receipt->created_at) : [];
            $businessId = $owner['business_id'] ?? null;
            $business = $businessId ? Business::find($businessId) : null;
            $amount = Money::toMinor($receipt->amount, $member->currency);
            $fee = (int)$receipt->platform_fee_minor;
            if (!array_key_exists('business_id',$owner) || ($owner['operator'] ?? '') !== ($businessId ? 'provider' : 'bookboll')
                || ($businessId && !$business) || $receipt->voided_at || (float)$receipt->reversed_amount > 0
                || $amount <= 0 || $fee < 0 || $fee > $amount || (!$businessId && $fee)) {
                return $result('open','Original seller or amount unverified. Compare the signed contract and original receipt before escalating to finance.');
            }
            $proposal = [
                'business_id'=>$businessId, 'business_name'=>$business?->name ?? 'Bookboll',
                'contract_id'=>$contract->id, 'version'=>$owner['ownership_version'],
                'receipt_id'=>$id, 'member_id'=>$member->id, 'recorded_at'=>$receipt->created_at->toIso8601String(),
                'currency'=>$member->currency, 'gross'=>Money::toMajor($amount,$member->currency),
                'fee'=>Money::toMajor($fee,$member->currency), 'net'=>Money::toMajor($amount-$fee,$member->currency),
            ];
            $proof = hash('sha256',json_encode($proposal,JSON_THROW_ON_ERROR));
            if (!$save) return $result('action','Original seller missing.', $proposal + ['proof'=>$proof]);
            abort_unless(hash_equals($proof,$request->proof),409,'Ownership changed. Reopen the receipt.');
            // Reporting evidence only. Do not change the contract, debt or wallet postings.
            $context['report_owner'] = $proposal + ['reviewed_by'=>$actor->id,'reviewed_at'=>now()->toIso8601String()];
            $receipt->update(['financial_context'=>$context]);
            AccountAdministration::audit($request,'payment.receipt_review','provider_member_payment',$id,
                $context['report_owner'] + ['reason'=>$request->reason]);
            return ['data'=>['state'=>'resolved','message'=>'Seller confirmed. Report updated.']];
        });
    }
}
