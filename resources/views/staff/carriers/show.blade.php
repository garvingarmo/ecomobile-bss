@extends('layouts.staff')
@section('title', $carrier->name)
@section('content')
    @php($admin = auth()->user()->hasRole('admin'))
    <p class="small"><a href="{{ route('staff.carriers') }}">← Carriers</a></p>
    <h1>{{ $carrier->name }} <span class="badge">{{ $carrier->status }}</span> <span class="badge {{ $carrier->circuit === 'closed' ? 'ok' : 'bad' }}">{{ $carrier->circuit === 'closed' ? 'API reachable' : 'API down' }}</span></h1>
    <p class="lead">{{ strtoupper(implode(', ', $carrier->networks ?? [])) }} · {{ $carrier->kind }} · activated by {{ $carrier->handled_by === 'bss' ? 'the BSS' : 'Telgoo5' }} · <a href="{{ route('staff.carriers.plans', $carrier) }}">Plans and features</a> · <a href="{{ route('staff.carriers.billing-codes', $carrier) }}">Billing codes</a> · <a href="{{ route('staff.queue', ['carrier' => $carrier->code]) }}">Queue</a></p>

    <div class="grid">
        <div class="stat"><div class="n">{{ ($queue['waiting']->n ?? 0) + ($queue['sending']->n ?? 0) }}</div><div class="l">requests waiting{{ isset($queue['waiting']) ? ' · oldest '.\Illuminate\Support\Carbon::parse($queue['waiting']->oldest)->diffForHumans() : '' }}</div></div>
        <div class="stat"><div class="n">{{ $queue['unclear']->n ?? 0 }}</div><div class="l">unclear (staff to check)</div></div>
        <div class="stat"><div class="n">{{ $carrier->failures_in_row }}</div><div class="l">failures in a row (down at {{ $carrier->setting('breaker_failures') }})</div></div>
        <div class="stat"><div class="n" style="font-size:16px">{{ $carrier->last_ok_at?->diffForHumans() ?? 'never' }}</div><div class="l">last answer</div></div>
    </div>

    @if ($admin)
    <div class="card">
        <h2>Status</h2>
        <p class="small muted" style="margin-top:0">Live or sandbox: requests are sent. Any other status: requests are stored and wait (nothing is lost).</p>
        <form method="post" action="{{ route('staff.carriers.status', $carrier) }}" class="actions">
            @csrf
            <select name="status" style="width:auto">@foreach (\App\Models\Carrier::STATUSES as $s)<option value="{{ $s }}" @selected($carrier->status === $s)>{{ $s }}</option>@endforeach</select>
            <input type="text" name="reason" placeholder="Why" required minlength="5" style="flex:1;min-width:200px">
            <button class="btn ghost" type="submit">Change status</button>
        </form>
        @error('reason')<div class="err">{{ $message }}</div>@enderror
    </div>
    @endif

    <div class="card">
        <h2>Environments</h2>
        @foreach ($environments as $e)
            <dl class="kv" style="margin-bottom:12px">
                <dt>{{ $e->name }}{{ $e->name === $carrier->environment ? ' (active)' : '' }}</dt><dd class="mono">{{ $e->base_url ?? '-' }}</dd>
                <dt>Credentials</dt><dd>{{ $e->credential_names }} <span class="muted small">(values only on the server)</span></dd>
                <dt>Our IP registered</dt><dd>{{ $e->ip_registered ? 'yes' : 'no' }} · TLS check {{ $e->verify_tls ? 'on' : 'off' }}</dd>
                @if ($e->notes)<dt>Notes</dt><dd>{{ $e->notes }}</dd>@endif
            </dl>
        @endforeach
    </div>

    <div class="card">
        <h2>Settings</h2>
        <form method="post" action="{{ route('staff.carriers.settings', $carrier) }}" class="stack" style="max-width:none">
            @csrf
            <div class="grid" style="margin:0">
                @foreach ($settingKeys as $k)
                    <div><label for="s-{{ $k }}">{{ str_replace('_', ' ', $k) }}</label>
                        <input id="s-{{ $k }}" type="text" inputmode="numeric" name="{{ $k }}" value="{{ $carrier->setting($k) }}" @disabled(! $admin)></div>
                @endforeach
            </div>
            <div><label for="notes">Notes</label><textarea id="notes" name="notes" rows="3" @disabled(! $admin)>{{ $carrier->notes }}</textarea></div>
            @if ($admin)<div class="actions"><button class="btn ghost" type="submit">Save settings</button></div>@endif
        </form>
    </div>

    <h2>Functions</h2>
    <p class="small muted">What the carrier offers, and what EcoMobile uses. Only switched-on functions accept requests.</p>
    <div class="table-wrap">
        <table>
            <thead><tr><th>Function</th><th>Carrier's call</th><th>Changes</th><th>Async</th><th>Used</th>@if ($admin)<th></th>@endif</tr></thead>
            <tbody>
            @foreach ($labels as $key => [$label, $changes, $method])
                @php($f = $functions[$key] ?? null)
                <tr>
                    <td>{{ $label }}@if (! $method) <span class="badge">not built yet</span>@endif</td>
                    <td class="wrap">{{ $f?->carrier_call ?? '–' }}@if ($f?->notes)<div class="small muted">{{ $f->notes }}</div>@endif</td>
                    <td>{{ $changes ? 'yes' : 'lookup' }}</td>
                    <td>{{ $f?->async ? 'yes' : '' }}</td>
                    <td><span class="badge {{ $f?->enabled ? 'ok' : '' }}">{{ $f?->enabled ? 'on' : 'off' }}</span></td>
                    @if ($admin)
                        <td><form method="post" action="{{ route('staff.carriers.function', [$carrier, $key]) }}">@csrf
                            <input type="hidden" name="enabled" value="{{ $f?->enabled ? 0 : 1 }}">
                            <button class="btn ghost" style="min-height:34px;padding:0 10px" type="submit" @disabled(! $f?->enabled && ! $method)>{{ $f?->enabled ? 'Switch off' : 'Switch on' }}</button></form></td>
                    @endif
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
@endsection
