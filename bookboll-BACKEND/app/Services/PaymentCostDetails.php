<?php
namespace App\Services;

use App\Models\Payment;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/** Read-only cost evidence. Positive amounts are costs; negative amounts are returns/gains. */
final class PaymentCostDetails
{
    public function forPayment(Payment $payment): array
    {
        if ($payment->method !== 'online' || !$payment->processing_cost) return [];
        $receipts = $payment->charge_id ? Payment::where('charge_id', $payment->charge_id)->where('method','online')
            ->whereIn('type',['full','remaining','deposit','commission'])->orderBy('id')->get(['id','amount','currency']) : collect([$payment]);
        $before = (int)$receipts->where('id','<',$payment->id)->sum(fn($p)=>Money::toMinor($p->amount,$p->currency));
        $total = (int)$receipts->sum(fn($p)=>Money::toMinor($p->amount,$p->currency));
        $movements = $payment->charge_id ? DB::table('stripe_reversal_movements')->where('charge_id',$payment->charge_id)
            ->whereNotNull('allocations')->orderBy('sequence')->get()->map(fn($m)=>(array)$m)->all() : [];
        $rows = self::components($payment->processing_cost, $payment->dispute_costs ?? [], $movements,
            (int)$payment->id, $payment->currency, Money::toMinor($payment->amount,$payment->currency), $before, $total);
        $providerName = trim((string) ($payment->financial_context['business_name'] ?? ''));
        if ($providerName !== '') foreach ($rows as &$row) {
            if ($row['payer'] === 'provider') $row['payer_label'] = $providerName;
        }
        return $rows;
    }

    public static function components(array $cost, array $disputes, array $movements, int $paymentId, string $currency,
        int $receiptMinor, int $before = 0, int $total = 0): array
    {
        $payer = $cost['payer'] ?? null;
        if (!in_array($payer,['provider','bookboll'],true)) return [];
        $settlement = $cost['settlement_currency'] ?? null;
        $component = static function(string $key,string $label,?int $minor,?int $settled,string $note='') use($payer,$currency,$settlement): array {
            return ['key'=>$key,'label'=>$label,'payer'=>$payer,'payer_label'=>$payer==='bookboll'?'Bookboll':'Provider',
                'status'=>$settled !== null || $minor !== null ? 'confirmed' : 'pending', 'currency'=>$currency,'amount_minor'=>$minor,
                'amount'=>$minor === null ? null : Money::toMajor($minor,$currency),
                'settlement_currency'=>$settlement,'settlement_amount_minor'=>$settled,
                'settlement_amount'=>$settled === null || !$settlement ? null : Money::toMajor($settled,$settlement),'note'=>$note];
        };
        $confirmed = ($cost['status'] ?? '') === 'confirmed';
        $rows = [$component('processing','Payment processing fee', $confirmed && isset($cost['amount_minor']) ? (int)$cost['amount_minor'] : null,
            $confirmed && isset($cost['settlement_fee_minor']) ? (int)$cost['settlement_fee_minor'] : null,
            'Charged on the original payment. This is not an additional refund charge.')];
        foreach ($disputes as $id => $dispute) {
            if (($dispute['payer'] ?? $payer) !== $payer || ($dispute['currency'] ?? null) !== $settlement) continue;
            $net = (int)($dispute['amount_minor'] ?? 0);
            $returnedTotal = (int)collect($dispute['balance_transactions'] ?? [])->sum(fn($bt)=>max(0,-(int)($bt['fee'] ?? 0)));
            // The same receipt boundaries as settlement allocation; the net remains the saved authoritative amount.
            $returned = $total > 0 ? intdiv(($before+$receiptMinor)*$returnedTotal,$total)-intdiv($before*$returnedTotal,$total) : 0;
            $originalReturn = $returned && !empty($cost['settlement_amount_minor'])
                ? (int)round($returned*(int)($cost['charge_amount_minor'] ?? $total)/$cost['settlement_amount_minor']) : 0;
            if ($net || $returned) $rows[] = $component('dispute:'.$id,'Dispute fee',
                isset($dispute['original_amount_minor']) ? (int)$dispute['original_amount_minor']+$originalReturn : null, $net+$returned);
            if ($returned) $rows[] = $component('dispute-return:'.$id,'Dispute fee returned',-$originalReturn,-$returned,'Confirmed by Stripe; this reverses a cost, not new revenue.');
        }
        foreach ($movements as $movement) {
            if (($movement['currency'] ?? null) !== $settlement) continue;
            $allocations = is_string($movement['allocations'] ?? null) ? json_decode($movement['allocations'],true) : ($movement['allocations'] ?? []);
            $allocation = $allocations[$paymentId] ?? null;
            if (!$allocation || ($allocation['payer'] ?? null) !== $payer) continue;
            $refundFee = ($movement['kind'] ?? '') === 'refund' ? (isset($allocation['processor_fee_minor']) ? (int)$allocation['processor_fee_minor'] : null) : 0;
            if (($movement['kind'] ?? '') === 'refund') $rows[] = $component('refund-fee:'.$movement['id'], ($refundFee??0)>=0?'Additional refund fee':'Refund fee returned',null,$refundFee,
                $refundFee===0?'No additional fee in the recorded payment gateway refund transaction. The original processing fee is shown separately.':($refundFee===null?'Awaiting payment gateway refund-fee evidence.':''));
            // Saved fx_minor includes refund fees. Add them back before showing FX separately.
            $fx = (int)($allocation['fx_minor'] ?? 0)+($refundFee??0);
            if ($fx) $rows[] = $component('fx:'.$movement['id'],$fx<0?'Exchange-rate loss':'Exchange-rate gain',null,-$fx,
                'Actual settlement difference on the refund or dispute.');
        }
        return $rows;
    }
}
