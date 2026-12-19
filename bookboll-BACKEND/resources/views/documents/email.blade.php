<!doctype html>
<html lang="en"><head><meta name="viewport" content="width=device-width, initial-scale=1"></head>
<body style="margin:0;padding:24px 12px;background:#f3f6fb;font:16px/1.5 Arial,sans-serif;color:#142743">
<div style="max-width:480px;margin:auto;background:white;padding:26px;border:1px solid #dae3ed;border-radius:16px">
<strong style="color:#1956d6;font-size:22px">Bookboll</strong>
<h1 style="font-size:20px;margin:24px 0 4px">{{ $title ?? $d['title'] }}</h1>
@foreach(($items ?? [['receipt'=>$doc,'line'=>'']]) as $item)
@php($receipt = $item['receipt'])
@php($d = $receipt->snapshot)
@if($item['line'])<p style="white-space:pre-line">{{ $item['line'] }}</p>@endif
@if(!empty($d['total']))<strong style="font-size:30px">{{ $d['total'] }}</strong>@endif
@if($notice)<p>{{ $notice }}</p>@endif
<p>{{ $d['subject'] }}<br>{{ $receipt->reference }} · {{ $d['date'] }}</p>
<a href="{{ $receipt->link() }}" style="display:block;padding:13px;background:#1956d6;color:white;text-align:center;text-decoration:none;font-weight:bold;border-radius:10px">View {{ $doc->kind==='invoice'?'invoice':'receipt' }}</a>
@endforeach
<p style="font-size:13px;color:#52647d">This private link expires in 30 days. Open it to print or download a PDF.</p>
</div></body></html>
