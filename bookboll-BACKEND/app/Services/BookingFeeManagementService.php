<?php

namespace App\Services;

use App\Models\{Business, ClassProgram, Listing, Venue};
use App\Support\{AccountAdministration, CommissionPolicy, MarketSettings};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Reviewed, channel-specific changes. Selected-only never changes the parent default. */
class BookingFeeManagementService
{
    private const FIELDS = ['marketplace' => 'marketplace_commission_rate', 'website' => 'website_commission_rate', 'collection' => 'collection_commission_rate', 'membership_collection' => 'membership_collection_commission_rate'];

    private function authorize(Request $request): void
    {
        abort_unless(AccountAdministration::isSuperAdmin($request->user()), 403, 'Only superadmins can change booking fees.');
    }

    private function rates($model): array
    {
        return collect(self::FIELDS)->map(fn ($field) => $model->$field === null ? null : (float) $model->$field)->all();
    }

    private function context(string $type, int $id, bool $lock = false): array
    {
        $query = $type === 'business' ? Business::query() : Venue::query();
        $target = $query->when($lock, fn ($q) => $q->lockForUpdate())->findOrFail($id);
        $venues = Venue::query();
        if ($type === 'business') {
            $venues->where(fn ($q) => $q->where('business_id', $id)->orWhere(fn ($legacy) =>
                $legacy->whereNull('business_id')->whereIn('owner_user_id', array_filter([$target->owner_id, $target->legacy_owner_id]))));
        } else {
            $venues->whereKey($id);
        }
        $venues = $venues->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())->get();
        $listings = Listing::whereIn('venue_id', $venues->modelKeys())->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())->get();
        $memberships = ClassProgram::whereIn('venue_id', $venues->modelKeys())->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())->get();
        $tree = $venues->map(function ($venue) use ($listings, $memberships) {
            $probe = (new Listing())->setRelation('venue', $venue);
            $business = CommissionPolicy::businessFor($probe);
            $geography = app(MarketSettings::class)->config(app(BookingWalletService::class)->countryIdForVenue($venue) ?: $business?->country_id, $venue->city);
            return ['id' => $venue->id, 'name' => $venue->name, 'overrides' => $this->rates($venue),
                'business_id' => $business?->id, 'business_rates' => $business ? $this->rates($business) : ['marketplace' => null, 'website' => null, 'collection' => null, 'membership_collection' => null],
                'geography' => ['membership_collection' => ['rate'=>(float)$geography['effective']['membership_collection'], 'source'=>$geography['sources']['membership_collection']], 'marketplace' => ['rate' => (float) $geography['effective']['facility'], 'source' => $geography['sources']['facility']],
                    'website' => ['rate' => (float) $geography['effective']['site'], 'source' => $geography['sources']['site']],
                    'collection' => ['rate'=>(float)$geography['effective']['booking_collection'], 'source'=>$geography['sources']['booking_collection']]],
                'membership_marketplace_geography' => ['rate' => (float) $geography['effective']['program'], 'source' => $geography['sources']['program']],
                'memberships' => $memberships->where('venue_id', $venue->id)->map(fn ($program) => [
                    'id' => $program->id, 'name' => $program->name, 'type' => 'membership',
                    'overrides' => $this->rates($program), 'fixed' => [], 'currency' => $program->currency,
                ])->values()->all(),
                'listings' => $listings->where('venue_id', $venue->id)->map(fn ($listing) => [
                    'id' => $listing->id, 'name' => $listing->name,
                    'overrides' => ['collection'=>$listing->collection_commission_rate === null ? null : (float)$listing->collection_commission_rate, 'marketplace' => $listing->commission_rate === null ? null : (float) $listing->commission_rate,
                        'website' => $listing->website_commission_rate === null ? null : (float) $listing->website_commission_rate],
                    'fixed' => ['marketplace' => CommissionPolicy::fixedDeposit($listing), 'website' => CommissionPolicy::fixedDeposit($listing, 'site')],
                    'base_price' => (float)$listing->base_price, 'payment_options' => $listing->payment_options ?? [],
                    'currency' => CommissionPolicy::currencyFor($listing),
                ])->values()->all(),
            ];
        })->all();
        $snapshot = ['type' => $type, 'id' => $id, 'name' => $target->name, 'overrides' => $this->rates($target), 'venues' => $tree];
        return compact('target', 'venues', 'listings', 'memberships', 'snapshot') + ['revision' => hash('sha256', json_encode($snapshot))];
    }

    public function show(Request $request, string $type, int $id)
    {
        $this->authorize($request);
        $context = $this->context($type, $id);
        return sendSuccess('Booking fees', $context['snapshot'] + ['revision' => $context['revision'],
            'history' => AccountAdministration::history($type, $id)->where('action', $type.'.fees_changed')->values()]);
    }

    private function validate(Request $request, bool $saving): array
    {
        $rules = [
            'channels' => 'required|array|min:1|max:4', 'channels.*' => ['required', 'distinct', Rule::in(array_keys(self::FIELDS))],
            'marketplace' => 'present|nullable|numeric|between:0,100|decimal:0,2',
            'website' => 'present|nullable|numeric|between:0,100|decimal:0,2',
            'collection' => 'nullable|numeric|between:0,100|decimal:0,2',
            'membership_collection' => 'nullable|numeric|between:0,100|decimal:0,2',
            'scope' => ['required', Rule::in(['default', 'all', 'selected'])],
            'venue_ids' => 'present|array', 'venue_ids.*' => 'integer|distinct|min:1',
            'listing_ids' => 'present|array', 'listing_ids.*' => 'integer|distinct|min:1',
            'membership_ids' => 'sometimes|array', 'membership_ids.*' => 'integer|distinct|min:1',
            'revision' => 'required|string', 'reason' => 'required|string|min:5|max:500',
        ];
        if ($saving) $rules += ['confirmed' => 'required|accepted', 'review_token' => 'required|string'];
        $data = $request->validate($rules);
        foreach (array_keys(self::FIELDS) as $key) $data[$key] = ($data[$key] ?? null) === null ? null : (float) $data[$key];
        foreach (['venue_ids', 'listing_ids', 'membership_ids'] as $key) { $data[$key] = array_map('intval', $data[$key] ?? []); sort($data[$key]); }
        sort($data['channels']);
        return $data;
    }

    private function resolve(array $venue, array $listing, string $channel): array
    {
        foreach (['listing' => $listing['overrides'] ?? [], 'venue' => $venue['overrides'], 'business' => $venue['business_rates']] as $source => $rates) {
            if (($rates[$channel] ?? null) !== null) return ['rate' => $rates[$channel], 'source' => $source];
        }
        if (($listing['type'] ?? '') === 'membership' && $channel === 'marketplace') return $venue['membership_marketplace_geography'];
        return $venue['geography'][$channel];
    }

    private function plan(array $context, array $data): array
    {
        abort_unless(hash_equals($context['revision'], $data['revision']), 409, 'Fees or affected items changed. Reload the settings and review again.');
        $before = $context['snapshot'];
        if (array_diff($data['venue_ids'], $context['venues']->modelKeys()) || array_diff($data['listing_ids'], $context['listings']->modelKeys()) || array_diff($data['membership_ids'], $context['memberships']->modelKeys()) || ($before['type'] === 'venue' && $data['venue_ids'])) {
            throw ValidationException::withMessages(['scope' => 'Choose only venues and listings within this business or venue.']);
        }
        $hasSelection = $data['venue_ids'] || $data['listing_ids'] || $data['membership_ids'];
        if (($data['scope'] === 'selected') !== $hasSelection) {
            throw ValidationException::withMessages(['scope' => 'Select the items to update, or use the default/all option without a selection.']);
        }
        $after = $before;
        $changes = [];
        $rows = [];
        if ($data['scope'] !== 'selected') {
            foreach ($data['channels'] as $channel) $after['overrides'][$channel] = $data[$channel];
            $changes[] = ['type' => $before['type'], 'id' => $before['id'], 'rates' => array_intersect_key($after['overrides'], array_flip($data['channels']))];
        }
        foreach ($after['venues'] as $vi => &$venue) {
            $oldVenue = $before['venues'][$vi];
            $selectedVenue = in_array($venue['id'], $data['venue_ids'], true);
            if ($before['type'] === 'business') {
                $venue['business_rates'] = $after['overrides'];
                if ($data['scope'] === 'all' || $selectedVenue) {
                    foreach ($data['channels'] as $channel) $venue['overrides'][$channel] = $selectedVenue ? $data[$channel] : null;
                    $changes[] = ['type' => 'venue', 'id' => $venue['id'], 'rates' => array_intersect_key($venue['overrides'], array_flip($data['channels']))];
                }
            } elseif ($data['scope'] !== 'selected') $venue['overrides'] = $after['overrides'];
            $venueBefore = []; $venueAfter = [];
            foreach ($data['channels'] as $channel) { $venueBefore[$channel] = $this->resolve($oldVenue, [], $channel); $venueAfter[$channel] = $this->resolve($venue, [], $channel); }
            if ($venueBefore !== $venueAfter || $selectedVenue || $data['scope'] === 'all') $rows[] = ['type' => 'venue', 'id' => $venue['id'], 'name' => $venue['name'], 'before' => $venueBefore, 'after' => $venueAfter, 'fixed' => []];
            $children = array_merge($venue['listings'], $venue['memberships']);
            foreach ($children as $oldListing) {
                $listing = $oldListing;
                $kind = $listing['type'] ?? 'listing';
                $childChannels = array_values(array_filter($data['channels'],fn($channel)=>($kind !== 'membership' || $channel !== 'collection') && ($kind !== 'listing' || $channel !== 'membership_collection')));
                if (!$childChannels) continue;
                $selectedListing = in_array($listing['id'], $data[$kind.'_ids'], true);
                if ($data['scope'] === 'all' || $selectedVenue || $selectedListing) {
                    foreach ($childChannels as $channel) $listing['overrides'][$channel] = ($data['scope'] === 'all' || $selectedVenue) ? null : $data[$channel];
                    $changes[] = ['type' => $kind, 'id' => $listing['id'], 'rates' => array_intersect_key($listing['overrides'], array_flip($childChannels))];
                }
                $ratesBefore = []; $ratesAfter = [];
                foreach ($childChannels as $channel) { $ratesBefore[$channel] = $this->resolve($oldVenue, $oldListing, $channel); $ratesAfter[$channel] = $this->resolve($venue, $listing, $channel); }
                $deposits = [];
                if ($kind === 'listing') foreach (array_intersect($childChannels,['marketplace','website']) as $channel) {
                    $deposits[$channel] = ['before'=>$this->depositPreview($oldVenue,$oldListing,$channel),
                        'after'=>$this->depositPreview($venue,$listing,$channel), 'basis'=>$listing['base_price']];
                }
                if ($ratesBefore !== $ratesAfter || $data['scope'] === 'all' || $selectedVenue || $selectedListing) $rows[] = ['type' => $kind, 'id' => $listing['id'], 'name' => $listing['name'], 'venue_name' => $venue['name'], 'before' => $ratesBefore, 'after' => $ratesAfter, 'fixed' => array_intersect_key($listing['fixed'], array_flip($childChannels)), 'currency' => $listing['currency'], 'deposits'=>$deposits];
            }
        }
        unset($venue);
        $binding = collect($data)->except(['confirmed', 'review_token'])->all();
        $token = hash_hmac('sha256', json_encode([$context['revision'], $binding]), config('app.key'));
        return ['before' => $before['overrides'], 'after' => $after['overrides'], 'scope' => $data['scope'], 'channels' => $data['channels'],
            'rows' => $rows, 'listing_count' => count(array_filter($rows, fn ($row) => $row['type'] === 'listing')),
            'membership_count' => count(array_filter($rows, fn ($row) => $row['type'] === 'membership')),
            'unchanged_memberships' => $context['memberships']->count() - count(array_filter($rows, fn ($row) => $row['type'] === 'membership')),
            'unchanged_listings' => $context['listings']->count() - count(array_filter($rows, fn ($row) => $row['type'] === 'listing')),
            'review_token' => $token, 'changes' => $changes];
    }

    private function depositPreview(array $venue, array $listing, string $channel): array
    {
        $options = $listing['payment_options'];
        $rate = $this->resolve($venue,$listing,$channel)['rate'];
        $shared = $options['shared_deposit'] ?? false;
        $floor = $shared ? max($this->resolve($venue,$listing,'marketplace')['rate'],$this->resolve($venue,$listing,'website')['rate']) : $rate;
        $field = !$shared && $channel === 'website' ? 'site_online_deposit_pct' : 'online_deposit_pct';
        $percent = min(70,max($floor,(float)($options[$field] ?? 0)));
        $total = \App\Support\Money::toMinor($listing['base_price'],$listing['currency']);
        $available = CommissionPolicy::canCollectDeposit($total,$rate);
        return ['available'=>$available, 'amount'=>$available ? \App\Support\Money::toMajor(
            CommissionPolicy::depositMinor($total,$rate,$percent,\App\Support\Money::toMinor($listing['fixed'][$channel],$listing['currency'])),$listing['currency']) : null];
    }

    private static function overrides(array $change): array
    {
        $attributes = [];
        foreach ($change['rates'] as $channel => $rate) {
            $field = $change['type'] === 'listing' && $channel === 'marketplace' ? 'commission_rate' : self::FIELDS[$channel];
            $attributes[$field] = $rate;
        }
        return $attributes;
    }

    public function preview(Request $request, string $type, int $id)
    {
        $this->authorize($request);
        $plan = $this->plan($this->context($type, $id), $this->validate($request, false));
        if ($request->boolean('rehearse_agreement')) {
            $workspace = app(PolicyAgreements::class)->workspace($request);
            abort_if($workspace === 'main',403);
            $proposal = [];
            foreach ($plan['changes'] as $change) {
                $proposal[$change['type']][$change['id']] = self::overrides($change);
            }
            DB::transaction(fn () => (new CommissionAgreements($type,$id))->finish($request->user()->id,$proposal,$workspace));
        }
        unset($plan['changes']);
        return sendSuccess('Review fee changes', $plan);
    }

    public function update(Request $request, string $type, int $id)
    {
        $this->authorize($request);
        $data = $this->validate($request, true);
        DB::transaction(function () use ($request, $type, $id, $data) {
            $context = $this->context($type, $id, true);
            $plan = $this->plan($context, $data);
            abort_unless(hash_equals($plan['review_token'], $data['review_token']), 409, 'The selection or rates changed. Review the changes again.');
            $agreements = new CommissionAgreements($type,$id);
            foreach ($plan['changes'] as $change) {
                $model = $change['type'] === $type && $change['id'] === $id ? $context['target'] : $context[$change['type'].'s']->findOrFail($change['id']);
                $model->forceFill(self::overrides($change))->save();
            }
            $agreements->finish($request->user()->id);
            AccountAdministration::audit($request, $type.'.fees_changed', $type, $id, [
                'before' => $plan['before'], 'after' => $plan['after'], 'scope' => $data['scope'], 'channels' => $data['channels'],
                'venue_ids' => $data['venue_ids'], 'listing_ids' => $data['listing_ids'], 'membership_ids' => $data['membership_ids'], 'affected' => $plan['rows'], 'reason' => $data['reason'],
            ]);
        });
        return sendSuccess('Fees saved for the reviewed venues and listings.');
    }
}
