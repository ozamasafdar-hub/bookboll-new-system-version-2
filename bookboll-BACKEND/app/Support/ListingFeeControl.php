<?php

namespace App\Support;

use App\Models\Listing;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class ListingFeeControl
{
    /** Preserve omitted fixed amounts on partial saves, on both listing APIs. */
    public static function prepare(Request $request, array $data, ?Listing $listing = null, string $paymentKey = 'payment'): array
    {
        Validator::make($data, ['commission_rate' => 'nullable|numeric|between:0,100|decimal:0,2',
            'website_commission_rate' => 'nullable|numeric|between:0,100|decimal:0,2',
            'offline_commission_rate' => 'nullable|numeric|between:0,100|decimal:0,2',
            "$paymentKey.deposit_amount" => 'nullable|numeric|min:0|max:99999999.99|decimal:0,2',
            "$paymentKey.site_deposit_amount" => 'nullable|numeric|min:0|max:99999999.99|decimal:0,2',
            "$paymentKey.deposit.amount" => 'nullable|numeric|min:0|max:99999999.99|decimal:0,2'])->validate();
        $superadmin = AccountAdministration::isSuperAdmin($request->user() ?? auth()->user());
        foreach (['commission_rate', 'website_commission_rate', 'offline_commission_rate'] as $key) {
            if (!$superadmin && array_key_exists($key, $data)) {
                $old = $listing?->$key;
                $value = $data[$key];
                abort_unless(($value === null && $old === null) || ($value !== null && $old !== null && (float) $value === (float) $old), 403, 'Only superadmins can change listing fees.');
                unset($data[$key]);
            }
        }
        if (array_key_exists($paymentKey, $data)) {
            $payment = $data[$paymentKey] ?? [];
            foreach(['cash_on_arrival','site_cash_enabled'] as $flag) {
                $oldFlag=(bool)($listing?->payment_options[$flag] ?? false);
                abort_unless($superadmin || !array_key_exists($flag,$payment) || (bool)$payment[$flag] === $oldFlag,403,'Only superadmins can enable fee-exempt customer cash bookings.');
                if (!array_key_exists($flag,$payment)) $payment[$flag]=$oldFlag;
            }
            $old = CommissionPolicy::fixedDeposit($listing);
            // Canonical precedence matches checkout, including imported legacy rows.
            $fixed = $payment['deposit']['amount'] ?? $payment['deposit_amount'] ?? $old;
            abort_unless($superadmin || (float) $fixed === $old, 403, 'Only superadmins can change a fixed marketplace deposit.');
            $payment['deposit_amount'] = (float) $fixed;
            if ($paymentKey === 'payment_options') $payment['deposit']['amount'] = (float) $fixed;
            $oldSite = CommissionPolicy::fixedDeposit($listing, CommissionPolicy::CHANNEL_SITE);
            $siteFixed = $payment['site_deposit_amount'] ?? $oldSite;
            abort_unless($superadmin || (float) $siteFixed === $oldSite, 403, 'Only superadmins can change a fixed website deposit.');
            $payment['site_deposit_amount'] = (float) $siteFixed;
            $data[$paymentKey] = $payment;
        }
        return $data;
    }
}
