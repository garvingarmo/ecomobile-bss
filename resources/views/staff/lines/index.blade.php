@extends('layouts.staff')
@section('title', 'Lines')
@section('content')
    @php
        $admin = auth()->user()->hasRole('admin');
    @endphp
    <x-head title="Lines" lead="Lines activated in the BSS. Today's lines stay in their current system until moved.">
        <x-slot:actions>@if ($admin)<a class="btn" href="{{ route('staff.lines.new') }}">Activate a line</a>@endif</x-slot:actions>
    </x-head>

    <x-section>
        <form method="get" action="{{ route('staff.lines') }}" class="filters">
            <select name="run" aria-label="Run by"><option value="">Run by: all</option><option value="bss" @selected(($f['run'] ?? '') === 'bss')>Run by the BSS</option><option value="telgoo5" @selected(($f['run'] ?? '') === 'telgoo5')>Run by Telgoo5</option></select>
            <select name="status"><option value="">All statuses</option>@foreach (\App\Models\Line::STATUSES as $st)<option value="{{ $st }}" @selected(($f['status'] ?? '') === $st)>{{ Fmt::label($st) }}</option>@endforeach</select>
            <label style="display:flex;align-items:center;gap:6px;font-weight:400;white-space:nowrap"><input type="checkbox" name="attention" value="1" @checked($f['attention'] ?? false)> Needs attention</label>
            <input type="search" name="q" value="{{ $f['q'] ?? '' }}" placeholder="Number or SIM">
            <button class="btn ghost" type="submit">Show</button>
        </form>
    </x-section>

    <x-section title="Lines" flush>
        @if ($lines->isEmpty())
            <p class="empty">No lines{{ array_filter($f) ? ' match these filters' : ' yet' }}.</p>
        @else
            <div class="table-scroll"><table>
                <thead><tr><th>Number</th><th>Customer</th><th>Status</th><th>Plan</th><th>At the carrier</th><th>Billing code</th><th>Paid through</th><th>Attention</th></tr></thead>
                <tbody>
                @foreach ($lines as $l)
                    <tr>
                        <td><a href="{{ route('staff.lines.show', $l) }}"><b>{{ $l->number() }}</b></a><span class="sub code">{{ $l->iccid }}</span>@if ($l->label)<span class="sub">{{ $l->label }}</span>@endif</td>
                        <td>@if ($l->customer)<a href="{{ route('staff.customers.show', $l->customer) }}">{{ $l->customer->name() }}</a><span class="sub code">{{ $l->customer->accountLabel() }}</span>@else – @endif</td>
                        <td><x-status :value="$l->status" /></td>
                        <td>{{ $l->plan->name }}</td>
                        <td><span class="code">{{ $l->carrierPlan?->code ?? '–' }}</span><span class="sub">{{ $l->carrier->name }}</span></td>
                        <td class="code">{{ $l->billingCode?->code ?? '–' }}</td>
                        <td>{{ $l->paid_through ? Fmt::dateTime($l->paid_through) : '–' }}</td>
                        <td class="wrap">{{ $l->attention ?? '' }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
            <x-pager :items="$lines" />
        @endif
    </x-section>
@endsection
