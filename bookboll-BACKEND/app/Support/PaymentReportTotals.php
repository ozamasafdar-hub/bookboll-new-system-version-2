<?php

namespace App\Support;

final class PaymentReportTotals
{
    private array $currencies = [];
    private array $incompleteBankCosts = [];
    private array $confirmedBankCosts = [];
    public int $reviewCount = 0;
    public int $feeSplitCount = 0;
    public array $feeSplitStatuses = [];

    public function add(array $row): void
    {
        if ($row['row_kind'] === 'receipt') return;
        if ($row['category'] === 'cancelled_uncollected') return;
        if ($row['category'] === 'unclassified') { $this->reviewCount++; return; }
        if ($row['category'] === 'owned_unallocated') {
            $this->feeSplitCount++;
            $this->feeSplitStatuses[$row['status']] = ($this->feeSplitStatuses[$row['status']] ?? 0) + 1;
        }
        $currency = $row['currency'];
        $amount = Money::toMinor($row['amount'], $currency);
        $this->currencies[$currency] ??= array_fill_keys([
            'retained_refund_fees', 'booking_sales', 'membership_sales', 'event_sales', 'other_sales', 'commission_fees', 'system_fees',
            'gateway_fees', 'cancellation_charges', 'provider_gateway_fees', 'provider_cancellation_charges',
            'total_sales', 'collected_sales', 'bookboll_received', 'platform_fees', 'marketplace_fees', 'site_fees', 'other_channel_fees',
            'event_fees', 'event_host_credits', 'membership_fees', 'owned_online', 'owned_onsite', 'owned_pending',
            'provider_received', 'provider_online', 'provider_arrival', 'provider_manual', 'provider_pending',
            'provider_received_online', 'provider_received_offline', 'provider_received_other',
            'provider_sales', 'provider_total_sales', 'refunded', 'customer_refunded',
            'owned_platform_fees', 'external_booking_fees', 'owned_venue_received', 'owned_venue_pending', 'owned_platform_pending',
            'external_marketplace_fees', 'external_site_fees', 'owned_marketplace_fees', 'owned_site_fees',
            'owned_unallocated', 'owned_unallocated_pending',
        ], 0);
        $s = &$this->currencies[$currency];
        if (isset($row['tax']) && in_array($row['status'], ['paid','refunded'], true)) {
            $s += ['provider_tax_collected'=>0, 'provider_tax_returned'=>0, 'provider_tax_net'=>0];
            $s['provider_tax_collected'] += $row['tax']['tax_minor'];
            $s['provider_tax_returned'] += $row['tax']['returned_minor'];
            $s['provider_tax_net'] = $s['provider_tax_collected'] - $s['provider_tax_returned'];
        }
        // The fee register supplies the posting status after resolving wallet deductions.
        if (isset($row['fee_status'])) {
            $s += ['fee_records'=>0, 'earned_fees'=>0, 'pending_fees'=>0];
            $s['fee_records']++;
            if (in_array($row['fee_status'], ['paid','posted','assessed','awaiting_conversion'], true)) $s['earned_fees'] += $amount;
            if ($row['fee_status'] === 'pending') $s['pending_fees'] += $amount;
        }
        $missingCost = $row['missing_gateway_cost'] ?? null;
        if ($missingCost) $this->incompleteBankCosts[$currency][$missingCost] = true;
        if (!empty($row['processing_cost'])) {
            $cost=$row['processing_cost'];
            $s += array_fill_keys(['processing_fees','provider_processing_fees','bookboll_processing_fees','processing_costs_pending'],0);
            if ($cost['status']==='confirmed') {
                $this->confirmedBankCosts[$currency][$cost['payer']] = true;
                $fee=(int)$cost['amount_minor'];
                $s['processing_fees'] += $fee;
                // A fully reversed payment no longer contributes sales, but its
                // confirmed processor cost remains with the original fee payer.
                $costBucket = ($cost['refunded_payment'] ?? ($row['status'] === 'refunded')) ? 'cancellation_charges' : 'gateway_fees';
                $s[$costBucket] += $fee;
                if ($cost['payer'] === 'provider') $s['provider_'.$costBucket] += $fee;
                $s[$cost['payer']==='provider'?'provider_processing_fees':'bookboll_processing_fees'] += $fee;
                if ($cost['payer']==='provider') { $s['provider_received'] -= $fee; $s['provider_received_online'] -= $fee; }
            } else {
                $s['processing_costs_pending']++;
                $this->incompleteBankCosts[$currency][$cost['payer']] = true;
            }
        }
        $category = $row['category'];
        $status = $row['status'];
        // Gross recorded sales include every recipient, including manual bookings
        // and unpaid balances. Only reconciled allocations reach this point;
        // their parent receipt must never be added a second time.
        $walletCharge = !empty($row['wallet_charge']) || !empty($row['financial_context']['wallet_charge']);
        if (!$walletCharge && in_array($status, ['paid', 'pending'], true)) $s['total_sales'] += $amount;
        // All external-business sales, including staff-created bookings. Includes
        // the fee and provider share once each; collected revenue is separate.
        if (!$walletCharge && $row['operator'] === 'provider' && in_array($status, ['paid', 'pending'], true)) $s['provider_total_sales'] += $amount;
        $providerSale = $row['operator'] === 'provider' && in_array($row['channel'], ['marketplace', 'site'], true)
            && in_array($category, ['provider_booking_fee', 'provider_online', 'provider_arrival'], true);
        if (!$walletCharge && $providerSale && in_array($status, ['paid', 'pending'], true)) $s['provider_sales'] += $amount;
        if ($status === 'refunded') {
            // Reclassify the original retained commission; do not invent another
            // customer payment or add a second wallet debit for the same refund.
            if (!$walletCharge && BookbollFeeType::kind($row) === 'retained_refund_fee'
                && BookbollFeeType::feeStatus($row) === 'paid') {
                $s['retained_refund_fees'] += $amount;
                $s['platform_fees'] += $amount;
                $s['commission_fees'] += $amount;
                $s['bookboll_received'] += $amount;
                if (($row['operator'] ?? '') === 'provider') {
                    $s['provider_received'] -= $amount;
                    $s['provider_received_online'] -= $amount;
                }
            }
            $s['refunded'] += $amount;
            if (!$walletCharge) $s['customer_refunded'] += $amount;
            return;
        }
        if ($status === 'pending') {
            if (in_array($category, ['owned_online', 'owned_onsite', 'owned_platform_fee', 'owned_unallocated'], true)) {
                $s['owned_pending'] += $amount;
                $s[match($category) {'owned_platform_fee'=>'owned_platform_pending', 'owned_unallocated'=>'owned_unallocated_pending', default=>'owned_venue_pending'}] += $amount;
            }
            if ($row['recipient_kind'] === 'provider') $s['provider_pending'] += $amount;
            return;
        }
        if ($status !== 'paid') return;
        if (!$walletCharge) {
            $s['collected_sales'] += $amount;
            $s[match ($row['source'] ?? 'unknown') {
                'venue' => 'booking_sales', 'subscription' => 'membership_sales',
                'event' => 'event_sales', default => 'other_sales',
            }] += $amount;
        }
        if ($walletCharge) { $s['provider_received'] -= $amount; $s['provider_received_other'] -= $amount; }
        // An assessed system fee is earned immediately. Its wallet deduction can post later.
        if ($row['recipient_kind'] === 'bookboll' && ($row['fee_posting'] ?? null) !== 'awaiting_conversion')
            $s['bookboll_received'] += $amount;
        if ($row['recipient_kind'] === 'provider') {
            $s['provider_received'] += $amount;
            $methodBucket = match (PaymentReportFilter::method($row['method'] ?? '')) {
                'online' => 'provider_received_online',
                'cash', 'card', 'cheque', 'wire_transfer' => 'provider_received_offline',
                default => 'provider_received_other',
            };
            $s[$methodBucket] += $amount;
        }
        if (array_key_exists($category, $s)) $s[$category] += $amount;
        if ($category === 'event_fee') $s['event_fees'] += $amount;
        if ($category === 'event_host_credit') $s['event_host_credits'] += $amount;
        if ($category === 'provider_membership_fee') $s['membership_fees'] += $amount;
        if ($category === 'owned_platform_fee') $s['owned_platform_fees'] += $amount;
        if ($category === 'provider_booking_fee') $s['external_booking_fees'] += $amount;
        if (in_array($category, ['owned_online','owned_onsite'], true)) $s['owned_venue_received'] += $amount;
        if (in_array($category, ['provider_booking_fee', 'owned_platform_fee', 'provider_membership_fee', 'event_fee'], true)) {
            $s['platform_fees'] += $amount;
            $systemFee = ($walletCharge && ($row['type'] ?? '') === 'offline_fee')
                || in_array($row['allocation_type'] ?? '', ['offline_fee', 'offline_membership_fee'], true);
            $s[$systemFee ? 'system_fees' : 'commission_fees'] += $amount;
        }
        if (in_array($category, ['provider_booking_fee','owned_platform_fee'], true)) {
            $s[match ($row['channel']) { 'marketplace' => 'marketplace_fees', 'site' => 'site_fees', default => 'other_channel_fees' }] += $amount;
            if (in_array($row['channel'], ['marketplace','site'], true)) {
                $s[($category === 'owned_platform_fee' ? 'owned_' : 'external_').$row['channel'].'_fees'] += $amount;
            }
        }
    }

