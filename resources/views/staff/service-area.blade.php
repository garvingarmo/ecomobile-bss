@extends('layouts.staff')
@section('title', 'Service area')
@section('content')
    @include('staff.plans._tabs')
    <h1>Service area</h1>
    <p class="lead">A ZIP must be listed and on before a line can be activated there. {{ number_format($total) }} ZIPs listed. Load or update the list with <span class="mono">php artisan zips:import file.csv</span> on the server.</p>
    <div class="card">
        <form method="get" action="{{ route('staff.service-area') }}" class="actions">
            <input type="search" name="q" value="{{ $q }}" placeholder="ZIP, city or state" style="flex:1;min-width:200px">
            <button class="btn ghost" type="submit">Find</button>
        </form>
    </div>
    @if ($q !== '')
        <div class="table-wrap" style="margin-bottom:16px">
            <table>
                <thead><tr><th>ZIP</th><th>City</th><th>State</th><th>County</th><th>On</th>@if (auth()->user()->hasRole('admin'))<th></th>@endif</tr></thead>
                <tbody>
                @forelse ($zips as $z)
                    <tr><td class="mono">{{ $z->zip }}</td><td>{{ $z->city }}</td><td>{{ $z->state }}</td><td>{{ $z->county }}</td>
                        <td><span class="badge {{ $z->active ? 'ok' : '' }}">{{ $z->active ? 'on' : 'off' }}</span></td>
                        @if (auth()->user()->hasRole('admin'))<td><form method="post" action="{{ route('staff.service-area.toggle', $z->zip) }}" class="actions">@csrf<input type="text" name="reason" placeholder="Why" required minlength="5" style="width:130px;min-height:34px"><button class="btn ghost" style="min-height:34px;padding:0 10px">{{ $z->active ? 'Switch off' : 'Switch on' }}</button></form></td>@endif</tr>
                @empty
                    <tr><td colspan="6" class="muted">Not found.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    @endif
    <h2>By state</h2>
    <div class="table-wrap">
        <table>
            <thead><tr><th>State</th><th>ZIPs</th><th>On</th></tr></thead>
            <tbody>
            @forelse ($byState as $s)<tr><td>{{ $s->state }}</td><td>{{ number_format($s->n) }}</td><td>{{ number_format($s->on_n) }}</td></tr>
            @empty<tr><td colspan="3" class="muted">No ZIPs loaded yet.</td></tr>@endforelse
            </tbody>
        </table>
    </div>
@endsection
