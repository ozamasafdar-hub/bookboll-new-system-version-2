<?php

namespace App\Support;

use App\Services\BusinessWalletLedger;

/** Shared availability for new bookings. Recorded bookings keep their payment snapshot. */
final class ListingPaymentMethods
{
    public static function options(array $options): array
    {
        if (! BusinessWalletLedger::enabled()) {
            return $options;
        }
        $enabled = (bool) ($options['deposit_enabled'] ?? $options['deposit']['enabled'] ?? $options['site_deposit_enabled'] ?? true);
        $options['deposit_enabled'] = $enabled;
        $options['deposit'] = array_merge($options['deposit'] ?? [], ['enabled' => $enabled]);
        $options['site_deposit_enabled'] = $enabled;
        $options['online_payment_enabled'] = true;
        $options['site_online_enabled'] = true;

        return $options;
    }
}