    public function result(): array
    {
        ksort($this->currencies);
        $out = [];
        foreach ($this->currencies as $currency => $amounts) {
            $pending=$amounts['processing_costs_pending']??null;
            if (array_key_exists('processing_fees',$amounts)) $amounts['bookboll_net_received']=$amounts['bookboll_received']-$amounts['bookboll_processing_fees'];
            $amounts['customer_pending'] = $amounts['total_sales'] - $amounts['collected_sales'];
            // Host credit is a customer liability, never venue revenue or a withdrawable share.
            $afterFees = $amounts['collected_sales'] - $amounts['platform_fees'] - $amounts['event_host_credits'];
            $amounts['bank_charges'] = $amounts['processing_fees'] ?? 0;
            $amounts['provider_bank_charges'] = $amounts['provider_processing_fees'] ?? 0;
            $amounts['sales_net_revenue'] = $afterFees - $amounts['bank_charges'];
            $amounts['provider_sales_net_revenue'] = $afterFees - $amounts['provider_bank_charges'];
            // Keep the recorded totals intact for historical statements and exports.
            $amounts['current_sales_net'] = $amounts['sales_net_revenue'] + $amounts['system_fees'];
            $amounts['current_provider_sales_net'] = $amounts['provider_sales_net_revenue'] + $amounts['system_fees'];
            $summary=['currency' => $currency] + array_map(fn ($minor) => Money::toMajor($minor, $currency), $amounts);
            if (isset($amounts['fee_records'])) $summary['fee_records'] = $amounts['fee_records'];
            $summary['bank_charges_incomplete'] = !empty($this->incompleteBankCosts[$currency]);
            $summary['provider_bank_charges_incomplete'] = !empty($this->incompleteBankCosts[$currency]['provider']);
            if ($summary['bank_charges_incomplete'] && empty($this->confirmedBankCosts[$currency])) $summary['bank_charges'] = null;
            if ($summary['provider_bank_charges_incomplete'] && empty($this->confirmedBankCosts[$currency]['provider'])) $summary['provider_bank_charges'] = null;
            if ($pending!==null) $summary['processing_costs_pending']=$pending;
            $out[]=$summary;
        }
        return $out;
    }
}
