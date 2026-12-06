<?php
namespace App\Http\Controllers;

use App\Services\CustomerBookingCredit;
use Illuminate\Http\Request;

class CustomerBookingCreditController extends Controller
{
    public function index(Request $request, CustomerBookingCredit $credits)
    {
        return sendSuccess('Booking credit', $credits->statement($request->user()));
    }
    public function quote(Request $request, \App\Services\CustomerCreditQuote $quotes)
    {
        $d=$request->validate(['currency'=>'required|string|size:3','due'=>'required|numeric|min:0.01|max:1000000']);
        $currency=strtoupper($d['currency']);
        return sendSuccess('Credit payment quote',$quotes->create($request->user(),$currency,\App\Support\Money::toMinor($d['due'],$currency)));
    }
}
