<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Bookboll processing fee statement</title>
<style>
@page{margin:34px 42px}body{font-family:DejaVu Sans,sans-serif;font-size:10px;color:#16323d;line-height:1.4}h1{font-size:23px;margin:12px 0 5px}h2{font-size:13px;margin:14px 0 7px}.brand{font-size:18px;color:#2563eb;font-weight:bold}.muted{color:#58717e}.notice{padding:10px 13px;background:#f1f6fa;border-left:3px solid #2563eb;margin:12px 0}.sandbox{color:#8c5109;font-weight:bold}table{border-collapse:collapse;width:100%;margin-top:6px}td{padding:4px 0;border-bottom:1px solid #e0e8ed;vertical-align:top}td:last-child{text-align:right;font-variant-numeric:tabular-nums}.total td{font-weight:bold;border-top:2px solid #b7cbd8}.ref{font-size:9px;word-break:break-all}.footer{margin-top:12px;padding-top:10px;border-top:1px solid #b7cbd8;font-size:9px;color:#58717e}.section{page-break-inside:avoid}.amount{font-size:22px;font-weight:bold}.label{font-size:10px}.nowrap{white-space:nowrap}
</style></head><body>
@php
$c=$data['cost'];$ccy=$c['settlement_currency'];
$money=fn($v,$currency)=>$currency.' '.number_format(\App\Support\Money::toMajor((int)$v,$currency),\App\Support\Money::exponent($currency));
@endphp
<div class="brand">Bookboll</div>
<h1>Processing fee statement</h1>
<div class="muted">Payment {{ $data['payment_id'] }} @if($data['booking_ref']) | Booking {{ $data['booking_ref'] }} @endif</div>
@if($data['sandbox'])<p class="sandbox">Sandbox transaction - no real money moved</p>@endif
<div class="notice">{{ $data['statement'] }}</div>
<div class="section"><h2>{{ ($data['scope']??'booking')==='checkout' ? 'Stripe fee for this online payment' : 'Stripe fee allocated to this booking' }}</h2>
<div class="amount">{{ $money($c['settlement_fee_minor'],$ccy) }}</div>
<p>{{ $c['payer']==='provider' ? 'Deducted from provider earnings. Non-returned processing costs remain after a refund.' : 'Covered by Bookboll. This processing cost is not charged to the provider wallet.' }}</p>
<table>
<tr><td>Online payment collected</td><td>{{ $money($c['payment_amount_minor'],$data['currency']) }}</td></tr>
<tr><td>Processing-cost equivalent in booking currency</td><td>{{ $money($c['amount_minor'],$data['currency']) }}</td></tr>
@if(isset($c['settlement_payment_minor']))<tr><td>Payment allocated in Stripe settlement currency</td><td>{{ $money($c['settlement_payment_minor'],$ccy) }}</td></tr>@endif
<tr><td>Payment status</td><td>{{ ucfirst($data['payment_status']) }}</td></tr>
</table></div>
@if($data['complete_charge_access'])<div class="section"><h2>Stripe fees on the original charge</h2>
<p class="muted">These components make up the original online payment's Stripe fee. They are not additional deductions. A shared charge can cover more than one booking.</p>
<table>
@if($data['breakdown_verified'])@foreach($c['fee_details'] as $fee)<tr><td>{{ $fee['description'] ?: 'Stripe fee' }}</td><td>{{ $money($fee['amount'],$ccy) }}</td></tr>@endforeach
@else<tr><td colspan="2">Stripe has not supplied a complete itemized breakdown. The confirmed total is shown below.</td></tr>@endif
<tr class="total"><td>Total Stripe fees, including any listed tax</td><td>{{ $money($c['stripe_fee_minor'],$ccy) }}</td></tr>
<tr><td>Gross amount settled by Stripe</td><td>{{ $money($c['settlement_amount_minor'],$ccy) }}</td></tr>
<tr><td>Net after Stripe fees, before Bookboll fees</td><td>{{ $money($c['stripe_net_minor'],$ccy) }}</td></tr>
</table></div>@endif
@if(!empty($data['dispute_fee_minor']))<div class="section"><h2>Additional Stripe dispute fees</h2><div class="amount">{{ $money($data['dispute_fee_minor'],$ccy) }}</div><p>Charged to the payment's original fee payer. Updated from Stripe dispute balance transactions, including any fee returns.</p></div>@endif
<p class="muted">{{ $data['allocation'] }}</p>
<div class="section"><h2>Source references</h2><table class="ref">
<tr><td>Stripe charge</td><td>{{ $c['charge_id'] }}</td></tr>
<tr><td>Stripe balance transaction</td><td>{{ $c['balance_transaction_id'] }}</td></tr>
<tr><td>Verified from Stripe</td><td>{{ $c['verified_at'] }}</td></tr>
<tr><td>Source</td><td>Stripe Balance Transaction API</td></tr>
@if($data['venue_name'])<tr><td>Venue</td><td>{{ $data['venue_name'] }}</td></tr>@endif
</table></div>
<div class="footer">Stripe's itemized Fees report is available separately as a CSV extract when Stripe makes it available. Stripe-issued monthly fee invoices belong to the Bookboll Stripe account. This statement is neither a Stripe invoice nor a customer payment receipt.<br>Generated {{ now()->utc()->format('Y-m-d H:i') }} UTC. Fee evidence does not change the booking, refund or wallet balance.</div>
</body></html>
