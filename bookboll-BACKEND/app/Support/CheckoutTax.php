<?php

namespace App\Support;

use App\Models\{ClassProgram, Listing};
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Prices and components are calculated once in checkout currency minor units. */
final class CheckoutTax
{
    private static function groups(int $business): array
    {
        $rows = DB::table('provider_tax_groups')->where('business_id', $business)
            ->where('active', true)->where('effective_from', '<=', today()->toDateString())
            ->get(['id', 'name', 'pricing', 'discount_basis', 'registration_number', 'components']);
        $groups = [];
        foreach ($rows as $g) {
            $groups[(int) $g->id] = [
                'id' => (int) $g->id, 'name' => $g->name, 'pricing' => $g->pricing,
                'registration_number' => $g->registration_number, 'discount_basis' => $g->discount_basis,
                'components' => json_decode($g->components, true, flags: JSON_THROW_ON_ERROR),
            ];
        }
        return $groups;
    }

    private static function inherited(int $business, array $groups, array $path): ?array
    {
        $overrides = DB::table('provider_tax_assignments')->where('business_id', $business)
            ->where(function ($query) use ($path) {
                foreach ($path as $key => $id) {
                    $query->orWhere($key, $id);
                }
            })->get();
        foreach ($path as $key => $id) {
            $row = $overrides->firstWhere($key, $id);
            if (!$row) continue;
            if ($row->group_id === null) return null;
            if (isset($groups[$row->group_id])) return $groups[$row->group_id];
        }
        $default = DB::table('provider_tax_settings')->where('business_id', $business)->value('default_group_id');
        return $groups[$default] ?? null;
    }

    public static function line(int $amount, ?array $group, int $discount = 0): array
    {
        $rates = array_column($group['components'] ?? [], 'rate_bps');
        $rate = array_sum($rates);
        $included = ($group['pricing'] ?? null) === 'inclusive';
        $denominator = 10000 + ($included ? $rate : 0);
        $before = ($group['discount_basis'] ?? 'after') === 'before';
        $base = $amount + ($before ? $discount : 0);
        $tax = intdiv($base * $rate + intdiv($denominator, 2), $denominator);
        abort_if($included && $tax > $amount, 422, 'This discount exceeds the price excluding tax. Choose a smaller discount.');
        // Allocate the rounded total by weight. A component can exceed its basis
        // point count in cents, so distribute just the remainder after whole units.
        $components = [];
        if ($rate) {
            $parts = PromotionAllocation::distribute($tax % $rate, $rates);
            foreach ($rates as $i => $bps) {
                $components[] = $group['components'][$i] + ['amount_minor' => intdiv($tax, $rate) * $bps + $parts[$i]];
            }
        }
        return [
            ...($before ? ['discount_basis'=>'before', 'basis_minor'=>$base] : []),
            'group_id' => $group['id'] ?? null, 'name' => $group['name'] ?? null, 'rate_bps' => $rate,
            ...(!empty($group['registration_number']) ? ['registration_number'=>$group['registration_number']] : []),
            'pricing' => $group['pricing'] ?? null, 'components' => $components,
            'price_minor' => $amount, 'net_minor' => $amount - ($included ? $tax : 0),
            'included_minor' => $included ? $tax : 0, 'added_minor' => $included ? 0 : $tax,
            'total_minor' => $amount + ($included ? 0 : $tax),
        ];
    }

    public static function booking(Listing $listing, array $slots, array $discounts, array $addons, string $currency): ?array
    {
        if (BookingPromotion::bookbollOwned($listing) || !($business = CommissionPolicy::businessFor($listing))) return null;
        $groups = self::groups($business->id);
        if (!$groups) return null;
        $path = ['listing_id' => $listing->id, 'venue_id' => $listing->venue_id];
        $group = self::inherited($business->id, $groups, $path);
        $extras = [];
        if ($addons) {
            $links = DB::table('add_on_listing as l')->join('add_ons as a', 'a.id', '=', 'l.add_on_id')
                ->where('l.listing_id', $listing->id)->whereIn('a.id', $addons)
                ->orderBy('a.id')->get(['l.id', 'a.id as addon', 'a.price']);
            if ($links->count() !== count(array_unique($addons))) {
                throw ValidationException::withMessages(['add_ons' => 'An add-on is no longer available. Review your booking.']);
            }
            foreach ($links as $link) {
                $extras[] = ['id' => $link->addon, 'price' => Money::toMinor($link->price, $currency),
                    'group' => self::inherited($business->id, $groups, ['addon_link_id' => $link->id] + $path)];
            }
        }
        if (!$group && !array_filter(array_column($extras, 'group'))) return null;
        $priced = [];
        foreach ($slots as $index => $slot) {
            $items = $index === 0 ? $extras : [];
            $base = Money::toMinor($slot['subtotal'], $currency) - array_sum(array_column($items, 'price'));
            abort_if($base < 0, 409, 'Add-on prices changed. Refresh checkout.');
            array_unshift($items, ['id' => null, 'price' => $base, 'group' => $group]);
            $shares = PromotionAllocation::distribute(Money::toMinor($discounts[$index], $currency), array_column($items, 'price'));
            $lines = [];
            foreach ($items as $i => $item) {
                $lines[] = ['addon_id' => $item['id'], 'discount_minor' => $shares[$i]]
                    + self::line($item['price'] - $shares[$i], $item['group'], $shares[$i]);
            }
            $priced[] = self::totals($lines) + ['lines' => $lines];
        }
        $snapshot = self::totals($priced) + ['currency' => $currency, 'slots' => $priced];
        $snapshot['fingerprint'] = hash('sha256', json_encode([$business->id, $path, $snapshot], JSON_THROW_ON_ERROR));
        return $snapshot;
    }

