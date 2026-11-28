<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\{Business, Listing, Venue};
use App\Support\{AccountAdministration, CommissionPolicy, MarketSettings};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class BusinessFeeController extends Controller
{
    private function authorizeActor(Request $request): void
    {
        abort_unless(AccountAdministration::isSuperAdmin($request->user()), 403, 'Only superadmins can change booking fees.');
    }

    private function overrides(Business $business): array
    {
        return ['marketplace' => $business->marketplace_commission_rate === null ? null : (float) $business->marketplace_commission_rate,
            'website' => $business->website_commission_rate === null ? null : (float) $business->website_commission_rate];
    }

    public function show(Request $request, int $id)
    {
        $this->authorizeActor($request);
        $business = Business::findOrFail($id);
        $overrides = $this->overrides($business);
        $venues = Venue::where('business_id', $id)->orWhere(function ($q) use ($business) {
            $q->whereNull('business_id')->whereIn('owner_user_id', array_filter([$business->owner_id, $business->legacy_owner_id]));
        })->orderBy('name')->get()->map(function ($venue) {
            $geography = app(MarketSettings::class)->config(app(\App\Services\BookingWalletService::class)->countryIdForVenue($venue), $venue->city_id ? \Nnjeim\World\Models\City::find($venue->city_id) : null);
            return ['id' => $venue->id, 'name' => $venue->name,
                'marketplace' => (float) $geography['effective']['facility'], 'website' => (float) $geography['effective']['site'],
                'marketplace_source' => $geography['sources']['facility'], 'website_source' => $geography['sources']['site'],
                'listing_overrides' => Listing::where('venue_id', $venue->id)->where(fn ($q) => $q->whereNotNull('commission_rate')->orWhereNotNull('website_commission_rate'))->count()];
        });
        return sendSuccess('Business booking fees', ['overrides' => $overrides, 'revision' => hash('sha256', json_encode($overrides)),
            'venues' => $venues, 'history' => AccountAdministration::history('business', $id)->where('action', 'business.fees_changed')->values()]);
    }

    public function update(Request $request, int $id)
    {
        $this->authorizeActor($request);
        $data = $request->validate(['marketplace' => 'present|nullable|numeric|between:0,100|decimal:0,2',
            'website' => 'present|nullable|numeric|between:0,100|decimal:0,2', 'revision' => 'required|string', 'reason' => 'required|string|min:5|max:500']);
        DB::transaction(function () use ($request, $id, $data) {
            $business = Business::whereKey($id)->lockForUpdate()->firstOrFail();
            $before = $this->overrides($business);
            abort_unless(hash_equals(hash('sha256', json_encode($before)), $data['revision']), 409, 'Booking fees changed. Reopen this form before saving.');
            $business->forceFill(['marketplace_commission_rate' => $data['marketplace'], 'website_commission_rate' => $data['website']])->save();
            AccountAdministration::audit($request, 'business.fees_changed', 'business', $id, ['before' => $before, 'after' => $this->overrides($business), 'reason' => $data['reason']]);
        });
        return sendSuccess('Booking fees saved. Existing bookings keep their recorded fees.');
    }
}
