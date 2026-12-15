<?php

namespace App\Support;

use App\Models\Business;
use App\Models\ClassProgram;
use App\Models\Listing;
use App\Models\Venue;
use App\Services\BookingWalletService;

/**
 * What Bookboll charges for a booking, and who pays it.
 *
 * The single authoritative answer, because the question is asked from the
 * listing editor, the public catalogue, checkout and the ledger, and those four
 * disagreeing is how a merchant gets quoted one fee and charged another.
 *
 *   Marketplace booking  -> the standard rate, on every plan.
 *   Merchant's own site  -> one website rate on every plan, city > country >
 *                           global. Default is 10%; Premium only unlocks features.
 *
 * Two rules that look like details and are not:
 *
 *   • Connecting payouts never changes the commission. It decides how money
 *     reaches the merchant, not how much Bookboll keeps, and must never select
 *     a zero-commission branch.
 *   • On the merchant's own site the online deposit IS Bookboll's commission,
 *     retained by Bookboll. It is not the provider's no-show protection, and it
 *     is included in the price the customer was quoted rather than added on.
 */
class CommissionPolicy
{
    public const MAX_DEPOSIT_PERCENT = 70;
    public const CHANNEL_MARKETPLACE = 'marketplace';
    public const CHANNEL_SITE        = 'site';

    /**
     * Resolve listing, venue, business, city, country, then global defaults.
     * Resolved live for new bookings, without re-saving inheriting children.
     */
    public static function standardRatePct(?Listing $listing): float
    {
        return self::effectiveRatePct($listing, self::CHANNEL_MARKETPLACE);
    }

    /** The business that owns a listing, or null when it cannot be resolved. */
    public static function businessFor(?Listing $listing): ?Business
    {
        if ($businessId = $listing?->venue?->business_id) {
            return Business::with('currentSubscription')->find($businessId);
        }
        $ownerId = $listing?->venue?->owner_user_id;

        return $ownerId
            ? Business::forOwnerId($ownerId)?->load('currentSubscription')
            : null;
    }

    /**
     * The rate that actually applies for this channel.
     *
     * Channel and venue geography select the rate. The business plan never does.
     * An unknown channel is treated as marketplace.
     */
    public static function effectiveRatePct(?Listing $listing, string $channel, ?Business $business = null): float
    {
        return self::resolve($listing, $channel, $business)['rate'];
    }

    /** The same resolution is used by checkout and authenticated fee previews. */
    public static function resolve(?Listing $listing, string $channel, ?Business $business = null): array
    {
        $slot = match ($channel) { 'site' => 'website', 'offline' => 'offline', 'collection' => 'collection', default => 'marketplace' };
        return self::resolvedRate($listing, $slot, $business);
    }

    public static function membershipRate(ClassProgram $program, string $channel, ?Business $business = null): array
    {
        $slot = match ($channel) {
            'marketplace' => 'marketplace',
            'provider_site', 'dashboard', 'website' => 'website',
            'offline' => 'offline',
            'collection' => 'membership_collection',
        };
        return self::resolvedRate($program, $slot, $business);
    }

    public static function membershipRates(ClassProgram $program, ?Business $business = null): array
    {
        $business ??= MembershipListingPolicy::business($program);
        $rates = $sources = [];
        foreach (['marketplace', 'website', 'offline', 'collection'] as $slot) {
            $result = self::membershipRate($program, $slot, $business);
            $rates[$slot] = $result['rate'];
            $sources[$slot] = $result['source'];
        }
        return ['fee_rates' => $rates, 'fee_sources' => $sources];
    }

    private static function resolvedRate(Listing|ClassProgram|null $item, string $slot, ?Business $business): array
    {
        // Historical overrides remain on file, but no new offline sale incurs a fee.
        if ($slot === 'offline') return ['rate' => 0.0, 'source' => 'no_fee'];
        $field = $slot.'_commission_rate';
        $listingField = $slot === 'marketplace' && $item instanceof Listing ? 'commission_rate' : $field;
        if ($item?->$listingField !== null) return ['rate' => (float) $item->$listingField, 'source' => 'listing'];
        $venue = $item?->venue;
        if ($venue?->$field !== null) return ['rate' => (float) $venue->$field, 'source' => 'venue'];
        $business ??= $item instanceof ClassProgram ? MembershipListingPolicy::business($item) : self::businessFor($item);
        if ($business?->$field !== null) return ['rate' => (float) $business->$field, 'source' => 'business'];
        $config = app(MarketSettings::class)->config(
            app(BookingWalletService::class)->countryIdForVenue($venue) ?: $business?->country_id,
            $venue?->city_id ? $venue->city : null
        );
        $key = match ($slot) { 'website' => 'site', 'collection' => 'booking_collection', 'membership_collection' => 'membership_collection', default => $item instanceof ClassProgram ? 'program' : 'facility' };
        return ['rate' => (float) $config['effective'][$key], 'source' => $config['sources'][$key]];
    }

    public static function depositFloorPct(?Listing $listing, string $channel): float
    {
        if ($listing?->payment_options['shared_deposit'] ?? false) {
            return max(self::effectiveRatePct($listing, self::CHANNEL_MARKETPLACE), self::effectiveRatePct($listing, self::CHANNEL_SITE));
        }
        return self::effectiveRatePct($listing, $channel);
    }

