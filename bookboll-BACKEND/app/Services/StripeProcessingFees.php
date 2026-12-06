<?php

namespace App\Services;

use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\Payment;
use App\Support\Money;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Actual Stripe costs, allocated once across the receipts in one charge. */
class StripeProcessingFees
{
    public const POLICY = 'actual-full-online-v1';

    public function __construct(private StripeProcessingFeeGateway $gateway, private BusinessWalletLedger $ledger) {}

    public static function eligible(Payment $p): bool
    {
        return (($p->financial_context['processing_fee_policy'] ?? '') === self::POLICY || self::ownSpot($p))
            && $p->method === 'online' && in_array($p->type, ['full', 'remaining', 'deposit', 'commission'], true);
    }

    public static function ownSpot(Payment $p): bool
    {
        return $p->source_type === 'hosted_game' && !$p->booking_id && $p->type === 'commission'
            && $p->recipient === '@bookboll';
    }

    public static function payer(Payment $p): string
    {
        if (in_array($p->processing_cost['payer'] ?? '', ['provider','bookboll'], true)) return $p->processing_cost['payer'];
        // A deposit is Bookboll's fee. It never carries a provider processing charge,
        // including when that deposit is refunded. Later online balances are distinct receipts.
        return in_array($p->type, ['full', 'remaining'], true) && $p->booking && BusinessWalletLedger::uses($p->booking)
            ? 'provider' : 'bookboll';
    }

    public function sync(string $chargeId): void
    {
        if (! Payment::where('charge_id', $chargeId)->get()->contains(fn ($p) => self::eligible($p))) {
            return;
        }
        Cache::lock('stripe-processing-cost:'.$chargeId, 60)->block(10, fn () => $this->record($this->gateway->charge($chargeId)));
    }

