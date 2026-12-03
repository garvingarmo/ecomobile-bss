@extends('layouts.staff')
@section('title', 'Call log')
@section('content')
    <h1>Call log</h1>
    <p class="lead">Every call to an aggregator. Identifiers are masked; the full answer opens on a call's page (admin, recorded).</p>
    <div class="card">
        <form method="get" action="{{ route('staff.calls') }}" class="actions">
            <select name="supplier" style="width:auto"><option value="">All aggregators</option>
                @foreach ($suppliers as $s)<option value="{{ $s }}" @selected(($f['supplier'] ?? '') === $s)>{{ $s }}</option>@endforeach</select>
            <select name="outcome" style="width:auto"><option value="">All results</option>
                @foreach (['success', 'warning', 'failed', 'unknown'] as $o)<option value="{{ $o }}" @selected(($f['outcome'] ?? '') === $o)>{{ $o }}</option>@endforeach</select>
            <input type="search" name="q" value="{{ $f['q'] ?? '' }}" placeholder="Transaction ID, operation or error code" style="flex:1;min-width:200px">
            <button class="btn ghost" type="submit">Filter</button>
        </form>
    </div>
    <div class="table-wrap">
        <table>
            <thead><tr><th>#</th><th>When (UTC)</th><th>Aggregator</th><th>Operation</th><th>Result</th><th>Error</th><th>ms</th><th>Transaction ID</th></tr></thead>
            <tbody>
            @forelse ($calls as $c)
                <tr>
                    <td><a href="{{ route('staff.calls.show', $c) }}">{{ $c->id }}</a></td>
                    <td>{{ $c->created_at }}</td><td>{{ $c->supplier }}</td>
                    <td>{{ $c->operation }}@if ($c->state_changing) <span class="badge">change</span>@endif</td>
                    <td><span class="badge {{ $c->outcome }}">{{ $c->outcome }}</span></td>
                    <td>{{ $c->error_code }}</td><td>{{ number_format($c->duration_ms) }}</td>
                    <td class="mono">{{ $c->transaction_id }}</td>
                </tr>
            @empty
                <tr><td colspan="8" class="muted">No calls.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <div class="pager">
        @if ($calls->previousPageUrl())<a href="{{ $calls->previousPageUrl() }}">← Newer</a>@endif
        <span>Page {{ $calls->currentPage() }} of {{ $calls->lastPage() }}</span>
        @if ($calls->nextPageUrl())<a href="{{ $calls->nextPageUrl() }}">Older →</a>@endif
    </div>
@endsection
