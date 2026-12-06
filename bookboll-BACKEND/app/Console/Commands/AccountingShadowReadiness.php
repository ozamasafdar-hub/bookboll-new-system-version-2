<?php

namespace App\Console\Commands;

use App\Models\Payment;
use Illuminate\Console\Command;

/** Read-only source inventory. Completeness is not proof of bank settlement. */
class AccountingShadowReadiness extends Command
{
    protected $signature = 'accounting:shadow-readiness';

    protected $description = 'Report saved receipt evidence gaps without changing balances or contacting gateways';

    public function handle(): int
    {
        $report = ['policy_version' => config('accounting.policy_version'), 'shadow_ingestion_enabled' => (bool) config('accounting.shadow_enabled'),
            'authoritative' => false, 'money_dispatcher' => 'existing system only', 'online_receipts' => 0, 'complete_receipt_snapshots' => 0,
            'by_module' => [], 'gaps' => [],
            'boundary' => 'Saved-field inventory only; not external account identity, complete-charge reconciliation, historical reconciliation or payout approval.'];
        Payment::where('method', 'online')->whereIn('type', ['full', 'remaining', 'deposit', 'commission'])
            ->whereNotNull('charge_id')->where('charge_id', '!=', '')->orderBy('id')->chunkById(300, function ($payments) use (&$report) {
                foreach ($payments as $payment) {
                    $report['online_receipts']++;
                    $module = $payment->source_type ?: ($payment->subscription_id ? 'class_subscription' : 'booking');
                    $report['by_module'][$module] = ($report['by_module'][$module] ?? 0) + 1;
                    $cost = $payment->processing_cost ?? [];
                    $context = $payment->financial_context ?? [];
                    $gaps = [];
                    if (($cost['status'] ?? '') !== 'confirmed') {
                        $gaps[] = 'processing_cost_not_confirmed';
                    }
                    if (empty($cost['balance_transaction_id']) || empty($cost['settlement_currency'])) {
                        $gaps[] = 'settlement_identity_missing';
                    }
                    foreach (['settlement_amount_minor', 'charge_amount_minor', 'stripe_fee_minor', 'stripe_net_minor', 'settlement_payment_minor', 'settlement_bookboll_fee_minor', 'settlement_fee_minor'] as $key) {
                        if (! is_int($cost[$key] ?? null)) {
                            $gaps[] = 'exact_settlement_amounts_missing';
                            break;
                        }
                    }
                    if (! in_array($context['operator'] ?? null, ['provider', 'bookboll'], true)) {
                        $gaps[] = 'saved_operator_missing';
                    } elseif ($context['operator'] === 'provider' && empty($context['business_id'])) {
                        $gaps[] = 'saved_provider_missing';
                    }
                    if (! in_array($cost['payer'] ?? null, ['provider', 'bookboll'], true)) {
                        $gaps[] = 'saved_processing_payer_missing';
                    }
                    if (! $gaps) {
                        $report['complete_receipt_snapshots']++;
                    }
                    foreach ($gaps as $gap) {
                        $report['gaps'][$gap] = ($report['gaps'][$gap] ?? 0) + 1;
                    }
                }
            });
        ksort($report['by_module']);
        ksort($report['gaps']);
        $report['unresolved_receipt_snapshots'] = $report['online_receipts'] - $report['complete_receipt_snapshots'];
        $this->line(json_encode(['accounting_shadow_readiness' => $report], JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
