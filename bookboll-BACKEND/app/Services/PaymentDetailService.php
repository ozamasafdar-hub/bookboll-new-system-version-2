<?php
namespace App\Services;

use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Support\AccessScope;
use App\Support\Money;
use App\Support\PaymentRefundAccess;
use App\Support\PaymentReportRules;
use App\Support\StripeDocumentLink;

final class PaymentDetailService
{
    public function __construct(private PaymentReportService $report) {}

    public function find($actor, int $id): Payment
    {
        return $this->report->authorizedQuery($actor)->with(['booking.venue','booking.listing','booking.user',
            'subscription.program.venue','user','ownedAllocations','paymentRefund.requester','markedBy'])->findOrFail($id);
    }

    /** Includes siblings across pagination/filters, but never outside the actor's ledger. */
    public function details($actor, int $id, ?string $rowId = null, bool $preferProviderShare = false): array
    {
        $selected = $this->find($actor, $id);
        $anchor = $selected;
        if (!$selected->charge_id && !$selected->payment_intent_id && ($selected->booking_id || $selected->subscription_id)) {
            $siblings = $selected->booking_id ? Payment::where('booking_id', $selected->booking_id)->with('ownedAllocations')->get()
                : Payment::where('subscription_id', $selected->subscription_id)->get();
            $booking = $selected->booking;
            $facts = $booking ? array_merge($booking->getAttributes(), ['financial_context'=>$booking->financial_context ?? [], 'creation_context'=>$booking->creation_context ?? []]) : [];
            $classified = collect(PaymentReportRules::rows($siblings->map(fn ($p) => $this->report->raw($p))->all(), $facts))
                ->first(fn ($r) => (int)($r['source_payment_id'] ?? $r['id']) === $id);
            $links = $classified['source_receipt_ids'] ?? [];
            if (count($links) === 1) $anchor = $this->report->authorizedQuery($actor)->with('paymentRefund')->find((int)$links[0]) ?? $selected;
        }
        $connectionAnchor = $anchor;
        if (!$anchor->charge_id && !$anchor->payment_intent_id && $selected->booking_id) {
            $deposits = $this->report->authorizedQuery($actor)->where('booking_id',$selected->booking_id)
                ->where('type','deposit')->where('method','online')->get()
                ->filter(fn ($p) => $p->charge_id || $p->payment_intent_id);
            if ($deposits->map(fn ($p) => $p->charge_id ?: $p->payment_intent_id)->unique()->count() === 1)
                $connectionAnchor = $deposits->first();
        }
        $related = $this->report->authorizedQuery($actor)->where(function ($q) use ($selected, $connectionAnchor) {
            $q->where('id', $selected->id);
            if ($selected->booking_id) $q->orWhere('booking_id', $selected->booking_id);
            if ($selected->booking_id) $q->orWhere('financial_context->wallet_booking_id', $selected->booking_id);
            if ($selected->subscription_id) $q->orWhere('subscription_id', $selected->subscription_id);
            if ($connectionAnchor->charge_id) $q->orWhere('charge_id', $connectionAnchor->charge_id);
            if ($connectionAnchor->payment_intent_id) $q->orWhere('payment_intent_id', $connectionAnchor->payment_intent_id);
            if ($selected->booking?->checkout_reference)
                $q->orWhereHas('booking', fn ($b) => $b->where('checkout_reference',$selected->booking->checkout_reference));
        })->with(['booking.venue','booking.listing','booking.user','subscription.program.venue','user','ownedAllocations','paymentRefund.requester','markedBy'])->get();
        // A shared charge can have fee/share children without Stripe IDs. Include
        // those bookings' authorized siblings as well as their gross receipts.
        if ($related->pluck('booking_id')->filter()->unique()->count() > 1
            || $related->pluck('subscription_id')->filter()->unique()->count() > 1) {
            $related = $this->report->authorizedQuery($actor)->where(fn ($q) => $q->whereIn('id', $related->modelKeys())
                ->orWhereIn('booking_id', $related->pluck('booking_id')->filter()->unique())
                ->orWhereIn('financial_context->wallet_booking_id', $related->pluck('booking_id')->filter()->unique())
                ->orWhereIn('subscription_id', $related->pluck('subscription_id')->filter()->unique()))
                ->with(['booking.venue','booking.listing','booking.user','subscription.program.venue','user','ownedAllocations','paymentRefund.requester','markedBy'])->get();
        }
        $rows = [];
        $venueIds = AccessScope::allowedVenueIds($actor);
        $records = app(TransactionRecords::class);
        $costDetails = app(PaymentCostDetails::class);
        $costCache = [];
        $refundCache = [];
        foreach ($related->groupBy(fn ($p) => $p->booking_id ? 'b'.$p->booking_id : ($p->subscription_id ? 's'.$p->subscription_id : 'p'.$p->id)) as $group) {
            $booking = $group->first()->booking;
            $linkedBooking = $booking ?: $records->paymentBooking($group->first());
            $canOpenBooking = $linkedBooking && $actor->hasAnyCapability(['view_bookings','manage_bookings','view_calendar'])
                && AccessScope::canReadBooking($actor, $linkedBooking);
            $canCollectBooking = $linkedBooking && AccessScope::canCollectBooking($actor,$linkedBooking);
            // Classification may need excluded siblings, but they are not returned.
            $siblings = $booking ? Payment::where('booking_id', $booking->id)->with('ownedAllocations')->get()
                : ($group->first()->subscription_id ? Payment::where('subscription_id', $group->first()->subscription_id)->get() : $group);
            $facts = $booking ? array_merge($booking->getAttributes(), ['financial_context'=>$booking->financial_context ?? [], 'creation_context'=>$booking->creation_context ?? []]) : [];
            foreach (PaymentReportRules::rows($siblings->map(fn ($p) => $this->report->raw($p))->all(), $facts) as $row) {
                $payment = $group->firstWhere('id', (int)($row['source_payment_id'] ?? $row['id']));
                if (!$payment) continue;
                $row = $this->report->describe($row, $payment, true);
                $receiptIds = $row['source_receipt_ids'] ?? [];
                $refundReceipt = count($receiptIds) === 1 ? $group->firstWhere('id', (int)$receiptIds[0]) : $payment;
                $row['refund_evidence'] = $refundReceipt ? ($refundCache[$refundReceipt->id] ??= \App\Support\ReceiptRefundEvidence::forPayment($refundReceipt)) : null;
                $member = $payment->source_type === 'membership' ? $records->payment($actor, $payment) : null;
                $row['member_id'] = $member['member_id'] ?? null;
                $promotion = $booking?->promotion_snapshot ?? $payment->financial_context['promotion_snapshot'] ?? null;
                $row['promotion'] = is_array($promotion) && $promotion ? $promotion : null;
                $cost = $row['processing_cost'] ?? null;
                if ($cost && ($cost['payer'] === 'provider' || AccessScope::isPlatform($actor))) {
                    $receiptIds = $row['source_receipt_ids'] ?? [];
                    $feeReceipt = count($receiptIds) === 1 ? $group->firstWhere('id', (int)$receiptIds[0]) : $payment;
                    $settledCost = $feeReceipt?->processing_cost;
                    $row['cost_components'] = $feeReceipt ? ($costCache[$feeReceipt->id] ??= $costDetails->forPayment($feeReceipt)) : [];
                    $settlement = $settledCost['settlement_currency'] ?? null;
                    $confirmed = $cost['status'] === 'confirmed' && isset($cost['amount_minor']) && ($cost['currency'] ?? $payment->currency) === $row['currency'];
                    $row['gateway_fee'] = [
                        'payer' => $cost['payer'], 'confirmed' => $confirmed, 'currency' => $row['currency'],
                        'amount' => $confirmed ? Money::toMajor((int)$cost['amount_minor']-(int)($cost['dispute_amount_minor'] ?? 0), $row['currency']) : null,
                        'converted' => $settlement && $settlement !== $row['currency'],
                        'settlement_currency' => $settlement,
                        'settlement_amount' => $confirmed && $settlement && isset($settledCost['settlement_fee_minor'])
                            ? Money::toMajor((int)$settledCost['settlement_fee_minor'], $settlement) : null,
                    ];
                    if ($confirmed && $cost['payer'] === 'provider' && $row['category'] === 'provider_online' && $row['status'] === 'paid') {
                        $net = Money::toMinor($row['amount'], $row['currency']) - $cost['amount_minor'];
                        $row['gateway_fee']['net_share'] = Money::toMajor($net, $row['currency']);
                    }
                }
                $row['can_view_booking'] = !empty($row['booking_id']) ? $canOpenBooking
                    : $venueIds === null || in_array((int)$row['venue_id'], $venueIds, true);
                $row['can_collect'] = $row['can_collect'] && ($linkedBooking ? $canCollectBooking : $row['can_view_booking']);
                $row['relationship'] = $payment->id === $selected->id ? 'Same payment'
                    : ((($anchor->charge_id && $payment->charge_id === $anchor->charge_id)
                        || ($anchor->payment_intent_id && $payment->payment_intent_id === $anchor->payment_intent_id)) ? 'Same Stripe payment'
                        : ($payment->booking_id ? ($payment->booking_id === $selected->booking_id ? 'Same booking' : 'Connected booking') : 'Same membership'));
                $rows[] = $row;
            }
        }
        $rows = $this->report->withProcessorIdentity($actor, $this->report->withDocuments($actor, $rows));
        // A provider wallet entry is for one receipt, even when several bookings share its Stripe charge.
        $walletRows = [];
        $walletShare = null;
        if ($preferProviderShare) {
            $walletRows = array_values(array_filter($rows, fn ($r) =>
                (int)($r['source_payment_id'] ?? $r['id']) === $id ||
                (count($r['source_receipt_ids'] ?? []) === 1 && (int)$r['source_receipt_ids'][0] === $id)));
            $walletShare = collect($walletRows)->first(fn ($r) => $r['recipient_kind'] === 'provider' && $r['row_kind'] !== 'receipt'
                && ($rowId === null || (string)$r['id'] === $rowId));
        }
        $current = $walletShare ?? collect($rows)->first(fn ($r) => $rowId !== null ? (string)$r['id'] === $rowId : (int)($r['source_payment_id'] ?? $r['id']) === $id);
        abort_unless($current && ($walletShare || (int)($current['source_payment_id'] ?? $current['id']) === $id), 404);
        $source = $anchor;
        $refund = $source->paymentRefund;
        $refundSource = $source;
        if ($source->status==='refunded' && ($source->charge_id || $source->payment_intent_id)) {
            $refundSource=$related->first(fn($p)=>$p->status==='paid' && $p->method==='online' && !$p->payment_refund_id
                && (($source->charge_id && $p->charge_id===$source->charge_id)
                    || ($source->payment_intent_id && $p->payment_intent_id===$source->payment_intent_id))) ?? $source;
        }
        foreach ($rows as &$row) {
            if ((int)($row['source_payment_id'] ?? $row['id']) === $source->id
                || in_array($source->id, $row['source_receipt_ids'] ?? [])) {
                $row['stripe_receipt_url'] ??= StripeDocumentLink::sanitize($source->stripe_receipt_url);
            }
        }
        unset($row);
        $current['stripe_receipt_url'] ??= StripeDocumentLink::sanitize($source->stripe_receipt_url);
        $allocations = array_values(array_filter($rows, fn ($r) => $r['row_kind'] !== 'receipt'));
        $grouper = new \App\Support\PaymentReportGroups($allocations, AccessScope::isPlatform($actor));
        $groups = $grouper->entries($allocations, AccessScope::isPlatform($actor));
        $shared = collect($groups)->first(fn ($g) => isset($g['bookings'])
            && collect($g['allocations'] ?? collect($g['bookings'])->flatMap(fn ($b) => $b['allocations'])->all())
                ->contains(fn ($r) => (string)$r['id'] === (string)$current['id']
                    || ($current['row_kind'] === 'receipt' && in_array($id, $r['source_receipt_ids'] ?? []))));
        $current = $grouper->decorate($current);
        $providerPayments = $walletShare || !AccessScope::isPlatform($actor)
            ? \App\Support\ProviderPaymentView::entries($walletShare ? $walletRows : $allocations) : [];
        $providerPayment = collect($providerPayments)->first(fn ($entry) => collect($entry['allocations'])->contains(fn ($r) =>
            (string)$r['id'] === (string)$current['id'] || (int)($r['source_payment_id'] ?? $r['id']) === $id
            || in_array($id, $r['source_receipt_ids'] ?? [])));
        $offlineBreakdown = null;
        if (AccessScope::isPlatform($actor) && $current['method'] !== 'online' && $current['status'] === 'paid'
            && collect($allocations)->contains('wallet_charge', true)) {
            $offlineBreakdown = collect(\App\Support\ProviderPaymentView::entries($allocations))->first(fn ($entry) =>
                !$entry['is_adjustment'] && $entry['fee_amount'] > 0 && collect($entry['allocations'])->contains('id', $current['id']));
        }
        // Cash/arrival records must never inherit an associated online fee.
        $showProcessingCost = ($current['method'] ?? null) === 'online'
            && $source->method === 'online' && in_array($source->type, ['full', 'remaining','deposit','commission'], true)
            && (AccessScope::isPlatform($actor) || ($source->processing_cost['payer'] ?? null) === 'provider');
        $customer = $records->payment($actor,$selected);
        $bookings = $related->whereNotNull('booking_id')->pluck('booking','booking_id');
        $contacts = [];
        foreach (($providerPayment ?? $shared)['bookings'] ?? [] as $item) {
            $booking = $bookings->get($item['id']);
            if (!$booking || empty($item['allocations'][0]['can_view_booking'])) continue;
            if (isset($contacts[$booking->user_id])) {
                unset($contacts[$booking->user_id]['listing_name'], $contacts[$booking->user_id]['venue_name']);
                continue;
            }
            $contact = $booking->id === $selected->booking_id ? $customer : $records->booking($actor, $booking);
            if ($contact) $contacts[$booking->user_id] = $contact;
        }
        $receipts = $related->filter(fn ($p) => $p->id === $source->id || (!$preferProviderShare && $shared
            && ($source->charge_id ? $p->charge_id === $source->charge_id
                : ($source->payment_intent_id && $p->payment_intent_id === $source->payment_intent_id))));
        return ['booking_contacts'=>array_values($contacts), 'records'=>$customer, 'document'=>$records->document($actor,$selected,$customer), 'payment'=>$current, 'checkout_payment'=>$shared,
            'tax'=>\App\Support\SaleTax::receipts($receipts),
            'partial_receipts'=>empty($source->financial_context['partial_refund']) ? [] :
                \App\Models\PaymentRefund::where('source_payment_id',$source->id)->where('status','succeeded')
                    ->where('portion','>',0)->orderByDesc('id')->get()->map(fn($r)=>[
                        'refund_id'=>$r->id, 'payment_id'=>$source->id,
                        'tax_minor'=>$r->credit_context['partial']['tax']['tax_minor'] ?? null,
                        'factor'=>Money::factor($r->currency),
                    ] + $this->refundSummary($r))->all(),
            'refund_breakdown'=>\App\Support\ReceiptRefundEvidence::summary($receipts),
            'event_payment'=>$this->eventPayment($actor, $source),
            'booking_credit'=>$selected->method==='account_credit' ? [
                'currency'=>$selected->currency,'amount_minor'=>Money::toMinor($selected->amount,$selected->currency),'settlement_aud_minor'=>$selected->financial_context['credit_aud_minor']??0,
                'quote'=>$selected->financial_context['credit_rate']??null,
                'uses'=>\App\Models\CustomerBookingCreditUse::where('payment_id',$selected->id)->get()->map(fn($u)=>['id'=>$u->id,'amount_minor'=>$u->native_amount_minor ?? $u->amount_minor,'currency'=>$u->credit->native_currency ?: 'AUD','backing_aud_minor'=>$u->amount_minor,'settlement_aud_minor'=>$u->settlement_minor,'state'=>$u->state]),
                'customer_wallet_id'=>AccessScope::isPlatform($actor)?$selected->user_id:null,
            ] : null,
            'perspective'=>AccessScope::isPlatform($actor) ? 'platform' : 'provider',
            'offline_breakdown'=>$offlineBreakdown, 'provider_share_view'=>(bool)$walletShare, 'provider_payment'=>$providerPayment,
            'provider_payments'=>array_values(array_filter($providerPayments, fn ($entry) => $entry['id'] !== ($providerPayment['id'] ?? null))),
            'bulk_history'=>\App\Support\PaymentBulkRules::allows($actor) ? \Illuminate\Support\Facades\DB::table('payment_bulk_action_items as item')
                ->join('payment_bulk_actions as audit','audit.id','=','item.bulk_action_id')->where('item.payment_id',$id)
                ->orderByDesc('audit.id')->get(['audit.id','audit.actor_name','audit.action','audit.reason','audit.created_at','item.row_id','item.before','item.after'])
                ->map(fn ($entry) => array_merge((array)$entry,['before'=>json_decode($entry->before,true),'after'=>json_decode($entry->after,true)]))->all() : [],
            'review'=>app(PaymentReviewService::class)->information($actor,$id),
            'checkout_payments'=>array_values(array_filter($groups, fn ($g) => isset($g['bookings']) && $g['id'] !== ($shared['id'] ?? null)
                && $g['checkout_reference'] === ($shared['checkout_reference'] ?? null))),
            'online_group'=>$shared && $shared['kind'] === 'online' ? array_intersect_key($shared, array_flip(['amount','currency','booking_count','scoped'])) : null,
            'connected_transactions'=>array_values(array_filter($rows, fn ($r) => (string)$r['id'] !== (string)$current['id'])),
            'refund_source_payment_id'=>$refundSource->id,
            'reconciliation_payment_id'=>$source->method === 'online' && $source->charge_id && RefundReconciliation::allowed($actor) ? $source->id : null,
            'refund_review'=>\Illuminate\Support\Facades\DB::table('payment_refund_reviews')->where('payment_id',$source->id)->first(['status','reason','created_at']),
            'provider_offline_refunds_only'=>AccessScope::isProviderScoped($actor),
            'provider_refund_review_allowed'=>PaymentRefundAccess::canRefund($actor)
                && (PaymentRefundAccess::platform($actor) || (int)($source->financial_context['business_id']??0)===(int)AccessScope::businessId($actor)),
            'wallet_adjustments'=>$this->walletAdjustments($actor, $source),
            'processing_cost'=>$showProcessingCost ? $source->processing_cost : null,
            'cost_components'=>$showProcessingCost ? ($costCache[$source->id] ??= $costDetails->forPayment($source)) : [],
            'processing_cost_payment_id'=>$showProcessingCost && $source->processing_cost ? $source->id : null,
            'can_request_refund'=>$refundSource->source_type !== 'event_join' && PaymentRefundAccess::canRefund($actor) && ($refundSource->method === 'online' || ($refundSource->method==='account_credit' && $refundSource->source_type==='membership'))
                && ($refundSource->financial_context['partial_refund']['loss_minor'] ?? 0) < \App\Support\Money::toMinor($refundSource->amount,$refundSource->currency)
                && $refundSource->status === 'paid' && empty($refundSource->processor_adjustment['loss_minor']) && !$refundSource->paymentRefund && ($refundSource->charge_id || $refundSource->payment_intent_id || $refundSource->method==='account_credit'),
            'can_refresh_refund'=>PaymentRefundAccess::canRefund($actor) && (bool)$refund,
            'refund_disabled_reason'=>config('preview.enabled') && !\App\Support\WorkspaceStripeSandbox::enabled() ? 'Online refunds are currently unavailable. No refund has been submitted.' : null,
            'collection_restriction'=>\App\Support\BusinessSupport::session() ? 'Payments cannot be collected in a support session. Return to superadmin or sign in as an authorised business team member to record a payment.' : null,
            'collections'=>$related->filter(fn ($p) => $p->marked_paid_by && ($p->id === $selected->id
                || ($selected->method === 'online' && $p->method === 'online' && $p->charge_id === $source->charge_id)))
                ->map(fn ($p) => \App\Support\PaymentActionEvidence::collection($p))->values()->all(),
            'refund'=> $refund ? $this->refundSummary($refund) : null];
    }

