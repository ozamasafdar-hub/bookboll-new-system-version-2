<!doctype html>
<html lang="en"><head><meta charset="utf-8"><title>Membership receipt #{{ $receipt->id }}</title>
<style>body{font:13px DejaVu Sans,sans-serif;color:#183044;margin:36px}header{border-bottom:2px solid #146863;padding-bottom:16px;margin-bottom:28px}h1{font-size:23px;margin:10px 0}h2{font-size:16px}table{width:100%;border-collapse:collapse}th,td{text-align:left;padding:10px 0;border-bottom:1px solid #d9e2e4}th{width:36%;font-weight:normal;color:#476170}.total{font-size:22px}</style></head>
<body><header>Bookboll<h1>{{ $receipt->voided_at ? 'Voided membership receipt' : 'Membership payment receipt' }}</h1>Receipt #{{ $receipt->id }} &nbsp; | &nbsp; {{ $receipt->paid_on }}</header>
<h2>{{ $member->program?->name }}</h2><p>{{ $member->program?->venue?->name }}</p><table>
<tr><th>Member</th><td>{{ $member->name }} (#{{ $member->id }})</td></tr>
@if($period)<tr><th>Payment period</th><td>{{ $period->period_start }} @if($period->period_end) to {{ $period->period_end }} @endif</td></tr>@endif
<tr><th>Payment method</th><td>{{ ['stripe'=>'Online card','cash'=>'Cash','card_terminal'=>'Card terminal','bank_transfer'=>'Bank transfer','other'=>'Other offline payment'][$receipt->method] ?? $receipt->method }}</td></tr>
<tr><th>Amount received</th><td class="total">{{ $member->currency }} {{ number_format($receipt->amount, strlen((string) \App\Support\Money::factor($member->currency))-1) }}</td></tr>
@if($receipt->voided_at)<tr><th>Voided on</th><td>{{ $receipt->voided_at->toDateString() }}</td></tr>@endif
</table></body></html>
