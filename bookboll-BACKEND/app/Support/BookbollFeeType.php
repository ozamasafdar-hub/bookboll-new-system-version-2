<?php

namespace App\Support;

/** Reporting taxonomy only. Never changes the recorded rate, allocation or wallet balance. */
final class BookbollFeeType
{
    public const EARNED_STATUSES = ['paid', 'posted', 'assessed', 'awaiting_conversion'];

    public const LABELS = [
        'online_collection_fee' => 'Online collection platform fee',
        'booking_platform_fee' => 'Booking commission platform fee',
        'membership_platform_fee' => 'Membership commission platform fee',
        'retained_refund_fee' => 'Retained refund fee',
        'event_fee' => 'Events fee',
        'offline_system_fee' => 'Offline booking & membership system fee',
    ];

    /** A retained commission belongs to the original service in analytics.
     *  Keep the original accounting classification available on historical records.
     */
    public static function kind(array $row, bool $groupByService = false): ?string
    {
        if (($row['row_kind'] ?? '') === 'receipt'
            || !in_array($row['category'] ?? '', PaymentReportRules::FEE_CATEGORIES, true)) return null;
        $type = $row['allocation_type'] ?? $row['type'] ?? '';
        if (!$groupByService && ($type === 'retained_refund_fee' || !empty($row['retained_platform_fee']))) return 'retained_refund_fee';
        if ((!empty($row['collection_fee']) || !empty($row['financial_context']['collection_fee']))) return 'online_collection_fee';
        if (in_array($type, ['offline_fee', 'offline_membership_fee'], true)) return 'offline_system_fee';
        if (($row['category'] ?? '') === 'event_fee') return 'event_fee';
        if (($row['source'] ?? '') === 'subscription' || ($row['category'] ?? '') === 'provider_membership_fee') return 'membership_platform_fee';
        return 'booking_platform_fee';
    }

    public static function annotate(array $row): array
    {
        $kind = self::kind($row);
        return array_merge($row, ['fee_kind'=>$kind, 'fee_kind_label'=>self::LABELS[$kind] ?? null]);
    }

    /** A retained commission remains earned even though the customer's payment was refunded. */
    public static function feeStatus(array $row): string
    {
        if (!empty($row['retained_platform_fee']) && ($row['refund_status'] ?? '') === 'succeeded') return 'paid';
        return ($row['status'] ?? '') === 'paid' ? ($row['fee_posting'] ?? 'paid') : ($row['status'] ?? 'pending');
    }
}
