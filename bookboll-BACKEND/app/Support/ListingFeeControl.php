<?php

namespace App\Support;

use App\Models\Listing;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class ListingFeeControl
{
    public static function guardBookingAccess(Request $request, array $data, ?Listing $listing = null): void
    {
        $actor = $request->user() ?? auth()->user();
        if (AccessScope::isPlatform($actor) && !AccessScope::isProviderScoped($actor)
            && !AccessScope::businessId($actor) && ($actor->hasCapability(Capabilities::MANAGE_LISTINGS)
                || $actor->hasCapability(Capabilities::MANAGE_PLATFORM_CATALOG))) {
            return;
        }
        foreach (['show_on_customer', 'show_on_admin'] as $key) {
            if (array_key_exists($key, $data)) {
                abort_unless((bool) $data[$key] === (bool) ($listing?->$key ?? true), 403, 'Only platform listing editors can change who can book.');
            }
        }
        if (!$listing && ($data['status'] ?? 'active') === 'inactive') {
            abort(403, 'Only platform listing editors can disable booking access.');
        }
    }

    /** Preserve omitted fixed amounts on partial saves, on both listing APIs. */
    public static function prepare(Request $request, array $data, ?Listing $listing = null, string $paymentKey = 'payment'): array
    {
        self::guardBookingAccess($request, $data, $listing);
        Validator::make($data, ['commission_rate' => 'nullable|numeric|between:0,100|decimal:0,2',
            'website_commission_rate' => 'nullable|numeric|between:0,100|decimal:0,2',
            'offline_commission_rate' => 'nullable|numeric|between:0,100|decimal:0,2',
            'collection_commission_rate' => 'nullable|numeric|between:0,100|decimal:0,2',
            "$paymentKey.shared_deposit" => 'sometimes|boolean',
            "$paymentKey.online_deposit_pct" => 'nullable|numeric|between:0,70|decimal:0,2',
            "$paymentKey.site_online_deposit_pct" => 'nullable|numeric|between:0,70|decimal:0,2',
            "$paymentKey.deposit" => 'nullable|array',
            "$paymentKey.deposit_mode" => 'sometimes|in:fixed,percentage',
            "$paymentKey.site_deposit_mode" => 'sometimes|in:fixed,percentage',
            "$paymentKey.deposit_amount" => 'nullable|numeric|min:0|max:99999999.99|decimal:0,3',
            "$paymentKey.site_deposit_amount" => 'nullable|numeric|min:0|max:99999999.99|decimal:0,3',
            "$paymentKey.deposit.amount" => 'nullable|numeric|min:0|max:99999999.99|decimal:0,3'])->validate();
        $superadmin = AccountAdministration::isSuperAdmin($request->user() ?? auth()->user());
        foreach (['commission_rate', 'website_commission_rate', 'offline_commission_rate', 'collection_commission_rate'] as $key) {
            if (!$superadmin && array_key_exists($key, $data)) {
                $old = $listing?->$key;
                $value = $data[$key];
                abort_unless(($value === null && $old === null) || ($value !== null && $old !== null && (float) $value === (float) $old), 403, 'Only superadmins can change listing fees.');
                unset($data[$key]);
            }
        }
        $candidate = $listing ? clone $listing : new Listing();
        $candidate->forceFill(array_intersect_key($data, array_flip(['commission_rate', 'website_commission_rate', 'venue_id', 'base_price'])));
        if (isset($data['location_id'])) $candidate->venue_id = $data['location_id'];
        $candidate->unsetRelation('venue');
        $hasPayment = array_key_exists($paymentKey, $data);
        if (!$hasPayment && !$candidate->isDirty(['commission_rate', 'website_commission_rate', 'venue_id', 'base_price'])) return $data;

        $payment = $data[$paymentKey] ?? [];
        $saved = $listing?->payment_options ?? [];
        // One deposit is used on both storefronts for listings saved by the
        // shared editor. Preserve legacy records until they are edited.
        $shared = (bool) ($saved['shared_deposit'] ?? false) || (bool) ($payment['shared_deposit'] ?? false);
        if ($shared) {
            $payment['shared_deposit'] = true;
            foreach (['deposit_mode', 'online_deposit_pct', 'deposit_amount'] as $key) {
                $value = array_key_exists($key, $payment) ? $payment[$key] : ($saved[$key] ?? null);
                if ($key === 'deposit_mode' && $value === null) continue;
                if ($key === 'deposit_amount') $value = $payment['deposit']['amount'] ?? $value ?? CommissionPolicy::fixedDeposit($listing);
                $payment[$key] = $payment['site_'.$key] = $value;
            }
        }
        foreach (['cash_on_arrival', 'site_cash_enabled'] as $flag) {
            $old = (bool) ($saved[$flag] ?? false);
            abort_unless($superadmin || !array_key_exists($flag, $payment) || (bool) $payment[$flag] === $old, 403, 'Only superadmins can enable fee-exempt customer cash bookings.');
            $payment[$flag] ??= $old;
        }
        foreach (['marketplace' => '', 'site' => 'site_'] as $channel => $prefix) {
            $pctKey = $prefix.'online_deposit_pct';
            $fixedKey = $prefix.'deposit_amount';
            $mode = $payment[$prefix.'deposit_mode'] ?? null;
            $pct = array_key_exists($pctKey, $payment) ? $payment[$pctKey] : ($saved[$pctKey] ?? null);
            $hasNestedAmount = $channel === 'marketplace' && array_key_exists('amount', $payment['deposit'] ?? []);
            $hasAmount = $hasNestedAmount || array_key_exists($fixedKey, $payment);
            $fixed = $hasAmount
                ? ($hasNestedAmount ? $payment['deposit']['amount'] : $payment[$fixedKey])
                : CommissionPolicy::fixedDeposit($listing, $channel);
            if ($mode === null && $hasAmount && (float) $fixed > 0 && !array_key_exists($pctKey, $payment)) $mode = 'fixed';
            if ($mode === 'fixed') $pct = null;
            if ($mode === 'percentage' || $pct !== null) $fixed = 0;

            $minimum = $shared
                ? max(CommissionPolicy::effectiveRatePct($candidate, 'marketplace'), CommissionPolicy::effectiveRatePct($candidate, 'site'))
                : CommissionPolicy::effectiveRatePct($candidate, $channel);
            if ($pct !== null && ((float) $pct < $minimum || (float) $pct > CommissionPolicy::MAX_DEPOSIT_PERCENT)) {
                throw ValidationException::withMessages(["$paymentKey.$pctKey" => "The deposit must cover the $minimum% platform fee and cannot exceed 70%."]);
            }
            if ($mode === 'fixed' || (float) $fixed > 0) {
                $currency = CommissionPolicy::currencyFor($candidate);
                $minor = Money::toMinor($fixed ?? 0, $currency);
                $base = Money::toMinor($candidate->base_price ?? 0, $currency);
                $floor = max(1, intdiv($base * (int) round($minimum * 100) + 9999, 10000));
                if ($minor < $floor || $minor > CommissionPolicy::maxDepositMinor($base) || Money::toMajor($minor, $currency) !== (float) $fixed) {
                    throw ValidationException::withMessages(["$paymentKey.$fixedKey" => "Enter a positive deposit in $currency between $minimum% and 70% of the listing base price, using the currency’s precision."]);
                }
            }
            $payment[$pctKey] = $pct;
            $payment[$fixedKey] = (float) $fixed;
            if ($paymentKey === 'payment_options' && $channel === 'marketplace') $payment['deposit']['amount'] = (float) $fixed;
        }
        if ($hasPayment) $data[$paymentKey] = $payment;
        return $data;
    }
}
