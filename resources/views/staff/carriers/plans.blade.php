@extends('layouts.staff')
@section('title', $carrier->name.' plans')
@section('content')
    @php($admin = auth()->user()->hasRole('admin'))
    @php($perLine = \App\Carriers\PlanFormats\PlanFormats::for($carrier)?->costPerLine() ?? false)
    <p class="small"><a href="{{ route('staff.carriers.show', $carrier) }}">← {{ $carrier->name }}</a></p>
    <div class="actions" style="justify-content:space-between;align-items:flex-end;margin-bottom:16px">
        <div><h1>{{ $carrier->name }}: plans</h1><p class="lead" style="margin:0">The carrier's own plans and wholesale costs. New plans start unconfirmed.</p></div>
        @if ($admin)<a class="btn" href="{{ route('staff.carriers.plans.new', $carrier) }}">Add a plan</a>@endif
    </div>
    <div class="table-wrap" style="margin-bottom:22px">
        <table>
            <thead><tr><th>Code</th><th>Name</th><th>Status</th><th>Data</th><th>Talk / text</th><th>Days</th><th>eSIM</th><th>{{ $perLine ? 'Billing code' : 'Cost / month' }}</th></tr></thead>
            <tbody>
            @forelse ($plans as $p)
                @php($cost = $p->costOn())
                <tr>
                    <td class="mono">@if ($admin)<a href="{{ route('staff.carriers.plans.edit', [$carrier, $p]) }}">{{ $p->code }}</a>@else{{ $p->code }}@endif</td>
                    <td>{{ $p->name }}</td>
                    <td><span class="badge {{ $p->status === 'live' ? 'ok' : ($p->status === 'retired' ? 'bad' : 'warning') }}">{{ $p->status }}</span></td>
                    <td>{{ $p->unlimited_data ? 'unlimited' : ($p->data_mb !== null ? number_format($p->data_mb).' MB' : '-') }}@if ($p->high_speed_mb) <span class="muted small">({{ number_format($p->high_speed_mb) }} MB fast)</span>@endif</td>
                    <td>{{ $p->unlimited_talk ? '∞' : ($p->talk_minutes ?? '-') }} / {{ $p->unlimited_text ? '∞' : ($p->texts ?? '-') }}</td>
                    <td>{{ $p->validity_days ?? '-' }}</td>
                    <td>{{ $p->esim_allowed ? 'yes' : 'no' }}</td>
                    <td>
                        @if ($perLine)
                            @php($bm = $p->billingCode?->costOn())
                            <a class="small mono" href="{{ route('staff.carriers.billing-codes', $carrier) }}">{{ $p->billingCode?->code ?? 'no code' }}</a>{{ $bm !== null ? ' $'.number_format($bm / 100, 2) : '' }}
                        @else
                            {{ $cost !== null ? '$'.number_format($cost / 100, 2) : '–' }}
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="8" class="muted">No plans yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>

    <h2>Features (SOC codes)</h2>
    <div class="table-wrap" style="margin-bottom:14px">
        <table>
            <thead><tr><th>Code</th><th>Name</th><th>Kind</th><th>Default at activation</th><th>Needs</th><th>Rule</th><th>Cost</th><th>Status</th></tr></thead>
            <tbody>
            @forelse ($features as $f)
                <tr><td class="mono">{{ $f->code }}</td><td>{{ $f->name }}</td><td>{{ str_replace('_', ' ', $f->kind) }}</td><td>{{ $f->default_on ? 'on' : 'off' }}</td>
                    <td>{{ $f->needs ? 'E911 address' : '' }}</td><td class="small">{{ $f->order_rule }}</td>
                    <td>{{ $f->monthly_cents !== null ? '$'.number_format($f->monthly_cents / 100, 2) : '' }}</td><td>{{ $f->status }}</td></tr>
            @empty
                <tr><td colspan="8" class="muted">No features yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    @if ($admin)
        <div class="card">
            <h2>Add or update a feature</h2>
            <p class="small muted" style="margin-top:0">An existing code is updated.</p>
            <form method="post" action="{{ route('staff.carriers.features.create', $carrier) }}" class="stack" style="max-width:none">
                @csrf
                <div class="grid" style="margin:0">
                    <div><label>Code</label><input type="text" name="code" required maxlength="60"></div>
                    <div><label>Name</label><input type="text" name="name" required maxlength="150"></div>
                    <div><label>Kind</label><select name="kind">@foreach (\App\Models\CarrierFeature::KINDS as $k)<option value="{{ $k }}">{{ str_replace('_', ' ', $k) }}</option>@endforeach</select></div>
                    <div><label>Cost / month ($)</label><input type="text" name="monthly" inputmode="decimal"></div>
                </div>
                <div><label>Rule</label><input type="text" name="order_rule" maxlength="255" placeholder="e.g. to change the address: off, then on"></div>
                <div class="actions">
                    <label style="font-weight:400"><input type="checkbox" name="default_on" value="1"> On at activation</label>
                    <label style="font-weight:400"><input type="checkbox" name="needs_e911" value="1"> Needs an E911 address</label>
                    <input type="hidden" name="status" value="live">
                    <button class="btn ghost" type="submit">Save feature</button>
                </div>
                @if ($errors->any())<div class="err">{{ $errors->first() }}</div>@endif
            </form>
        </div>
    @endif
@endsection
