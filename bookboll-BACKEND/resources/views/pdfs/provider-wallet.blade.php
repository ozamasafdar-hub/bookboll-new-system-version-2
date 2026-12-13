<!doctype html><html><head><meta charset="utf-8">
<style>body{font:11px DejaVu Sans;color:#142938}h1{font-size:18px;color:#175fc2}table{border-collapse:collapse;width:100%}td,th{padding:6px;border-bottom:1px solid #dde7ef;text-align:left}tr{page-break-inside:avoid}th{background:#eff4f8}td:last-child,th:last-child{text-align:right}</style></head>
<body><h1>Bookboll · {{ $title }}</h1>
<p>Wallet #{{ $wallet }} · {{ $timezone }} · {{ $currency }}</p>
@if($estimated)<p>Reconstructed history. Only the request total is confirmed.</p>@endif
<table>
@foreach($lines as $label=>$value)<tr><td>{{ $label }}</td><td>{{ number_format($value/100,2) }}</td></tr>@endforeach
<tr><th>Total</th><th>{{ $currency }} {{ number_format($total/100,2) }}</th></tr></table>
<h2>Wallet entries</h2>
<table><thead><tr><th>Entry</th><th>Recorded</th><th>Movement</th><th>{{ $currency }}</th></tr></thead>
<tbody>@foreach($rows as $row)<tr><td>#{{ $row['entry'] }}</td><td>{{ $row['date'] }}</td><td>{{ $row['label'] }}</td><td>{{ number_format($row['amount']/100,2) }}</td></tr>@endforeach</tbody></table>
</body></html>
