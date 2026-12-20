<?php

namespace App\Http\Controllers;

use App\Models\Business;
use App\Models\ClassProgram;
use App\Models\Listing;
use App\Models\Venue;
use App\Support\AccessScope;
use App\Support\CommissionPolicy;
use App\Support\MarketSettings;
use App\Support\MembershipListingPolicy;
use App\Support\ServiceRuleOverrides;
use Illuminate\Http\Request;
use Nnjeim\World\Models\Country;

final class ProviderCommercialTermsController extends Controller
{
    /** Current quotes only. Never expose the platform fee editor, its history or another operator's terms. */
    public function __invoke(Request $request, MarketSettings $markets)
    {
        $user = $request->user();
        abort_unless(AccessScope::isProviderScoped($user) && !AccessScope::isPlatform($user), 403);
        $business = AccessScope::business($user);
        abort_unless($business, 403);
        abort_if($request->hasAny(['business', 'business_id', 'venue', 'venue_id', 'listing_id', 'program_id']), 422);

        $venues = Venue::with('city')->whereIn('id', AccessScope::allowedVenueIds($user) ?? [])
            ->orderBy('name')->orderBy('id')->get()
            // An old owner key can outlive a transfer to a new operator.
            ->filter(fn ($v) => $v->operator_type !== 'bookboll' && ($v->business_id
                ? (int) $v->business_id === $business->id
                : ServiceRuleOverrides::businessOf($v)?->is($business)))->keyBy('id');

        $pins = AccessScope::pinnedListingIds($user);
        $listings = Listing::whereIn('venue_id', $venues->keys())->when($pins, fn ($q) => $q->whereIn('id', $pins))
            ->orderBy('name')->orderBy('id')->get(['id', 'name', 'venue_id', 'commission_rate',
                'website_commission_rate', 'collection_commission_rate'])->groupBy('venue_id');

        $programPins = AccessScope::pinnedProgramIds($user);
        $venuePins = AccessScope::pinsApply($user) && AccessScope::pinnedVenueIds($user);
        $programs = ClassProgram::where(function ($q) use ($venues, $venuePins, $business) {
            $q->whereIn('venue_id', $venues->keys());
            if (!$venuePins) {
                $q->orWhere(function ($unassigned) use ($business) {
                    $owners = array_filter([$business->owner_id, $business->legacy_owner_id]);
                    $unassigned->whereNull('venue_id')->where(fn ($owner) => $owner
                        ->where('operating_business_id', $business->id)->orWhereIn('mapped_owner_user_id', $owners)
                        ->orWhereIn('owner_user_id', array_map('strval', $owners)));
                });
            }
        })->when($programPins, fn ($q) => $q->whereIn('id', $programPins))
            ->where(fn ($q) => $q->whereNull('operator_type')->orWhere(fn ($op) => $op
                ->where('operator_type', 'provider')->where('operating_business_id', $business->id)))
            ->orderBy('name')->orderBy('id')->get(['id', 'name', 'venue_id', 'operator_type', 'operating_business_id',
                'mapped_owner_user_id', 'owner_user_id', 'marketplace_commission_rate', 'website_commission_rate',
                'membership_collection_commission_rate'])
            ->filter(function ($program) use ($venues, $business) {
                $venue = $venues->get($program->venue_id);
                $program->setRelation('venue', $venue);
                // For legacy memberships with no explicit operator, checkout falls back
                // to the program owner if the venue has no business ID.
                return $program->operator_type === 'provider' || $venue?->business_id
                    || MembershipListingPolicy::business($program)?->is($business);
            })->groupBy(fn ($program) => $program->venue_id ?? 0);

        $countries = Country::whereIn('id', $venues->toBase()->map(fn ($v) => $v->city?->country_id ?: $v->country_id)
            ->push($business->country_id)->filter()->unique())->pluck('name', 'id');
        $groups = [];
        if ($programs->has(0) || $venues->isEmpty()) $venues->put(0, null);
        foreach ($venues as $id => $venue) {
            $city = $venue?->city;
            $country = $city?->country_id ?: $venue?->country_id;
            $group = [
                'id' => $id, 'name' => $venue?->name,
                'city' => $city?->name, 'country' => $countries->get($country ?: $business->country_id),
            ];
            foreach (['bookings' => $listings, 'memberships' => $programs] as $key => $catalog) {
                if (!$venue && $key === 'bookings' && $venues->count() > 1) continue;
                $probe = $key === 'bookings' ? new Listing() : new ClassProgram();
                $group[$key] = [
                    'rates' => $this->rates($probe, $venue, $business),
                    'items' => $catalog->get($id, collect())->map(fn ($item) => [
                        'id' => $item->id, 'name' => $item->name,
                        'rates' => $this->rates($item, $venue, $business),
                    ])->values()->all(),
                ];
            }
            if ($venue) {
                // The venue booking uses the marketplace commission. A paid spot is
                // a separate transaction, using the event location only.
                $event = $markets->config($venue->country_id, $city);
                $group['event'] = ['rate' => (float) $event['effective']['event'], 'source' => $event['sources']['event']];
            }
            $groups[] = $group;
        }

        return sendSuccess('Commercial terms', ['business' => $business->name, 'venues' => $groups])
            ->header('Cache-Control', 'private, no-store');
    }

    private function rates(Listing|ClassProgram $item, ?Venue $venue, Business $business): array
    {
        $item->setRelation('venue', $venue);
        $rates = [];
        foreach (['marketplace', 'website', 'collection', 'offline'] as $channel) {
            $rates[$channel] = $item instanceof Listing
                ? CommissionPolicy::resolve($item, $channel === 'website' ? 'site' : $channel, $business)
                : CommissionPolicy::membershipRate($item, $channel, $business);
        }
        return $rates;
    }
}
