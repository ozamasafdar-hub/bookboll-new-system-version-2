<!doctype html>
<html><head><meta charset="utf-8">
<style>
body{font-family:Helvetica, sans-serif;font-size:12px;color:#142938;margin:26px}
h1{font-size:21px;margin:9px 0 3px}p{color:#526579;line-height:1.6}
.brand{color:#175fc2;font-size:16px;font-weight:bold}
table{border-collapse:collapse;width:100%;margin-top:24px}
td,th{padding:12px;border-bottom:1px solid #dde7ef;text-align:left}
th{background:#eff4f8}td:last-child,th:last-child{text-align:right}
.negative{color:#ae3030}.total{font-size:14px}.note{font-size:10px}
.detail{page-break-before:always}.detail td,.detail th{font-size:10px;padding:6px}
.detail tr{page-break-inside:avoid}thead{display:table-header-group}
@if(!isset($monthly))
body{margin:12px;font-size:11px}table{margin-top:12px}td,th{padding:7px}
.brand{border-top:4px solid #175fc2;padding-top:14px}
.detail{page-break-before:{{ count($rows)+count($adjustments)>6?'always':'auto' }};margin-top:28px}
.detail h1{font-size:15px}.total th{background:#e7f1ff;color:#123f7d}
@endif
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
@if(!empty($transfer))
<p>Wise #{{ $transfer['reference'] ?: 'pending' }}<br>
Transfer fee {{ $currency }} {{ number_format($transfer['fee']/100,2) }} · Bank amount {{ $currency }} {{ number_format($transfer['target']/100,2) }}
@if($transfer['returned'])<br>Returned to wallet {{ $currency }} {{ number_format($transfer['returned']/100,2) }}@endif</p>
@endif
@if(!empty($detailed))
<div class="detail">
<h1>Transactions · {{ $title }}</h1>
<table><thead><tr><th>Entry</th><th>Date · {{ $timezone }}</th><th>Movement</th><th>{{ $currency }}</th></tr></thead>
<tbody>
@foreach($rows as $row)
<tr><td>#{{ $row['entry'] }}</td><td>{{ $row['date'] }}</td><td>{{ $row['label'] }}<br>{{ $row['reference'] ?? '' }}</td><td>{{ number_format($row['amount']/100,2) }}</td></tr>
@endforeach
@foreach($adjustments as $label=>$amount)
<tr><td colspan="3">{{ $label }}</td><td>{{ number_format($amount/100,2) }}</td></tr>
@endforeach
<tr><th colspan="3">Requested</th><th>{{ $currency }} {{ number_format($total/100,2) }}</th></tr>
</tbody></table></div>
@elseif(count($rows))<p class="note">For all {{ count($rows) }} entries, download the CSV from your wallet.</p>@endif
</body></html>
