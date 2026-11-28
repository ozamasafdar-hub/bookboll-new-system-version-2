<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\BookingFeeManagementService;
use Illuminate\Http\Request;

class BusinessFeeController extends Controller
{
    public function __construct(private BookingFeeManagementService $fees) {}
    public function show(Request $request, int $id) { return $this->fees->show($request, 'business', $id); }
    public function preview(Request $request, int $id) { return $this->fees->preview($request, 'business', $id); }
    public function update(Request $request, int $id) { return $this->fees->update($request, 'business', $id); }
    public function venueShow(Request $request, int $id) { return $this->fees->show($request, 'venue', $id); }
    public function venuePreview(Request $request, int $id) { return $this->fees->preview($request, 'venue', $id); }
    public function venueUpdate(Request $request, int $id) { return $this->fees->update($request, 'venue', $id); }
}
