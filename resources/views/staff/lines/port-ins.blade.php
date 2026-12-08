@extends('layouts.staff')
@section('title', 'Port-ins')
@section('content')
    <x-head title="Port-ins" lead="Numbers being brought from other carriers. Each is checked at the carrier every 15 minutes; the line activates when the port completes. Needs a fix: correct the details on the line's page. Cancelled automatically after 30 days." />

    <x-section>
        <div class="inline-form" style="flex-wrap:wrap;gap:8px">
            @foreach (['open' => 'Open', 'resolution_required' => 'Needs a fix', 'completed' => 'Completed', 'cancelled' => 'Cancelled', 'all' => 'All'] as $k => $label)
                <a class="btn {{ $status === $k ? '' : 'ghost' }} sm" href="{{ route('staff.port-ins', ['status' => $k]) }}">{{ $label }}@if ($k === 'open') ({{ collect(\App\Models\PortIn::OPEN)->sum(fn ($s) => $counts[$s] ?? 0) }})@elseif ($k !== 'all') ({{ $counts[$k] ?? 0 }})@endif</a>
            @endforeach
        </div>
    </x-section>

    <x-section flush>
        @if ($ports->isEmpty())
            <p class="empty">No port-ins here.</p>
        @else
            <div class="table-scroll"><table>
                <thead><tr><th>Number</th><th>Customer</th><th>Status</th><th>Carrier says</th><th>Started</th><th>Last checked</th></tr></thead>
                <tbody>
                @foreach ($ports as $p)
                    <tr>
                        <td><a href="{{ route('staff.lines.show', $p->line_id) }}"><b>{{ $p->number() }}</b></a><span class="sub">{{ $p->carrier->name }}</span></td>
                        <td>@if ($p->line?->customer)<a href="{{ route('staff.customers.show', $p->line->customer) }}">{{ $p->line->customer->name() }}</a>@else – @endif</td>
                        <td>{!! Fmt::badge(match ($p->status) { 'completed' => 'ok', 'resolution_required', 'failed' => 'bad', 'cancelled' => 'neutral', default => 'warn' }, \App\Models\PortIn::LABELS[$p->status] ?? $p->status) !!}</td>
                        <td class="wrap">{{ $p->carrier_status ?: '–' }}</td>
                        <td>{{ Fmt::dateTime($p->created_at) }}<span class="sub">{{ $p->created_at->diffForHumans() }}</span></td>
                        <td>{{ $p->last_checked_at ? $p->last_checked_at->diffForHumans() : 'not yet' }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
            <x-pager :items="$ports" />
        @endif
    </x-section>
@endsection
