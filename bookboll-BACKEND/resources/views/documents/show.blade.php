<!doctype html>
<html lang="en"><head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="referrer" content="no-referrer">
<title>{{ $d['title'] }} · {{ $doc->reference }} · Bookboll</title>
<style>
*{box-sizing:border-box}body{margin:0;background:#f3f6fb;color:#142743;font:15px/1.5 Arial,sans-serif}
main{max-width:650px;margin:44px auto;padding:0 16px}article{background:white;border:1px solid #dbe4ef;border-radius:18px;padding:32px}
header{border-bottom:1px solid #dae3ed;padding-bottom:22px}header b{font-size:20px;color:#1854cf;letter-spacing:-.7px}
.right{float:right;color:#53647c;font-size:13px;padding-top:5px}
h1{font-weight:600;font-size:19px;margin:24px 0 2px}h2{font-size:12px;letter-spacing:1px;color:#53647c;text-transform:uppercase;margin:22px 0 4px}
.amount{font-size:34px;letter-spacing:-1px;margin:0;font-weight:bold}
.sub,footer{font-size:13px;color:#52647d}p{margin:4px 0}strong{font-size:17px}section{padding:18px 0 6px}
.notice{background:#fff4d6;padding:10px 14px;color:#844709;border-radius:9px;margin:14px 0}
table{width:100%;border-collapse:collapse;table-layout:fixed}td{padding:10px 0;border-bottom:1px solid #e8edf3;vertical-align:top;overflow-wrap:anywhere}td:last-child{text-align:right;font-weight:600;padding-left:10px}td:first-child{width:48%;color:#53647c}
nav{margin-top:24px;display:flex;gap:10px}a{display:block;flex:1;text-decoration:none;text-align:center;border-radius:10px;font-weight:bold;color:white;background:#1956d6;padding:13px 8px}a:focus-visible{outline:3px solid #0d9488}a:hover{background:#1043b4}
footer{text-align:center;padding:16px 4px}section,header{overflow-wrap:anywhere}
.tax{page-break-inside:avoid}.tax tr:last-child td{font-weight:bold;color:inherit}.tax small{display:block;overflow-wrap:anywhere}
@if($pdf)
body{font:12px/1.4 'DejaVu Sans',sans-serif;background:white}main{margin:0;padding:0}article{padding:12px;border:0}tr{page-break-inside:avoid}td{padding:4px 0;word-wrap:break-word}section{padding:8px 0}h1,h2{margin-top:12px}header{padding-bottom:10px}
@else
@media(max-width:540px){main{margin:14px auto;padding:0 10px}article{padding:20px 16px}body{font-size:14px}.amount{font-size:28px}.right{float:none;display:block;margin-top:4px}td:first-child{width:43%}}
@media screen and (prefers-color-scheme:dark){body{background:#0e1726;color:#eef4ff}article{background:#172539;border-color:#344761}header b{color:#91baff}td,header{border-color:#344761}.right,.sub,footer,h2,td:first-child{color:#b7c9df}.notice{background:#392d1c;color:#ffda91}}
@media print{nav,footer{display:none}body{background:white}main{margin:0}article{border:none}}
@endif
</style></head><body>
<main>
<article>
<header><b>Bookboll</b><span class="right">{{ $doc->reference }}</span>
<h1>{{ $d['title'] }}</h1>
@if(isset($d['total']))<p class="amount">{{ $d['total'] }}</p>@endif
<p class="sub">{{ $d['date'] }}</p>
</header>
@if($notice)<p class="notice">{{ $notice }}</p>@endif
<section>
<strong>{{ $d['subject'] }}</strong>
@if(!empty($d['business']))<p class="sub">{{ $d['business'] }}</p>@endif
@if(!empty($d['name']))<p>{{ $d['name'] }}</p>@endif
</section>
@if(!empty($d['items']))
<h2>Items</h2><table>
@foreach($d['items'] as [$label,$value])<tr><td>{{ $label }}</td><td>{{ $value }}</td></tr>@endforeach
<tr><td>Total</td><td>{{ $d['total'] }}</td></tr>
</table>
@endif
@if(!empty($d['tax']))
@php
    $tax = $d['tax'];
    $format = static fn($minor) => $tax['currency'].' '.number_format($minor/$tax['factor'], \App\Support\Money::exponent($tax['currency']));
@endphp
<div class="tax">
<h2>{{ $doc->kind === 'refund' ? 'Tax returned' : 'Tax breakdown' }}</h2>
<table>
<tr><td>Excluding tax</td><td>{{ $format($tax['net_minor']) }}</td></tr>
@foreach($tax['components'] as $component)
<tr><td>{{ $component['name'] }} · {{ $component['rate_bps']/100 }}%
@if(!empty($component['before_discount']))<small>Before discounts</small>@endif
@if(!empty($component['registration_number']))<small>Tax ID · {{ $component['registration_number'] }}</small>@endif
</td><td>{{ $format($component['amount_minor']) }}</td></tr>
@endforeach
<tr><td>Including tax</td><td>{{ $format($tax['total_minor']) }}</td></tr>
</table>
</div>
@endif
@if($d['details'])
<h2>Details</h2><table>
@foreach($d['details'] as $label=>$value)
@if($label !== 'Cancellation' && filled($value))<tr><td>{{ $label }}</td><td>{{ $value }}</td></tr>@endif
@endforeach
</table>
@endif
@if(!empty($d['details']['Cancellation']))
<section style="page-break-inside:avoid" lang="en" dir="ltr" translate="no">
<h2>Cancellation</h2>
<p>{{ $d['details']['Cancellation'] }}</p>
</section>
@endif
@if(!empty($d['payments']))
<h2>Payment history</h2><table>
@foreach($d['payments'] as [$label,$value])<tr><td>{{ $label }}</td><td>{{ $value }}</td></tr>@endforeach
</table>
@endif
@if(!$pdf)
<nav><a href="{{ request()->url() }}/pdf">Download PDF</a>
@if(empty($d['legacy']))<a href="#" id="print" style="background:#eaf0fc;color:#1647a5">Print</a>@endif
</nav>
<script nonce="{{ $nonce }}">document.getElementById('print')?.addEventListener('click',e=>{e.preventDefault();window.print()})</script>
@endif
</article>
@if(!$pdf)<footer>Private document · Only share with people you trust.</footer>@endif
</main></body></html>
