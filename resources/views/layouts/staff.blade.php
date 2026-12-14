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
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="{{ asset('css/staff.css') }}?v={{ filemtime(public_path('css/staff.css')) }}">
    <script src="{{ asset('js/staff.js') }}?v={{ filemtime(public_path('js/staff.js')) }}"></script>
</head>
<body class="app">
@php($u = auth()->user())
{{-- Side menu (App\Staff\Menu). On phones it opens from the Menu button (no JavaScript: a checkbox). --}}
<input type="checkbox" id="menu-open" class="menu-toggle" aria-hidden="true">
<header class="mobilebar">
    <a class="side-logo" href="{{ route('staff.home') }}"><img src="{{ asset('img/brand/ecomobile-horizontal-white.svg') }}" alt="EcoMobile"></a>
    <span class="side-tag">BSS</span>
    @unless ($u->must_change_password)<label for="menu-open" class="menu-btn">Menu</label>@endunless
</header>
<aside class="side" aria-label="Main menu">
    <div class="side-top">
        <a class="side-logo" href="{{ route('staff.home') }}"><img src="{{ asset('img/brand/ecomobile-horizontal-white.svg') }}" alt="EcoMobile"></a>
        <span class="side-tag">BSS</span>
        <label for="menu-open" class="menu-close" aria-label="Close menu">✕</label>
    </div>
    @unless ($u->must_change_password)
        <nav class="side-nav">
            @foreach (\App\Staff\Menu::for($u) as $group => $items)
                <div class="side-group">
                    <div class="side-group-name">{{ $group }}</div>
                    @foreach ($items as $i)
                        <a href="{{ route($i['route'], $i['params'] ?? []) }}" @class(['side-link', 'on' => request()->routeIs(...$i['on'])]) @if (request()->routeIs(...$i['on'])) aria-current="page" @endif>{{ $i['label'] }}</a>
                    @endforeach
                </div>
            @endforeach
        </nav>
    @endunless
    <div class="side-user">
        <div class="side-who"><b>{{ $u->name }}</b><span>{{ \App\Models\User::ROLE_LABELS[$u->role] ?? $u->role }}</span></div>
        <form method="post" action="{{ route('staff.logout') }}">@csrf<button type="submit">Sign out</button></form>
    </div>
</aside>
<label for="menu-open" class="menu-shade" aria-hidden="true"></label>
<div class="main">
    <main class="page">
        @auth
            @if (! app(\App\Staff\TwoFactor::class)->actionCodeNeeded(auth()->user()))
                <div class="msg warn" style="margin:0 0 14px">Testing: you are not asked for the authenticator code on actions (cancel a line, change a balance, top-ups). Switch it back on in Settings → Security.</div>
            @endif
        @endauth
        {{-- a page that shows its messages itself (e.g. the customer profile, under its header) says so with @section('own-messages') --}}
        @unless (View::hasSection('own-messages'))
            @if (session('ok'))<div class="msg ok" data-flash>{{ session('ok') }}</div>@endif
            @if (session('warn'))<div class="msg warn" data-flash>{{ session('warn') }}</div>@endif
        @endunless
        @yield('content')
    </main>
    <div class="foot">EcoMobile BSS · staff only · every look at SIM codes and full answers is recorded</div>
</div>
@stack('scripts')
@auth
    @if (config('services.google_maps.key'))
        {{-- Address search on every address form (staff.js bssPlaces): Google is loaded once, after the page --}}
        <script src="{{ asset('js/eco-places.js') }}?v={{ @filemtime(public_path('js/eco-places.js')) }}" data-key="{{ config('services.google_maps.key') }}" data-callback="bssPlaces" async defer></script>
    @endif
@endauth
</body>
</html>