    public static function depositRatePct(?Listing $listing, string $channel): float
    {
        $field = !($listing?->payment_options['shared_deposit'] ?? false) && $channel === self::CHANNEL_SITE ? 'site_online_deposit_pct' : 'online_deposit_pct';
        return min(self::MAX_DEPOSIT_PERCENT, max(self::depositFloorPct($listing, $channel), (float) ($listing?->payment_options[$field] ?? 0)));
    }

    public static function maxDepositMinor(int $total): int
    {
        return intdiv(max(0, $total) * self::MAX_DEPOSIT_PERCENT, 100);
    }

    public static function canCollectDeposit(int $total, float $rate): bool
    {
        return $rate <= self::MAX_DEPOSIT_PERCENT
            && Money::percentOf($total, $rate) <= self::maxDepositMinor($total);
    }

    public static function depositMinor(int $total, float $rate, float $depositRate, int $fixed): int
    {
        if (!self::canCollectDeposit($total, $rate)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'payment_method' => 'This booking’s platform fee exceeds the 70% deposit limit. Choose another payment method.',
            ]);
        }
        $target = $fixed > 0 ? $fixed : Money::percentOf($total, $depositRate);
        return min(self::maxDepositMinor($total), max(Money::percentOf($total, $rate), $target));
    }

    public static function fixedDeposit(?Listing $listing, string $channel = self::CHANNEL_MARKETPLACE): float
    {
        $options = $listing?->payment_options ?? [];
        if ($options['shared_deposit'] ?? false) $channel = self::CHANNEL_MARKETPLACE;
        $percentage = $channel === self::CHANNEL_SITE ? 'site_online_deposit_pct' : 'online_deposit_pct';
        if (isset($options[$percentage])) return 0;
        if ($channel === self::CHANNEL_SITE) {
            return max(0, (float) ($options['site_deposit_amount'] ?? 0));
        }
        return max(0, (float) ($options['deposit']['amount'] ?? $options['deposit_amount'] ?? 0));
    }

    /**
     * The currency this listing is actually charged in: the venue's override,
     * else its country's currency.
     *
     * Returns '' when it cannot be resolved, rather than guessing a code nobody
     * was charged. Money treats an unknown code as two-decimal, which is the
     * assumption every amount here was already built on.
     */
    public static function currencyFor(?Listing $listing): string
    {
        return self::venueCurrency($listing?->venue);
    }

    public static function venueCurrency(?Venue $venue): string
    {
        if (! $venue) {
            return '';
        }

        if (! empty($venue->currency_override)) {
            return (string) $venue->currency_override;
        }

        $countryId = app(BookingWalletService::class)->countryIdForVenue($venue);
        if (! $countryId) {
            return '';
        }

        return (string) (\Nnjeim\World\Models\Country::with('currency')
            ->find($countryId)?->currency?->code ?: '');
    }

    /**
     * The full money breakdown for a booking, in minor units, as a snapshot to
     * store alongside it. Stored rather than recomputed so a later plan change
     * or rate edit cannot rewrite what a confirmed booking charged.
     *
     * @return array{
     *   channel:string, standard_rate_pct:float, effective_rate_pct:float,
     *   plan_eligible:bool, currency:string, total_minor:int,
     *   fee_minor:int, merchant_share_minor:int,
     *   due_now_minor:int, arrival_balance_minor:int, method:string
     * }
     */
    public static function quote(
        ?Listing $listing,
        string $channel,
        int $totalMinor,
        string $currency,
        string $method,
        ?Business $business = null
    ): array {
        $standard  = self::standardRatePct($listing);
        $eligible  = false; // Retained snapshot field: no plan-based fee discount on new bookings.
        $effective = self::effectiveRatePct($listing, $channel, $business);

        $split = Money::split(max(0, $totalMinor), $effective);
        $dueNow = max(0, $totalMinor);
        if ($method === 'deposit') {
            $fixed = self::fixedDeposit($listing, $channel);
            $dueNow = self::depositMinor($dueNow, self::depositFloorPct($listing, $channel), self::depositRatePct($listing, $channel), Money::toMinor($fixed, $currency));
        }
        $arrival = max(0, $totalMinor) - $dueNow;
        if (in_array($method,['cash','cash_on_arrival','on_arrival'],true)) {
            $effective=0; $split=['fee'=>0,'remainder'=>max(0,$totalMinor)];
            $dueNow=0; $arrival=max(0,$totalMinor);
        }

        return [
            'channel'               => $channel,
            'standard_rate_pct'     => $standard,
            'effective_rate_pct'    => $effective,
            'rate_source'           => self::resolve($listing, $channel, $business)['source'],
            'fee_type'              => 'percentage',
            'plan_eligible'         => $eligible,
            'currency'              => strtoupper($currency),
            'total_minor'           => max(0, $totalMinor),
            'fee_minor'             => $split['fee'],
            'merchant_share_minor'  => $split['remainder'],
            'due_now_minor'         => $dueNow,
            'arrival_balance_minor' => $arrival,
            'method'                => $method,
        ];
    }
}
