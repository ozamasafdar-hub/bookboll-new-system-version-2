<?php
namespace App\Services;

use App\Models\Payment;
use App\Support\Money;

/** Read-only earnings projection. Stripe evidence is not evidence of cash received in Wise. */
class BookbollEarnings
{
    public function rows(): \Illuminate\Support\Collection
    {
        return $this->query()->orderByDesc('id')->get()->map(fn ($p) => $this->row($p));
    }

    public function query(): \Illuminate\Database\Eloquent\Builder
    {
        return Payment::where(fn($q)=>$q->where('financial_context->processing_fee_policy', StripeProcessingFees::POLICY)->orWhere('source_type','membership'))
            ->where('method', 'online')->whereNotNull('charge_id')
            ->whereIn('status', ['paid', 'refunded'])
            ->whereIn('type', ['full', 'remaining', 'deposit', 'commission'])
            ->with(['booking:id,booking_id,listing_id,venue_id', 'booking.listing:id,name', 'booking.venue:id,name', 'paymentRefund', 'wiseDepositShare']);
    }

    public function row(Payment $p, ?int $fx = null): array
    {
        $cost = $p->processing_cost ?? [];
        $confirmed = ($cost['status'] ?? '') === 'confirmed' && ($cost['settlement_currency'] ?? '') === 'AUD'
            && isset($cost['settlement_payment_minor'], $cost['settlement_bookboll_fee_minor'], $cost['settlement_fee_minor']);
        $forfeited=$p->source_type==='event_join' && !empty($p->financial_context['event_join_forfeited_at']);
        $owned = ($p->financial_context['operator'] ?? '') === 'bookboll' || $forfeited;
        $gross = $confirmed ? (int) $cost['settlement_payment_minor'] : null;
        $commission = $confirmed ? (int) $cost['settlement_bookboll_fee_minor'] : null;
        $processing = $confirmed ? (int) $cost['settlement_fee_minor'] : null;
        $refund = $p->paymentRefund;
        $payer = $cost['payer'] ?? null;
        if ($refund?->status === 'succeeded' && $refund->feePayer()) $payer = $refund->feePayer();
        $expense = $confirmed ? ($payer === 'bookboll' ? $processing : 0) : null;
        $earnings = $confirmed ? ($owned ? $gross : $commission) - $expense : null;
        $state = $confirmed ? 'Awaiting Wise reconciliation' : 'Awaiting Stripe evidence';
        $adjustment = 0;
        if (($refund && !in_array($refund->status, ['failed', 'canceled', 'cancelled'], true)) || (int) ($p->processor_adjustment['loss_minor'] ?? 0) > 0 || $p->status === 'refunded') {
            // A retained fee can be a provider debt, not received cash. Never make it withdrawable.
            $state = 'Refund / adjustment review';
            // The commission reversal and processing expense follow the saved fee decision.
            if ($confirmed && $refund && $refund->status === 'succeeded' && ($owned || !$refund->retainsBookbollFee())) {
                $adjustment = -($owned ? $gross : $commission);
                $earnings += $adjustment;
            }
        }
        if ($confirmed && $p->processor_adjustment && !($refund && !in_array($refund->status, ['failed', 'canceled'], true))) {
            $adjustment=-(int)round(($owned?$gross:$commission)*$p->processor_adjustment['loss_minor']/max(1,Money::toMinor($p->amount,$p->currency)));
            $earnings=($owned?$gross:$commission)-$expense+$adjustment;
        }
        if ($state === 'Awaiting Wise reconciliation' && $p->wiseDepositShare) {
            $state = 'Reconciled in Wise';
        }
        $fx ??= StripeReversalMovements::companyFx($p);
        if ($earnings !== null) $earnings += $fx;
        // Display the original agreement when available. Payouts use AUD ledger amounts.
        $originalCommission = $p->financial_context['net_fee_minor'] ?? null;
        if ($p->source_type !== 'membership' && isset($originalCommission)) {
            $originalCommission = SettlementWalletLedger::bookingFee($p);
        }
        $originalGross = Money::toMinor($p->amount, $p->currency);
        $originalProcessing = $confirmed ? ($cost['amount_minor'] ?? null) : null;

        return [
            'id'=>$p->id, 'payment_id'=>$p->id, 'payment_ref'=>$p->payment_id, 'booking_id'=>$p->booking_id,
            'booking_ref'=>$p->booking?->booking_id, 'listing_name'=>$p->financial_context['membership_title'] ?? $p->booking?->listing?->name,
            'venue_name'=>$p->booking?->venue?->name, 'created_at'=>$p->paid_at ?? $p->created_at,
            'description'=>!empty($p->financial_context['collection_fee'])?'Online collection platform fee':($forfeited?'Retained event payment · player cancelled':($p->source_type==='event_join' ? 'Events fee' : ($p->source_type==='membership' ? ($owned?'Membership income':'Membership commission platform fee') : ($owned ? 'Bookboll venue income' : 'Booking commission platform fee')))),
            'channel'=>$p->financial_context['channel'] ?? null, 'currency'=>'AUD', 'amount_minor'=>$earnings,
            'fx_adjustment_minor'=>$fx, 'gross_minor'=>$gross, 'commission_minor'=>$commission, 'stripe_fee_minor'=>$processing,
            'bookboll_processing_minor'=>$expense, 'adjustment_minor'=>$adjustment,
            'provider_share_minor'=>$confirmed && !$owned ? $gross - $commission - (($cost['payer'] ?? '') === 'provider' ? $processing : 0) : 0,
            'original_currency'=>$p->currency, 'original_minor'=>$originalGross,
            'original_commission_minor'=>$originalCommission, 'original_processing_minor'=>$originalProcessing,
            'original_provider_share_minor'=>$confirmed && !$owned && $originalCommission !== null && $originalProcessing !== null
                ? $originalGross - $originalCommission - (($cost['payer'] ?? '') === 'provider' ? $originalProcessing : 0) : null,
            'original_earnings_minor'=>$confirmed && !$adjustment && $originalCommission !== null
                && (($cost['payer'] ?? '') !== 'bookboll' || $originalProcessing !== null)
                ? ($owned ? $originalGross : $originalCommission) - (($cost['payer'] ?? '') === 'bookboll' ? $originalProcessing : 0) : null,
            'original_factor'=>Money::factor($p->currency), 'exchange_rate'=>$cost['exchange_rate'] ?? null,
            'stripe_transaction'=>$cost['balance_transaction_id'] ?? null, 'charge_id'=>$p->charge_id,
            'state'=>$state, 'fee_payer'=>$payer, 'type'=>$p->type,
        ];
    }
}
