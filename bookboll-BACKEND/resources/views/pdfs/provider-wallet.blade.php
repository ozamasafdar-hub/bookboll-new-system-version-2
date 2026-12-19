<!doctype html>
<html><head><meta charset="utf-8">
<style>
body{font:12px DejaVu Sans;color:#142938;margin:26px}
h1{font-size:21px;margin:9px 0 3px}p{color:#526579;line-height:1.6}
.brand{color:#175fc2;font-size:16px;font-weight:bold}
table{border-collapse:collapse;width:100%;margin-top:24px}
td,th{padding:12px;border-bottom:1px solid #dde7ef;text-align:left}
th{background:#eff4f8}td:last-child,th:last-child{text-align:right}
.negative{color:#ae3030}.total{font-size:14px}.note{font-size:10px}
</style></head>
<body>
<div class="brand">Bookboll</div>
<h1>{{ $title }}</h1>
<p>Wallet #{{ $wallet }} · {{ $timezone }} · {{ $currency }}</p>
@if($estimated)<p>Reconstructed history. Only the requested amount is confirmed.</p>@endif
<table>
@forelse($summary as $label=>$value)
<tr><td>{{ $label }}</td><td class="{{ $value < 0 ? 'negative' : '' }}">{{ number_format($value/100,2) }}</td></tr>
@empty
<tr><td colspan="2">{{ count($rows) ? 'No net change' : 'No activity recorded' }}</td></tr>
@endforelse
<tr class="total"><th>{{ isset($monthly) ? 'Monthly wallet change' : 'Payout requested' }}</th><th>{{ $currency }} {{ number_format($total/100,2) }}</th></tr>
</table>
@if(isset($monthly) && count($rows))<p>Includes pending funds. Only cleared funds count towards a payout.</p>@endif
@if(count($rows))<p class="note">For all {{ count($rows) }} entries, download the CSV from your wallet.</p>@endif
</body></html>