    private static function totals(array $items): array
    {
        $result = [];
        foreach (['price_minor','net_minor','included_minor','added_minor','total_minor'] as $key) {
            $result[$key] = array_sum(array_column($items, $key));
        }
        if (collect($items)->contains(fn($item) => ($item['discount_basis'] ?? '') === 'before' && ($item['discount_minor'] ?? 1) > 0)) {
            $result['discount_basis'] = 'before';
        }
        return $result;
    }

    public static function membership(ClassProgram $program, array $quote): array
    {
        if (!($business = MembershipListingPolicy::business($program)) || !($groups = self::groups($business->id))) return $quote;
        $path = ['program_id' => $program->id];
        if ($program->venue_id && $program->venue?->operator_type !== 'bookboll'
            && ($program->venue?->business_id ?: BusinessMembershipSync::businessIdForOwner($program->venue?->owner_user_id)) == $business->id) {
            $path['venue_id'] = $program->venue_id;
        }
        if (!($group = self::inherited($business->id, $groups, $path))) return $quote;
        $currency = $quote['currency'];
        $firstPrice = Money::toMinor($quote['first_amount'], $currency);
        $discount = max(0, Money::toMinor($quote['regular_amount'], $currency) - $firstPrice);
        $first = self::line($firstPrice, $group, $discount);
        $regular = self::line(Money::toMinor($quote['regular_amount'], $currency), $group);
        $quote['tax'] = ['first' => $first, 'regular' => $regular, 'factor' => Money::factor($currency)];
        $quote['first_amount'] = Money::toMajor($first['total_minor'], $currency);
        $quote['regular_amount'] = Money::toMajor($regular['total_minor'], $currency);
        if ($quote['amount_due_today'] > 0) $quote['amount_due_today'] = $quote['first_amount'];
        if (isset($quote['package_total'])) {
            $quote['package_total'] = Money::toMajor($regular['total_minor'] * ($quote['automatic'] ? $quote['package_months'] : 1), $currency);
        }
        if (isset($quote['minimum_total'])) {
            $months = $quote['commitment_months'];
            $discounted = min($months, $quote['offer_cycles'] ?? 0);
            $quote['minimum_total'] = Money::toMajor($first['total_minor'] * $discounted + $regular['total_minor'] * ($months - $discounted), $currency);
        }
        if (isset($quote['promotion_snapshot'])) {
            $promo = &$quote['promotion_snapshot'];
            $subsidy = $promo['funded_by'] === 'bookboll' ? $promo['discount_minor'] : 0;
            $fee = Money::percentOf($first['net_minor'], $promo['fee_rate']) - $subsidy;
            abort_if($fee < 0, 422, 'This promo exceeds the available commission after tax.');
            $promo['fee_basis_minor'] = $first['net_minor'];
            $promo['customer_minor'] = $first['total_minor'];
            $promo['fee_minor'] = $promo['bookboll_minor'] = $fee;
            $promo['provider_minor'] = $first['total_minor'] - $fee;
        }
        $quote['pre_tax_fingerprint'] = $quote['fingerprint'];
        $quote['fingerprint'] = hash('sha256', json_encode([$quote['fingerprint'], $business->id, $quote['tax']], JSON_THROW_ON_ERROR));
        return $quote;
    }

    public static function redeem(array $quote, int $price): array
    {
        $currency = $quote['currency'];
        $before = Money::toMinor($quote['first_amount'], $currency);
        if (isset($quote['tax'])) {
            $original = $quote['tax']['first'];
            $group = ['discount_basis'=>$original['discount_basis'] ?? 'after', 'registration_number'=>$original['registration_number'] ?? null, 'id' => $original['group_id'], 'name' => $original['name'], 'pricing' => $original['pricing'],
                'components' => array_map(fn ($c) => ['name' => $c['name'], 'rate_bps' => $c['rate_bps']], $original['components'])];
            $quote['tax']['first'] = self::line($price, $group, max(0, $original['price_minor'] - $price));
            $price = $quote['tax']['first']['total_minor'];
        }
        $quote['first_amount'] = $quote['amount_due_today'] = Money::toMajor($price, $currency);
        if (isset($quote['minimum_total'])) {
            $minimum = Money::toMinor($quote['minimum_total'], $currency);
            $quote['minimum_total'] = Money::toMajor(max(0, $minimum - $before + $price), $currency);
        }
        return $quote;
    }
}