    private function eventPayment($actor, Payment $payment): ?array
    {
        if ($payment->source_type !== 'event_join') return null;
        $context = $payment->financial_context ?? [];
        $game = \App\Support\EventAccessScope::apply(\App\Models\HostedGame::withUnpublished(), $actor)
            ->find($context['hosted_game_id'] ?? 0);
        $currency = strtoupper($payment->currency);
        $arrival = (int) ($context['arrival_due_minor'] ?? 0);
        $online = Money::toMinor($payment->amount, $currency);
        $credit = \App\Models\CustomerBookingCredit::where('payment_id', $payment->id)->where('source_type','event_earnings')->first();
        $refundStatus = $payment->paymentRefund?->status;
        $reversed = $payment->status === 'refunded' || $refundStatus === 'succeeded';
        $held = in_array($refundStatus, ['submitting','unknown','pending','requires_action'], true)
            || $game?->status === 'cancelled' || $game?->moderation_status === 'removed';
        $processorLoss = max(0, (int)($payment->processor_adjustment['loss_minor'] ?? 0));
        $processorState = $payment->processor_adjustment['state'] ?? null;
        return [
            'event_id'=>$game?->id, 'title'=>$context['event_title'] ?? $game?->title ?? 'Event spot',
            'host_name'=>$game?->host_name, 'payment_mode'=>$context['event_payment_mode'] ?? null,
            'currency'=>$currency, 'status'=>$payment->status, 'online_amount'=>Money::toMajor($online, $currency),
            'spot_price'=>Money::toMajor($online + $arrival, $currency),
            'platform_fee'=>Money::toMajor((int) ($context['platform_fee_minor'] ?? 0), $currency),
            'host_credit'=>Money::toMajor((int) ($context['host_credit_minor'] ?? 0), $currency),
            'arrival_due'=>Money::toMajor($arrival, $currency),
            'refunded'=>$reversed, 'refund_pending'=>$held && !$reversed,
            'processor_reversal_amount'=>Money::toMajor($processorLoss,$currency), 'processor_reversal_state'=>$processorState,
            'credit_status'=>$credit?->revoked_at || $reversed || ($processorLoss && $processorState==='refunded') ? 'reversed' : ($held || $processorLoss || $credit?->blocked_at ? 'held' : (!$credit ? 'awaiting_payment' : ($credit->available_at?->isFuture() ? 'after_event' : (!app(CustomerBookingCredit::class)->banked($credit)||!$credit->amount_minor?'awaiting_funds':'released')))),
            'credit_aud_minor'=>$credit?->amount_minor,
            'credit_available_at'=>$credit?->available_at?->toIso8601String(),
            'can_view_event'=>(bool) $game && $actor->hasAnyCapability(['moderate_events']),
        ];
    }