    public function record(array $charge): void
    {
        $payments = Payment::where('charge_id', $charge['id'])->where('method', 'online')
            ->whereIn('type', ['full', 'remaining', 'deposit', 'commission'])->with('booking')->orderBy('id')->get();
        if (! $payments->contains(fn ($p) => self::eligible($p))) {
            return;
        }
        foreach ($payments as $p) {
            if (self::ownSpot($p)) $p->forceFill(['financial_context'=>array_merge($p->financial_context ?? [], [
                'operator'=>'bookboll', 'processing_fee_policy'=>self::POLICY,
                'total_minor'=>Money::toMinor($p->amount,$p->currency), 'net_fee_minor'=>Money::toMinor($p->amount,$p->currency),
            ])])->saveQuietly();
        }
        $currency = strtoupper($charge['currency']);
        $total = (int) $charge['amount'];
        abort_unless(($charge['paid'] ?? false) && ($charge['captured'] ?? false) && $total > 0, 409, 'Stripe payment is not captured.');
        abort_unless($payments->every(fn ($p) => $p->currency === $currency)
            && $payments->sum(fn ($p) => Money::toMinor($p->amount, $currency)) === $total, 409, 'Stripe cost allocation does not match the linked receipts.');
        $bt = $charge['balance_transaction'] ?? null;
        $confirmed = is_array($bt) && isset($bt['id'], $bt['currency'], $bt['amount'], $bt['fee'], $bt['net']);
        if ($confirmed) {
            abort_unless((int) $bt['amount'] > 0 && (int) $bt['fee'] >= 0
                && (int) $bt['amount'] - (int) $bt['fee'] === (int) $bt['net'], 409, 'Stripe balance transaction does not reconcile.');
        }
        app(StripeWalletAvailability::class)->recordCharge($charge);
        // Actual settlement ratio converts the fee back to booking minor units;
        // cumulative allocation conserves every minor unit across multi-slot receipts.
        $feeTotal = $confirmed ? (int) round((int) $bt['fee'] * $total / (int) $bt['amount']) : 0;
        $cursor = 0;
        $settlementFees = [];
        if ($confirmed) {
            $grossParts = [];
            $fractions = [];
            foreach ($payments as $p) {
                $amount = Money::toMinor($p->amount, $currency);
                $grossParts[$p->id] = intdiv(($cursor + $amount) * (int) $bt['amount'], $total) - intdiv($cursor * (int) $bt['amount'], $total);
                $exact = SettlementWalletLedger::bookingFee($p) * (int) $bt['amount'] / $total;
                $settlementFees[$p->id] = min($grossParts[$p->id], (int) floor($exact));
                $fractions[$p->id] = $exact - floor($exact);
                $cursor += $amount;
            }
            $target = (int) round($payments->sum(fn ($p) => SettlementWalletLedger::bookingFee($p)) * (int) $bt['amount'] / $total);
            arsort($fractions, SORT_NUMERIC);
            for ($remaining = $target - array_sum($settlementFees); $remaining > 0;) {
                $advanced = false;
                foreach ($fractions as $id => $fraction) {
                    if ($remaining > 0 && $settlementFees[$id] < $grossParts[$id]) {
                        $settlementFees[$id]++;
                        $remaining--;
                        $advanced = true;
                    }
                }
                abort_unless($advanced, 409, 'Stripe fee allocation exceeds the settled payment.');
            }
        }
        $cursor = 0;
        foreach ($payments as $p) {
            $amount = Money::toMinor($p->amount, $currency);
            $next = $cursor + $amount;
            $cost = ['status' => $confirmed ? 'confirmed' : 'pending', 'payer' => self::payer($p), 'currency' => $currency,
                'amount_minor' => $confirmed ? intdiv($next * $feeTotal, $total) - intdiv($cursor * $feeTotal, $total) : null,
                'charge_id' => $charge['id'], 'payment_amount_minor' => $amount];
            if ($confirmed) {
                $cost += ['balance_transaction_id' => $bt['id'], 'settlement_currency' => strtoupper($bt['currency']),
                    'settlement_fee_minor' => intdiv($next * (int) $bt['fee'], $total) - intdiv($cursor * (int) $bt['fee'], $total),
                    'charge_amount_minor' => $total, 'settlement_amount_minor' => (int) $bt['amount'], 'stripe_fee_minor' => (int) $bt['fee'],
                    'stripe_net_minor' => (int) $bt['net'], 'exchange_rate' => $bt['exchange_rate'] ?? null,
                    'fee_details' => array_map(fn ($f) => array_intersect_key($f, array_flip(['amount', 'currency', 'description', 'type'])), $bt['fee_details'] ?? []),
                    'source' => 'Stripe Balance Transaction API', 'verified_at' => now()->toIso8601String()];
                $cost += ['settlement_payment_minor' => intdiv($next * (int) $bt['amount'], $total) - intdiv($cursor * (int) $bt['amount'], $total),
                    'settlement_bookboll_fee_minor' => $settlementFees[$p->id],
                    'payment_recorded_at' => ($p->paid_at ?? $p->created_at)->format('Y-m-d H:i:s')];
            }
            $cursor = $next;
            if (! self::eligible($p)) {
                continue;
            }
            DB::transaction(function () use ($p, $cost) {
                if ($p->booking && SettlementWalletLedger::uses($p->booking)) {
                    // Serialize settlement and pending-debt conversion per business.
                    Business::whereKey($p->financial_context['business_id'])->lockForUpdate()->firstOrFail();
                    $p = Payment::whereKey($p->id)->lockForUpdate()->firstOrFail();
                    if (($p->processing_cost['status'] ?? '') === 'confirmed' && $cost['status'] !== 'confirmed') {
                        return;
                    }
                    $before = $p->processing_cost ?? [];
                    $compare = $cost;
                    unset($before['verified_at'], $compare['verified_at']);
                    if ($before !== $compare) {
                        $p->forceFill(['processing_cost' => $cost])->saveQuietly();
                    }
                    app(SettlementWalletLedger::class)->sync($p);

                    return;
                }
                $w = self::payer($p) === 'provider' ? $this->ledger->wallet($p->financial_context['business_id'], $p->currency) : null;
                if ($w) {
                    BusinessWallet::whereKey($w->id)->lockForUpdate()->firstOrFail();
                }
                $p = Payment::whereKey($p->id)->lockForUpdate()->firstOrFail();
                // A late event lacking balance data must not erase confirmed evidence.
                if (($p->processing_cost['status'] ?? '') === 'confirmed' && $cost['status'] !== 'confirmed') {
                    return;
                }
                $before = $p->processing_cost ?? [];
                $compare = $cost;
                unset($before['verified_at'], $compare['verified_at']);
                if ($before !== $compare) {
                    $p->forceFill(['processing_cost' => $cost])->saveQuietly();
                }
                if ($w) {
                    $this->ledger->processingFee($w, $p);
                }
            });
            if ($p->source_type==='event_join') app(CustomerBookingCredit::class)->syncPayment($p->fresh());
        }
    }
}
