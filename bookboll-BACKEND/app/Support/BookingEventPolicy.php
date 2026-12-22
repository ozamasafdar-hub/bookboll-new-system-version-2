<?php

namespace App\Support;

/**
 * Terms for new offers only. The existing EventPaymentPolicy and saved v1/v2
 * receipts keep their original modes, fee splits and cancellation deadlines.
 * A schedule does not constitute player consent or enable a paid sale.
 */
final class BookingEventPolicy
{
    public const VERSION = 3;

    public static function snapshot(): array
    {
        return [
            'event_policy_version' => self::VERSION,
            'free_access' => 'private',
            'paid_mode' => 'full_online',
            'event_fee_rate' => 10,
            'processing_fee_payer' => 'bookboll',
            'joiner_cancellation_refundable' => false,
            'imposed_cancellation_refundable' => true,
        ];
    }
}
