@extends('layouts.staff')
@section('title', 'Call log')
@section('content')
    <x-head title="Call log" lead="Every call to a carrier. Identifiers are masked; the full answer opens on a call's page (admin, recorded)." />
    <x-section>
        <form method="get" action="{{ route('staff.calls') }}" class="filters">
            <select name="supplier"><option value="">All carriers</option>@foreach ($suppliers as $s)<option value="{{ $s }}" @selected(($f['supplier'] ?? '') === $s)>{{ $s }}</option>@endforeach</select>
            <select name="outcome"><option value="">All results</option>@foreach (['success', 'warning', 'failed', 'unknown'] as $o)<option value="{{ $o }}" @selected(($f['outcome'] ?? '') === $o)>{{ ucfirst($o) }}</option>@endforeach</select>
            <input type="search" name="q" value="{{ $f['q'] ?? '' }}" placeholder="Transaction ID, operation or error code">
            <button class="btn ghost" type="submit">Filter</button>
        </form>
    </x-section>
    <x-section flush>
        @if ($calls->isEmpty())
            <p class="empty">No calls.</p>
        @else
            <div class="table-scroll"><table>
                <thead><tr><th>#</th><th>When (UTC)</th><th>Carrier</th><th>Operation</th><th>Result</th><th>Error</th><th class="num">ms</th><th>Transaction ID</th></tr></thead>
                <tbody>
                @foreach ($calls as $c)
                    <tr>
                        <td><a href="{{ route('staff.calls.show', $c) }}">{{ $c->id }}</a></td>
                        <td>{{ Fmt::dateTime($c->created_at) }}</td><td>{{ $c->supplier }}</td>
                        <td>{{ $c->operation }}@if ($c->state_changing) <x-status value="info" label="change" />@endif</td>
                        <td><x-status :value="$c->outcome" /></td>
                        <td>{{ $c->error_code }}</td><td class="num">{{ number_format($c->duration_ms) }}</td>
                        <td class="code">{{ $c->transaction_id }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
        @endif
    </x-section>
    <x-pager :items="$calls" />
@endsection
