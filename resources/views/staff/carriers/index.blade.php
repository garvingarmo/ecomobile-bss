@extends('layouts.staff')
@section('title', 'Carriers')
@section('content')
    <h1>Carriers</h1>
    <p class="lead">The carriers the BSS connects to, their status, and requests waiting for them.</p>
    <div class="table-wrap">
        <table>
            <thead><tr><th>Carrier</th><th>Network</th><th>Status</th><th>API</th><th>Activated by</th><th>Plans</th><th>Waiting</th><th>Unclear</th></tr></thead>
            <tbody>
            @forelse ($carriers as $c)
                @php($q = $queue[$c->code] ?? collect())
                <tr>
                    <td><a href="{{ route('staff.carriers.show', $c) }}"><b>{{ $c->name }}</b></a> <span class="muted mono">{{ $c->code }}</span></td>
                    <td>{{ strtoupper(implode(', ', $c->networks ?? [])) }}</td>
                    <td><span class="badge {{ in_array($c->status, ['live']) ? 'ok' : (in_array($c->status, ['paused', 'retired']) ? 'bad' : 'warning') }}">{{ $c->status }}</span></td>
                    <td><span class="badge {{ $c->circuit === 'closed' ? 'ok' : 'bad' }}">{{ $c->circuit === 'closed' ? 'reachable' : 'down' }}</span></td>
                    <td>{{ $c->handled_by === 'bss' ? 'BSS' : 'Telgoo5' }}</td>
                    <td><a href="{{ route('staff.carriers.plans', $c) }}">{{ $c->plans_count }}</a></td>
                    <td>{{ ($q['waiting'] ?? 0) + ($q['sending'] ?? 0) }}</td>
                    <td>@if ($q['unclear'] ?? 0)<a href="{{ route('staff.queue', ['carrier' => $c->code, 'status' => 'unclear']) }}"><span class="badge unknown">{{ $q['unclear'] }}</span></a>@else 0 @endif</td>
                </tr>
            @empty
                <tr><td colspan="8" class="muted">No carriers yet: run <span class="mono">php artisan carriers:setup --apply</span> on the server.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
@endsection
