<?php
namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Listing;
use App\Services\ListingService;
use App\Services\ListingDashboardService;
use App\Support\AccessScope;
use Illuminate\Http\Request;

class ListingController extends Controller
{
    public function __construct(
        protected ListingService $listingService,
        protected ListingDashboardService $listingDashboardService,
    ) {}

    public function index(Request $request)
    {
        return $this->listingService->all($request);
    }

    public function store(Request $request)
    {
        return $this->listingService->create($request);
    }

    public function show($id)
    {
        return $this->listingService->show($id);
    }

    public function update(Request $request, $id)
    {
        $this->guardLegacyContent($request, $id, $request->hasFile('images'));
        return $this->listingService->update($request, $id);
    }

    // These older endpoints write directly to live fields and physically remove
    // assets. Only the dashboard editor can submit replacements for review.
    private function guardLegacyContent(Request $request, $id, bool $changesImages): void
    {
        $actor = $request->user();
        if (!AccessScope::isProviderScoped($actor)) return;
        $listing = Listing::findOrFail($id);
        abort_unless(AccessScope::canTouchVenue($actor, (int) $listing->venue_id), 403);
        if (($listing->approval_status ?? Listing::APPROVAL_APPROVED) !== Listing::APPROVAL_APPROVED) return;
        $request->mergeIfMissing(['name' => $listing->name, 'description' => $listing->description]);
        abort_if($changesImages || $request->input('name') !== $listing->name
            || ($request->input('description') ?? '') !== ($listing->description ?? ''),
            409, 'Use the dashboard listing editor to submit changes to the title, description or photos for approval.');
    }

    public function destroy($id)
    {
        return $this->listingService->delete($id);
    }

    public function fetchListings(Request $request)
    {
        return $this->listingService->fetchListings($request);
    }

    public function fetchSuggestedListings(Request $request)
    {
        return $this->listingService->fetchSuggestions($request);
    }

    public function fetchListing($id)
    {
        return $this->listingService->listing($id);
    }

    public function fetchTimeSlots(Request $request)
    {
        return $this->listingService->fetchTimeSlots($request);
    }

    public function fetchAddons($listing_id)
    {
        return $this->listingService->fetchAddons($listing_id);
    }

    public function fetchRecurringBookedSlots(Request $request)
    {
        return $this->listingService->fetchRecurringBookedSlots($request);
    }

    public function sort(Request $request)
    {
        return $this->listingService->updateSortOrder($request);
    }

    public function uploadImage(Request $request, $id)
    {
        $this->guardLegacyContent($request, $id, true);
        return $this->listingService->uploadImage($request, $id);
    }

    public function deleteImage(Request $request, $id)
    {
        $this->guardLegacyContent($request, $id, true);
        return $this->listingService->deleteImage($request, $id);
    }

    public function lockSlot(Request $request)
    {
        return $this->listingService->lockSlot($request);
    }

    public function lockSlots(Request $request)
    {
        return $this->listingService->lockSlots($request);
    }

    public function unlockSlot(Request $request)
    {
        return $this->listingService->unlockSlot($request);
    }

    public function unlockAllSlots(Request $request)
    {
        return $this->listingService->unlockAllSlots($request);
    }

    public function extendSlotLock(Request $request)
    {
        return $this->listingService->extendSlotLock($request);
    }

    public function checkSlotAvailability(Request $request)
    {
        return $this->listingService->checkSlotAvailability($request);
    }

    public function mobileListingsList(Request $request)
    {
        return $this->listingService->mobileListingsList($request);
    }

    // ── New admin dashboard (apps/admin Listings.vue) ─────────────────────────

    public function dashboard(Request $request)
    {
        return $this->listingDashboardService->index($request);
    }

    public function dashboardShow($id)
    {
        return $this->listingDashboardService->show($id);
    }

    public function dashboardStore(Request $request)
    {
        return $this->listingDashboardService->store($request);
    }

    /** Copy a listing into a venue the caller may touch. */
    public function dashboardDuplicate(Request $request, $id)
    {
        return $this->listingDashboardService->duplicate($request, $id);
    }

    public function dashboardUpdate(Request $request, $id)
    {
        return $this->listingDashboardService->update($request, $id);
    }

    public function dashboardDestroy($id)
    {
        return $this->listingDashboardService->destroy($id);
    }

    public function dashboardPatch(Request $request, $id)
    {
        return $this->listingDashboardService->patch($request, $id);
    }

    public function dashboardSort(Request $request)
    {
        return $this->listingDashboardService->sort($request);
    }
}
