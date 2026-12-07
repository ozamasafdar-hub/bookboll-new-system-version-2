<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Membership payment · Bookboll</title></head>
<body style="font:1.1rem/1.6 system-ui;color:#123b38;margin:10vh auto;max-width:34rem;padding:1.5rem"><main><small>Bookboll</small><h1>Membership payment</h1><p>{{ $message }}</p>
<div style="display:flex;flex-wrap:wrap;gap:.75rem;margin-top:1.5rem">
@if($resumeUrl)<a href="{{ $resumeUrl }}" style="display:inline-block;padding:.6rem 1rem;border-radius:.5rem;background:#08675d;color:white;text-decoration:none">Resume payment</a>@endif
@if($accountUrl)<a href="{{ $accountUrl }}" style="display:inline-block;padding:.6rem 1rem;border-radius:.5rem;background:{{ $resumeUrl ? '#e6f3f1' : '#08675d' }};color:{{ $resumeUrl ? '#08675d' : 'white' }};text-decoration:none">My memberships</a>@endif
</div>
@if(!$accountUrl && !$resumeUrl)<p>You can close this page.</p>@endif
</main></body></html>
