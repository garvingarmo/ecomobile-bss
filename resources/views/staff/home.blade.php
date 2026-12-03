@extends('layouts.staff')
@section('title', 'Home')
@section('content')
    <h1>Hello, {{ auth()->user()->name }}</h1>
    <p class="lead">EcoMobile BSS staff site.</p>

    @if ($problems)
        <div class="msg bad"><b>{{ count($problems) }} health problem(s):</b>
            @foreach ($problems as $p) {{ $p['name'] }} ({{ $p['detail'] }})@if (! $loop->last), @endif @endforeach
            · <a href="{{ route('staff.health') }}">Health</a></div>
    @else
        <div class="msg ok">All {{ $checks }} health checks OK.</div>
    @endif

    <div class="grid">
        <div class="stat"><div class="n">{{ number_format($sims->sum()) }}</div><div class="l">SIMs in inventory</div></div>
        <div class="stat"><div class="n">{{ number_format($sims['in_stock'] ?? 0) }}</div><div class="l">in stock</div></div>
        <div class="stat"><div class="n">{{ number_format($calls24h) }}</div><div class="l">aggregator calls, last 24 h</div></div>
        <div class="stat"><div class="n">{{ number_format($failed24h) }}</div><div class="l">of them refused or unanswered</div></div>
    </div>

    <h2>Tools</h2>
    <div class="tiles">
        <a class="tile" href="{{ route('staff.sims.lookup') }}"><b>SIM lookup</b><span>Status of a SIM at its aggregator.</span></a>
        @if (auth()->user()->hasRole('csr'))
            <a class="tile" href="{{ route('staff.sims.codes') }}"><b>SIM codes</b><span>PIN / PUK for a customer. Every look is recorded.</span></a>
        @endif
        @if (auth()->user()->hasRole('csr', 'inventory'))
            <a class="tile" href="{{ route('staff.inventory') }}"><b>Inventory</b><span>SIM stock, batches, search{{ auth()->user()->hasRole('inventory') ? ', import' : '' }}.</span></a>
        @endif
        @if (auth()->user()->hasRole('csr'))
            <a class="tile" href="{{ route('staff.calls') }}"><b>Call log</b><span>Every call to an aggregator and its answer.</span></a>
        @endif
        <a class="tile" href="{{ route('staff.health') }}"><b>Health</b><span>Database, Redis, queue, aggregator settings.</span></a>
        <a class="tile" href="{{ route('staff.password') }}"><b>My password</b><span>Change your password.</span></a>
    </div>
@endsection
