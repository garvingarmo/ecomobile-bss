@extends('layouts.staff')
@section('title', 'Service area')
@section('content')
    @php($admin = auth()->user()->hasRole('admin'))
    <x-head title="Service area (T-Mobile)" lead="PWG's T-Mobile footprint: a T-Mobile plan is offered in a ZIP only when the ZIP is listed and on. Other networks are not limited by this list. Loaded on the server with zips:import.">
        <x-slot:tabs>@include('staff.plans._tabs')</x-slot:tabs>
        <x-slot:meta><span>ZIPs listed <b>{{ number_format($total) }}</b></span></x-slot:meta>
    </x-head>

    <x-section>
        <form method="get" action="{{ route('staff.service-area') }}" class="filters">
            <input type="search" name="q" value="{{ $q }}" placeholder="ZIP, city or state">
            <button class="btn ghost" type="submit">Find</button>
        </form>
    </x-section>

    @if ($q !== '')
        <x-section title="Found" flush>
            @if ($zips->isEmpty())
                <p class="empty">Not found.</p>
            @else
                <div class="table-scroll"><table>
                    <thead><tr><th>ZIP</th><th>City</th><th>State</th><th>County</th><th>Status</th>@if ($admin)<th></th>@endif</tr></thead>
                    <tbody>
                    @foreach ($zips as $z)
                        <tr><td class="code">{{ $z->zip }}</td><td>{{ $z->city }}</td><td>{{ $z->state }}</td><td>{{ $z->county }}</td>
                            <td><x-status :value="$z->active ? 'on' : 'off'" /></td>
                            @if ($admin)<td><form method="post" action="{{ route('staff.service-area.toggle', $z->zip) }}" class="inline-form">@csrf<input class="sm" type="text" name="reason" placeholder="Reason" required minlength="5"><button class="btn ghost sm">{{ $z->active ? 'Switch off' : 'Switch on' }}</button></form></td>@endif</tr>
                    @endforeach
                    </tbody>
                </table></div>
            @endif
        </x-section>
    @endif

    <x-section title="By state" flush>
        @if ($byState->isEmpty())
            <p class="empty">No ZIPs loaded yet.</p>
        @else
            <div class="table-scroll"><table>
                <thead><tr><th>State</th><th class="num">ZIPs</th><th class="num">On</th></tr></thead>
                <tbody>@foreach ($byState as $s)<tr><td>{{ $s->state }}</td><td class="num">{{ number_format($s->n) }}</td><td class="num">{{ number_format($s->on_n) }}</td></tr>@endforeach</tbody>
            </table></div>
        @endif
    </x-section>
@endsection
