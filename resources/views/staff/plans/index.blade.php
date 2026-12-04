@extends('layouts.staff')
@section('title', 'Plans')
@section('content')
    @include('staff.plans._tabs')
    <div class="actions" style="justify-content:space-between;align-items:flex-end;margin-bottom:16px">
        <div><h1>Plans</h1><p class="lead" style="margin:0">The plans EcoMobile sells. The dealer portal and the customer sites read them from here.</p></div>
        @if (auth()->user()->hasRole('admin'))<a class="btn" href="{{ route('staff.plans.new') }}">New plan</a>@endif
    </div>
    <div class="card">
        <form method="get" action="{{ route('staff.plans') }}" class="actions">
            <select name="status" style="width:auto">@foreach (['all' => 'All statuses', 'active' => 'Active', 'draft' => 'Draft', 'hidden' => 'Hidden', 'retired' => 'Retired'] as $k => $l)<option value="{{ $k }}" @selected($f['status'] === $k)>{{ $l }}</option>@endforeach</select>
            <select name="group" style="width:auto"><option value="">All groups</option>@foreach (\App\Models\Plan::GROUPS as $k => $l)<option value="{{ $k }}" @selected(($f['group'] ?? '') === $k)>{{ $l }}</option>@endforeach</select>
            <input type="search" name="q" value="{{ $f['q'] ?? '' }}" placeholder="Code or name" style="flex:1;min-width:180px">
            <button class="btn ghost" type="submit">Show</button>
        </form>
    </div>
    <div class="table-wrap">
        <table>
            <thead><tr><th>Plan</th><th>Code</th><th>Status</th><th>Type</th><th>Group</th><th>Price</th><th>Data</th><th>Networks</th><th>States</th></tr></thead>
            <tbody>
            @forelse ($plans as $p)
                @php($price = $pricing->current($p))
                <tr>
                    <td><a href="{{ route('staff.plans.show', $p) }}"><b>{{ $p->name }}</b></a><div class="small muted">{{ $p->internal_name }}</div></td>
                    <td class="mono">{{ $p->code }}</td>
                    <td><span class="badge {{ ['active' => 'ok', 'retired' => 'bad', 'draft' => 'warning'][$p->status] ?? '' }}">{{ $p->status }}</span></td>
                    <td>{{ \App\Models\Plan::PLAN_TYPES[$p->plan_type] ?? $p->plan_type }}</td>
                    <td>{{ \App\Models\Plan::GROUPS[$p->group] ?? $p->group }}</td>
                    <td>{{ $price ? '$'.number_format($price['price'] / 100, 2) : '–' }}<div class="small muted">per {{ $p->cycle_type === 'month' ? 'month' : $p->cycle_days.' days' }}</div></td>
                    <td>{{ $p->unlimited_data ? 'Unlimited' : ($p->data_mb ? number_format($p->data_mb / 1024, 1).' GB' : 'None') }}</td>
                    <td>{{ strtoupper(implode(', ', $p->networks ?? [])) }}</td>
                    <td>{{ $p->states === null ? 'All' : count($p->states) }}</td>
                </tr>
            @empty
                <tr><td colspan="9" class="muted">No plans yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
@endsection
