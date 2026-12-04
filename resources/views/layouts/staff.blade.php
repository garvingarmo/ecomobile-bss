<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>@yield('title') · EcoMobile BSS</title>
    <link rel="icon" href="{{ asset('img/brand/ecomobile-mark.svg') }}">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="{{ asset('css/staff.css') }}?v={{ filemtime(public_path('css/staff.css')) }}">
</head>
<body>
@php($u = auth()->user())
<header class="top">
    <div class="top-in">
        <a class="top-logo" href="{{ route('staff.home') }}"><img src="{{ asset('img/brand/ecomobile-horizontal-white.svg') }}" alt="EcoMobile"></a>
        <span class="top-tag">BSS</span>
        <div class="top-user">
            <span class="who">{{ $u->name }} · {{ $u->role }}</span>
            <form method="post" action="{{ route('staff.logout') }}">@csrf<button type="submit">Sign out</button></form>
        </div>
    </div>
</header>
@unless ($u->must_change_password)
<nav class="nav" aria-label="Main">
    <div class="nav-in">
        <a href="{{ route('staff.home') }}" @class(['on' => request()->routeIs('staff.home')])>Home</a>
        <a href="{{ route('staff.sims.lookup') }}" @class(['on' => request()->routeIs('staff.sims.lookup*')])>SIM lookup</a>
        @if ($u->hasRole('csr'))<a href="{{ route('staff.sims.codes') }}" @class(['on' => request()->routeIs('staff.sims.codes*')])>SIM codes</a>@endif
        @if ($u->hasRole('csr', 'inventory'))<a href="{{ route('staff.inventory') }}" @class(['on' => request()->routeIs('staff.inventory*')])>Inventory</a>@endif
        @if ($u->hasRole('csr'))<a href="{{ route('staff.calls') }}" @class(['on' => request()->routeIs('staff.calls*')])>Call log</a>@endif
        @if ($u->hasRole('csr'))<a href="{{ route('staff.plans') }}" @class(['on' => request()->routeIs('staff.plans*', 'staff.tax-rules*', 'staff.service-area*')])>Plans</a>@endif
        @if ($u->hasRole('csr'))<a href="{{ route('staff.carriers') }}" @class(['on' => request()->routeIs('staff.carriers*')])>Carriers</a>@endif
        @if ($u->hasRole('csr'))<a href="{{ route('staff.queue') }}" @class(['on' => request()->routeIs('staff.queue*')])>Queue</a>@endif
        @if ($u->hasRole('admin'))<a href="{{ route('staff.settings', 'security') }}" @class(['on' => request()->routeIs('staff.settings*')])>Settings</a>@endif
        <a href="{{ route('staff.health') }}" @class(['on' => request()->routeIs('staff.health')])>Health</a>
    </div>
</nav>
@endunless
<main class="page">
    @if (session('ok'))<div class="msg ok">{{ session('ok') }}</div>@endif
    @yield('content')
</main>
<div class="foot">EcoMobile BSS · staff only · every look at SIM codes and full answers is recorded</div>
</body>
</html>
