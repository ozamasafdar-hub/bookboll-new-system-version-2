<?php

namespace App\Http\Controllers;

use App\Services\BookingService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class BookingTaxQuoteController extends Controller
{
    public function __invoke(Request $request, BookingService $bookings)
    {
        $input = $request->validate($bookings->customerBookingValidationRules([
            'online_payment', 'deposit_remaining_on_arrival', 'cash_on_arrival',
        ]));
        $result = DB::transaction(fn () => $bookings->prepareCustomerCheckout($input, $request->user(), true));
        if (!empty($result['errors'])) {
            return sendError($bookings->customerCheckoutErrorMessage($result['errors']), $result['errors'], 422);
        }
        $tax = $result['tax'];
        if ($tax) unset($tax['slots']);
        $terms = \App\Support\CustomerServiceTerms::checkout(
            \App\Models\Venue::findOrFail($result['formData']['venue_id']),
            $result['quotedItems'], $result['formData']['payment_method']
        );
        return sendSuccess('Checkout totals', ['tax' => $tax, 'booking_terms' => $terms]);
    }
}
