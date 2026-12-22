<?php
namespace App\Http\Controllers;

use App\Exports\BookingsExport;
use App\Http\Controllers\Controller;
use App\Services\BookingService;
use App\Services\CustomerBookingOrder;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;

class BookingController extends Controller
{

    public function __construct(protected BookingService $bookingService)
    {}

    public function index(Request $request)
    {
        return $this->bookingService->all($request);
    }

    public function dashboard(Request $request)
    {
        return $this->bookingService->dashboard($request);
    }

    public function crm($id)
    {
        return $this->bookingService->crm($id);
    }

    public function occupancy(Request $request)
    {
        return $this->bookingService->occupancy($request);
    }

    public function dashboardStore(Request $request)
    {
        return $this->bookingService->dashboardStore($request);
    }

    public function dashboardUpdate(Request $request, $id)
    {
        return $this->bookingService->dashboardUpdate($request, $id);
    }

    public function dashboardCancel(Request $request)
    {
        return $this->bookingService->dashboardCancel($request);
    }

    public function dashboardCollect(Request $request, $id, $paymentId)
    {
        return $this->bookingService->dashboardCollect($request, $id, $paymentId);
    }

    public function dashboardSpecialDays(Request $request)
    {
        return $this->bookingService->dashboardSpecialDays($request);
    }

    public function dashboardPaymentLink(Request $request)
    {
        return $this->bookingService->dashboardPaymentLink($request);
    }

    public function store(Request $request)
    {
        return $this->bookingService->store($request);
    }

    public function show($booking_id)
    {
        return $this->bookingService->getBooking($booking_id);
    }

    public function update(Request $request, $booking_id)
    {
        return $this->bookingService->update($request, $booking_id);
    }

    public function destroy($id)
    {
        return $this->bookingService->delete($id);
    }

    public function cancel(Request $request)
    {
        return $this->bookingService->cancel($request);
    }

    public function dashboardData()
    {
        return $this->bookingService->dashboardData();
    }

    public function dashboardChart(Request $request)
    {
        return $this->bookingService->chartData($request);
    }

    public function formData(Request $request)
    {
        return $this->bookingService->formData($request);
    }

    public function customerDueBookings(Request $request)
    {
        return $this->bookingService->customerDueBookings($request);
    }

    public function bookingsForCalendar(Request $request)
    {
        return $this->bookingService->bookingsForCalendar($request);
    }

    public function calendarDashboard(Request $request)
    {
        return $this->bookingService->calendarDashboard($request);
    }

    public function customerHistory($customerId)
    {
        return $this->bookingService->customerHistory($customerId);
    }

    public function confirmBooking(Request $request)
    {
        return $this->bookingService->createCustomerBooking($request);
    }

    public function createCustomerBooking(Request $request)
    {
        return $this->bookingService->createCustomerBooking($request);
    }

    public function confirm(Request $request)
    {
        return $this->bookingService->confirm($request);
    }

    public function completed(Request $request)
    {
        return $this->bookingService->completed($request);
    }

    public function generateInvoice(Request $request)
    {
        return $this->bookingService->generateInvoice($request);
    }

    public function upcoming(Request $request)
    {
        return $this->bookingService->customerBookings($request, 'upcoming');
    }

    public function recent(Request $request)
    {
        return $this->bookingService->customerBookings($request, 'recent');
    }

    public function validateBooking(Request $request)
    {
        return $this->bookingService->validateBookingRequest($request);
    }

    public function mobileBookingsList(Request $request)
    {
        return $this->bookingService->mobileBookingsList($request);
    }

    public function mobileBookingsFilterOptions(Request $request)
    {
        return $this->bookingService->mobileBookingsFilterOptions($request);
    }

    public function mobileUpdateBooking(Request $request, $booking_id)
    {
        return $this->bookingService->update($request, $booking_id, true);
    }

    public function export(Request $request)
    {
        $bookings = $this->bookingService->getBookingsForExport($request);
        $filename = 'bookings-' . now()->format('Y-m-d') . '.xlsx';

        return Excel::download(new BookingsExport($bookings), $filename);
    }

    public function getPaymentMethods()
    {
        return $this->bookingService->getPaymentMethods();
    }

    public function activity(Request $request, CustomerBookingOrder $orders)
    {
        $data = $request->validate(['brand_owner' => 'nullable|string|max:100']);
        return sendSuccess('My reservations', $orders->activity(
            (int) auth()->id(), $data['brand_owner'] ?? null
        ))->header('Cache-Control', 'private, no-store');
    }

    public function order(Request $request, CustomerBookingOrder $orders)
    {
        $data = $request->validate(['booking_id' => 'required|integer|min:1', 'brand_owner' => 'nullable|string|max:100']);

        return sendSuccess('Booking order', $orders->receipt(
            (int) auth()->id(), (int) $data['booking_id'], $data['brand_owner'] ?? null
        ))->header('Cache-Control', 'private, no-store');
    }

    public function getBookingsByIds(Request $request)
    {
        $request->validate([
            'booking_ids' => ['required', 'string', 'max:2100', 'regex:/^[1-9]\d*(?:,[1-9]\d*){0,99}$/D'],
            'brand_owner' => 'nullable|string|max:100',
        ]);

        $bookingIds = explode(',', $request->booking_ids);
        $bookings = CustomerBookingOrder::owned((int) auth()->id(), $request->brand_owner)->with([
            'venue:id,name',
            'listing:id,name',
            'user:id,name,email',
            'payments',
            'addOns',
        ])
            ->whereIn('id', $bookingIds)
            ->get();

        return sendSuccess('Bookings fetched successfully', [
            'bookings' => $bookings,
        ]);
    }
}
