@extends('layouts.staff')
@section('title', 'Plans')
@section('content')
    <x-head title="Plans" lead="The plans EcoMobile sells. The dealer portal and the customer sites read them from here.">
        <x-slot:tabs>@include('staff.plans._tabs')</x-slot:tabs>
        <x-slot:actions>@if (auth()->user()->hasRole('admin'))<a class="btn" href="{{ route('staff.plans.new') }}">New plan</a>@endif</x-slot:actions>
    </x-head>

    <x-section>
        <form method="get" action="{{ route('staff.plans') }}" class="filters">
            <select name="status">@foreach (['all' => 'All statuses', 'active' => 'Active', 'draft' => 'Draft', 'hidden' => 'Hidden', 'retired' => 'Retired'] as $k => $l)<option value="{{ $k }}" @selected($f['status'] === $k)>{{ $l }}</option>@endforeach</select>
            <select name="group"><option value="">All groups</option>@foreach (\App\Models\Plan::GROUPS as $k => $l)<option value="{{ $k }}" @selected(($f['group'] ?? '') === $k)>{{ $l }}</option>@endforeach</select>
            <input type="search" name="q" value="{{ $f['q'] ?? '' }}" placeholder="Code or name">
            <button class="btn ghost" type="submit">Show</button>
        </form>
    </x-section>

    <x-section flush>
        @if ($plans->isEmpty())
            <p class="empty">No plans yet.</p>
        @else
            <div class="table-scroll"><table>
                <thead><tr><th>Plan</th><th>Code</th><th>Status</th><th class="num">Price</th><th>Allowance</th><th>Group</th><th>Networks</th><th>States</th></tr></thead>
                <tbody>
                @foreach ($plans as $p)
                    @php($price = $pricing->current($p))
                    <tr>
                        <td><a href="{{ route('staff.plans.show', $p) }}"><b>{{ $p->name }}</b></a><span class="sub">{{ $p->internal_name }}</span></td>
                        <td class="code">{{ $p->code }}</td>
                        <td><x-status :value="$p->status" /></td>
                        <td class="num">{{ $price ? Fmt::money($price['price']) : '–' }}<span class="sub">per {{ $p->cycle_type === 'month' ? 'month' : $p->cycle_days.' days' }}</span></td>
                        <td class="wrap">{{ Fmt::allowance($p) }}</td>
                        <td>{{ \App\Models\Plan::GROUPS[$p->group] ?? $p->group }}</td>
                        <td>{{ implode(', ', array_map(fn ($n) => \App\Models\Plan::NETWORKS[$n] ?? $n, $p->networks ?? [])) }}</td>
                        <td>{{ $p->states === null ? 'All' : count($p->states) }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
        @endif
    </x-section>
@endsection
