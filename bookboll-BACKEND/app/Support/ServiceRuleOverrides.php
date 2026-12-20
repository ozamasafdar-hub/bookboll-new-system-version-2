<?php

namespace App\Support;

use App\Models\Business;
use App\Models\City;
use App\Models\ClassProgram;
use App\Models\HostedGame;
use App\Models\Venue;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class ServiceRuleOverrides
{
    public const TABLE = 'service_rule_overrides';

    /** Resolve each setting independently. Absence means inherit, including after expiry. */
    public static function resolve(array $targets, bool $staff = false): array
    {
        $targets = array_filter($targets);
        $rules = $staff ? BookingPolicies::forStaff() : BookingPolicies::published();
        $sources = array_fill_keys(array_keys($rules), 'platform');
        $versions = [];
        $own = [];
        $parents = $rules;
        $parentSources = $sources;

        if ($targets) {
            $now = CarbonImmutable::now('UTC');
            $rows = DB::table(self::TABLE)->where(function ($q) use ($targets) {
                foreach ($targets as $scope => $id) {
                    // An array passed directly to orWhere also ORs its entries.
                    // Each alternative must match both the scope and its exact target.
                    $q->orWhere(fn ($target) => $target->where('scope', $scope)->where('target_id', $id));
                }
            })->whereNull('revoked_at')->where('starts_at', '<=', $now)
                ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $now))
                ->orderBy('id')->get()->groupBy('scope');

            foreach (['country', 'city', 'business'] as $scope) {
                if (!isset($targets[$scope])) continue;
                $parents = $rules;
                $parentSources = $sources;
                $own = [];
                foreach ($rows->get($scope, []) as $row) {
                    if ((int) $row->target_id !== (int) $targets[$scope]) continue;
                    $key = $row->rule_key;
                    if (!in_array($key, BookingPolicies::PUBLIC_KEYS, true)) continue;
                    $rules[$key] = is_int($rules[$key]) ? (int) $row->value : $row->value;
                    $sources[$key] = $scope;
                    $versions[$key] = $own[$key] = $row->id;
                }
            }
        }
        return compact('rules', 'sources', 'parents', 'parentSources', 'own', 'versions');
    }

    public static function area(?int $country, ?int $city): array
    {
        // Some older venues have only the city. Never mix a city with a different country.
        $parent = $city ? City::whereKey($city)->value('country_id') : null;
        return ['country' => $country ?: $parent,
            'city' => $parent && (!$country || $country == $parent) ? $city : null];
    }

    public static function businessOf(?Venue $venue): ?Business
    {
        if (!$venue || $venue->operator_type === 'bookboll') return null;
        return $venue->business_id ? Business::find($venue->business_id)
            : Business::forOwnerId($venue->owner_user_id);
    }

    public static function targets(?Venue $venue, ?Business $business): array
    {
        $area = self::area($venue?->country_id, $venue?->city_id);
        $area['country'] ??= $business?->country_id;
        return $area + ['business' => $business?->id];
    }

    public static function venue(?Venue $venue): array
    {
        return self::resolve(self::targets($venue, self::businessOf($venue)))['rules'];
    }

    public static function membership(ClassProgram $program): array
    {
        $rules = self::resolve(self::targets($program->venue, MembershipListingPolicy::business($program)))['rules'];
        return array_intersect_key($rules, array_flip(['trial_cancel_policy', 'membership_checkout_notice']));
    }

    public static function event(HostedGame $game): array
    {
        $venue = $game->eventVenue;
        $rules = $venue ? self::venue($venue) : self::resolve(self::area($game->country_id, $game->city_id))['rules'];
        return array_intersect_key($rules, array_flip(['event_credit_hours', 'event_join_notice']));
    }
}
