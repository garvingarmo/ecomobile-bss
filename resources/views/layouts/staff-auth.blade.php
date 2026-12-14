<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="{{ \App\Http\Middleware\SecurityHeaders::ROBOTS }}">
    <title>@yield('title') · EcoMobile BSS</title>
    <link rel="icon" href="{{ asset('img/brand/ecomobile-mark.svg') }}">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    @if (\App\Support\Turnstile::siteKey())<link rel="preconnect" href="https://challenges.cloudflare.com">@endif
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="{{ asset('css/staff.css') }}?v={{ filemtime(public_path('css/staff.css')) }}">
</head>
<body class="auth">
<div class="auth-wrap">
    <aside class="auth-brand" aria-hidden="true">
        <img src="{{ asset('img/brand/ecomobile-horizontal-white.svg') }}" alt="">
        <div>
            <h2>EcoMobile <span>BSS</span></h2>
            <p>Staff tools for SIMs, lines and the networks behind them. EcoMobile staff only.</p>
        </div>
        <div class="f">EcoMobile BSS</div>
    </aside>
    <main class="auth-side">
        <div class="auth-mobile-logo"><img src="{{ asset('img/brand/ecomobile-horizontal-white.svg') }}" alt="EcoMobile"></div>
        <div class="auth-card">
            @if (session('ok'))<div class="msg ok" data-flash>{{ session('ok') }}</div>@endif
            @yield('content')
        </div>
    </main>
</div>
</body>
</html>
