<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Venue;
use App\Support\AccessScope;
use App\Support\AccountAdministration;
use App\Support\BusinessPaymentPolicy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class BusinessPaymentPolicyController extends Controller
{
    public function show(Request $request, int $id)
    {
        abort_unless(BusinessPaymentPolicy::platformAdmin($request->user()), 403);
        return sendSuccess('Listing payment permission', ['allowed' => (bool) Business::findOrFail($id)->allow_optional_online_payment]);
    }

    public function update(Request $request, int $id)
    {
        abort_unless(BusinessPaymentPolicy::platformAdmin($request->user()), 403);
        $request->validate(['allowed' => 'required|boolean']);
        $allowed = $request->boolean('allowed');
        DB::transaction(function () use ($request, $id, $allowed) {
            $business = Business::lockForUpdate()->findOrFail($id);
            if ((bool) $business->allow_optional_online_payment === $allowed) return;
            $business->forceFill(['allow_optional_online_payment' => $allowed])->save();
            if (!$allowed) {
                foreach (['listings', 'class_programs'] as $table) {
                    DB::table($table)->where('offline_payment_authority', (string) $id)->update(['offline_payment_authority' => null]);
                }
            }
            AccountAdministration::audit($request, 'business.listing_payment_permission_changed', 'business', $id, ['allowed' => $allowed]);
        });
        return sendSuccess('Listing payment permission saved', ['allowed' => $allowed]);
    }

    public function venue(Request $request, int $id)
    {
        $venues = AccessScope::allowedVenueIds($request->user());
        abort_if($venues !== null && !in_array($id, $venues, true), 403);
        return sendSuccess('Listing payment permission', ['allowed' => BusinessPaymentPolicy::canChoose($request->user(), Venue::findOrFail($id))]);
    }
}
