@extends('layouts.staff')
@section('title', 'Home')
@section('content')
    @php($u = auth()->user())
    <x-head :title="'Hello, '.$u->name" lead="EcoMobile BSS staff site." />

    @if ($problems)
        <div class="msg bad"><b>{{ count($problems) }} health {{ count($problems) === 1 ? 'problem' : 'problems' }}:</b>
            @foreach ($problems as $p) {{ $p['name'] }} ({{ $p['detail'] }})@if (! $loop->last), @endif @endforeach
            · <a href="{{ route('staff.health') }}">Health</a></div>
    @else
        <div class="msg ok">All {{ $checks }} health checks OK.</div>
    @endif

    <div class="stats">
        <div class="stat"><div class="n">{{ number_format($sims->sum()) }}</div><div class="l">SIMs in inventory</div></div>
        <div class="stat"><div class="n">{{ number_format($sims['in_stock'] ?? 0) }}</div><div class="l">in stock</div></div>
        <div class="stat"><div class="n">{{ number_format($calls24h) }}</div><div class="l">carrier calls, last 24 hours</div></div>
        <div class="stat"><div class="n">{{ number_format($failed24h) }}</div><div class="l">of them refused or unanswered</div></div>
    </div>

    <x-section title="Tools">
        <div class="tiles">
            <a class="tile" href="{{ route('staff.sims.lookup') }}"><b>SIM lookup</b><span>Status of a SIM at its carrier.</span></a>
            @if ($u->hasRole('csr'))<a class="tile" href="{{ route('staff.sims.codes') }}"><b>SIM codes</b><span>PIN and PUK for a customer. Every look is recorded.</span></a>@endif
            @if ($u->hasRole('csr', 'inventory'))<a class="tile" href="{{ route('staff.inventory') }}"><b>Inventory</b><span>SIM stock, batches, search{{ $u->hasRole('inventory') ? ', import' : '' }}.</span></a>@endif
            @if ($u->hasRole('csr'))<a class="tile" href="{{ route('staff.calls') }}"><b>Call log</b><span>Every call to a carrier and its answer.</span></a>@endif
            @if ($u->hasRole('csr'))<a class="tile" href="{{ route('staff.plans') }}"><b>Plans</b><span>EcoMobile plans, prices, tax rules, service area.</span></a>@endif
            @if ($u->hasRole('csr'))<a class="tile" href="{{ route('staff.carriers') }}"><b>Carriers</b><span>Carriers, their plans and billing codes.</span></a>@endif
            @if ($u->hasRole('csr'))<a class="tile" href="{{ route('staff.queue') }}"><b>Queue</b><span>Requests waiting for a carrier.</span></a>@endif
            @if ($u->hasRole('admin'))<a class="tile" href="{{ route('staff.settings', 'security') }}"><b>Settings</b><span>Security, plans and lifecycle, carriers.</span></a>@endif
            <a class="tile" href="{{ route('staff.health') }}"><b>Health</b><span>Database, Redis, queue, carrier settings.</span></a>
            <a class="tile" href="{{ route('staff.password') }}"><b>My password</b><span>Change your password.</span></a>
        </div>
    </x-section>
@endsection
