@extends('layouts.staff')
@section('title', $kind === 'addon' ? 'Top-ups' : 'Plans')
@section('content')
    @php($admin = auth()->user()->hasRole('admin'))
    @php($word = $kind === 'addon' ? 'top-ups' : 'plans')
    <x-head :title="$kind === 'addon' ? 'Top-ups' : 'Plans'" :lead="$kind === 'addon' ? 'Top-ups bought on top of a line\'s plan (data, international calling, third-party services); they never start a line. Each can be sold, given free, or bundled in plans. The dealer portal and the customer sites read them from here.' : 'The plans EcoMobile sells. The dealer portal and the customer sites read them from here.'">
        <x-slot:tabs>@include('staff.plans._tabs')</x-slot:tabs>
        <x-slot:actions>@if ($admin)<a class="btn" href="{{ route('staff.plans.new', $kind === 'addon' ? ['kind' => 'addon'] : []) }}">{{ $kind === 'addon' ? 'New top-up' : 'New plan' }}</a>@endif</x-slot:actions>
    </x-head>
    @error('codes')<div class="msg warn">{{ $message }}</div>@enderror

    <x-section>
        <form method="get" action="{{ route($kind === 'addon' ? 'staff.topups' : 'staff.plans') }}" class="filters">
            <select name="status">@foreach (['all' => 'All statuses', 'active' => 'Active', 'draft' => 'Draft', 'hidden' => 'Hidden', 'retired' => 'Retired'] as $k => $l)<option value="{{ $k }}" @selected($f['status'] === $k)>{{ $l }}</option>@endforeach</select>
            <select name="carrier"><option value="">All carriers</option>@foreach ($carriers as $c)<option value="{{ $c->code }}" @selected(($f['carrier'] ?? '') === $c->code)>{{ $c->name }}</option>@endforeach</select>
            <select name="network"><option value="">All networks</option>@foreach (\App\Models\Plan::NETWORKS as $k => $l)<option value="{{ $k }}" @selected(($f['network'] ?? '') === $k)>{{ $l }}</option>@endforeach</select>
            <select name="channel"><option value="">Sold anywhere</option>@foreach (\App\Models\Plan::CHANNELS as $k => $l)<option value="{{ $k }}" @selected(($f['channel'] ?? '') === $k)>{{ $l }}</option>@endforeach</select>
            @if ($kind === 'addon')<select name="type"><option value="">All types</option>@foreach (\App\Models\Plan::ADDON_TYPES as $k => $l)<option value="{{ $k }}" @selected(($f['type'] ?? '') === $k)>{{ $l }}</option>@endforeach</select>@endif
            <select name="group"><option value="">All groups</option>@foreach (\App\Models\Plan::GROUPS as $k => $l)<option value="{{ $k }}" @selected(($f['group'] ?? '') === $k)>{{ $l }}</option>@endforeach</select>
            <input type="search" name="q" value="{{ $f['q'] ?? '' }}" placeholder="Code or name">
            <button class="btn ghost" type="submit">Show</button>
        </form>
    </x-section>

    <form method="get" action="{{ route('staff.plans.compare') }}">
        <x-section flush>
            <x-slot:actions>
                @if ($rows->count() > 1)<button class="btn ghost sm" type="submit">Compare ticked {{ $word }}</button>@endif
                @if ($admin && $rows->isNotEmpty())<button class="btn ghost sm" type="submit" formaction="{{ route('staff.plans.grid') }}" name="kind" value="{{ $kind }}">Bulk edit selected</button>
                    <a class="btn ghost sm" href="{{ route('staff.plans.grid', array_filter(['kind' => $kind, 'status' => $f['status'] !== 'all' ? $f['status'] : null, 'network' => $f['network'] ?? null, 'q' => $f['q'] ?? null])) }}">Edit all as a grid</a>@endif
                <a class="btn ghost sm" href="{{ route('staff.plans.telgoo5', ['kind' => $kind]) }}">Sync with Telgoo5</a>
            </x-slot:actions>
            @if ($rows->isEmpty())
                <p class="empty">No {{ $word }}{{ array_filter(\Illuminate\Support\Arr::except($f, 'status')) || $f['status'] !== 'all' ? ' match these filters' : ' yet' }}.</p>
            @else
                <div class="table-scroll"><table>
                    <thead><tr><th><input type="checkbox" data-tick-all="codes[]" aria-label="Tick all" title="Tick all"></th><th>{{ $kind === 'addon' ? 'Top-up' : 'Plan' }}</th><th>Status</th><th class="num">Price</th><th>Allowance</th><th>Carrier</th><th class="num">Wholesale</th><th class="num">Margin</th><th>Checks</th></tr></thead>
                    <tbody>
                    @foreach ($rows as $r)
                        @php($p = $r['plan'])
                        <tr>
                            <td><input type="checkbox" name="codes[]" value="{{ $p->code }}" aria-label="Compare {{ $p->name }}"></td>
                            <td><a href="{{ route('staff.plans.show', $p) }}"><b>{{ $p->name }}</b></a>@if ($p->kind === 'addon') {!! Fmt::badge('neutral', (\App\Models\Plan::ADDON_TYPES[$p->addon_type ?? 'data'] ?? strtoupper((string) $p->addon_type)).($p->ild_kind ? ' · '.(\App\Models\Plan::ILD_KINDS[$p->ild_kind] ?? $p->ild_kind) : '')) !!}@endif<span class="sub"><span class="code">{{ $p->code }}</span> · {{ $p->internal_name }}@if ($p->t5_plan_code) · Telgoo5 <span class="code">{{ $p->t5_plan_code }}</span>@endif</span></td>
                            <td><x-status :value="$p->status" /></td>
                            <td class="num">{{ $r['price'] ? Fmt::money($r['price']['price']) : '–' }}<span class="sub">per {{ $p->cycle_type === 'month' ? 'month' : $p->cycle_days.' days' }}</span></td>
                            <td class="wrap">{{ Fmt::allowance($p) }}</td>
                            <td>@forelse ($r['mappings'] as $m){{ $m->carrier->name }} <span class="code">{{ $m->carrierPlan->code }}</span>@if ($m->carrierPlan->billingCode)<span class="sub code">{{ $m->carrierPlan->billingCode->code }}</span>@endif @if (! $loop->last)<br>@endif @empty{{ collect($p->networks ?? [])->map(fn ($n) => \App\Models\Plan::NETWORKS[$n] ?? strtoupper((string) $n))->implode(', ') ?: '–' }}@if ($p->kind === 'plan')<span class="sub">no carrier plan linked</span>@endif @endforelse</td>
                            <td class="num">{{ Fmt::money($r['wholesale']) }}</td>
                            <td class="num">{{ Fmt::money($r['margin']) }}</td>
                            <td>
                                @if ($r['problems'])<x-status value="bad" :label="count($r['problems']).' to fix'" />@endif
                                @if ($r['warnings'])<x-status value="warn" :label="count($r['warnings']).' to check'" />@endif
                                @if (! $r['problems'] && ! $r['warnings'])<x-status value="ok" label="OK" />@endif
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table></div>
            @endif
        </x-section>
    </form>
    <p class="hint">Wholesale: the billing code's monthly rate for a line on the plan (or the carrier plan's cost). Margin: price minus wholesale, before tax and fees.</p>
@endsection