    /** Historical fees use the wallet's posted amount, including any subsequent reversal. */
    private function walletAdjustments($actor, Payment $source): array
    {
        $entries=\App\Models\BusinessWalletEntry::where(fn($q)=>$q->where('payment_id',$source->id)
                ->orWhere('metadata->charge_record_id',$source->id))
            ->where('type','retained_fee')->with('wallet')
            ->when(!AccessScope::isPlatform($actor),fn($q)=>$q->whereHas('wallet',
                fn($q)=>$q->where('business_id',AccessScope::businessId($actor) ?: 0)))->get();
        return $entries->unique(fn($entry)=>$entry->metadata['settlement_key'] ?? $entry->event_key)->values()->map(function($entry) {
            $returned=(int)\App\Models\BusinessWalletEntry::where('wallet_id',$entry->wallet_id)
                ->where('event_key',$entry->event_key.':release')->sum('amount_minor');
            $net=isset($entry->metadata['settlement_key'])
                ? (int)\App\Models\BusinessWalletEntry::where('wallet_id',$entry->wallet_id)
                    ->where('metadata->settlement_key',$entry->metadata['settlement_key'])->sum('amount_minor')
                : (int)$entry->amount_minor+$returned;
            return ['type'=>'cancellation_fee','label'=>'Retained refund fee',
                'currency'=>$entry->wallet->currency,'amount'=>Money::toMajor(max(0,-$net),$entry->wallet->currency),
                'payer'=>'provider','payer_label'=>'Provider','wallet_id'=>$entry->wallet_id,'business_id'=>$entry->wallet->business_id,'entry_id'=>$entry->id,
                'status'=>$net<0?'Deducted':'Reversed','recorded_at'=>$entry->created_at?->toIso8601String()];
        })->all();
    }

    public function refundSummary(PaymentRefund $r): array
    {
        return \App\Support\PaymentActionEvidence::refund($r);
    }
}
