@extends('layouts.staff')
@section('title', $carrier->name)
@section('content')
    @php($admin = auth()->user()->hasRole('admin'))
    <x-head :title="$carrier->name" :status="$carrier->status" :back="route('staff.carriers')" back-label="Carriers">
        <x-slot:tabs>@include('staff.carriers._tabs')</x-slot:tabs>
        <x-slot:meta>
            <span>Network <b>{{ strtoupper(implode(', ', $carrier->networks ?? [])) }}</b></span>
            <span>Kind <b>{{ strtoupper($carrier->kind) }}</b></span>
            <span>Activated by <b>{{ $carrier->handled_by === 'bss' ? 'the BSS' : 'Telgoo5' }}</b></span>
            <span>API {!! Fmt::badge($carrier->circuit === 'closed' ? 'reachable' : 'down') !!}</span>
        </x-slot:meta>
        <x-slot:actions><a class="btn ghost" href="{{ route('staff.queue', ['carrier' => $carrier->code]) }}">Queue</a></x-slot:actions>
    </x-head>

    <div class="stats">
        <div class="stat"><div class="n">{{ ($queue['waiting']->n ?? 0) + ($queue['sending']->n ?? 0) }}</div><div class="l">requests waiting{{ isset($queue['waiting']) ? ' · oldest '.\Illuminate\Support\Carbon::parse($queue['waiting']->oldest)->diffForHumans() : '' }}</div></div>
        <div class="stat"><div class="n">{{ $queue['unclear']->n ?? 0 }}</div><div class="l">unclear (staff to check)</div></div>
        <div class="stat"><div class="n">{{ $carrier->failures_in_row }}</div><div class="l">failures in a row (down at {{ $carrier->setting('breaker_failures') }})</div></div>
        <div class="stat"><div class="n text">{{ $carrier->last_ok_at?->diffForHumans() ?? 'Never' }}</div><div class="l">last answer</div></div>
    </div>

    @if ($admin)
        <x-section title="Status" lead="Live or sandbox: requests are sent. Any other status: requests are stored and wait (nothing is lost).">
            <form method="post" action="{{ route('staff.carriers.status', $carrier) }}">
                @csrf
                <div class="form-grid"><div class="field"><label>Status</label><select name="status">@foreach (\App\Models\Carrier::STATUSES as $s)<option value="{{ $s }}" @selected($carrier->status === $s)>{{ ucfirst($s) }}</option>@endforeach</select></div></div>
                <div class="form-foot"><x-reason /><button class="btn" type="submit">Change status</button></div>
            </form>
        </x-section>
    @endif

    <x-section title="Environments">
        @foreach ($environments as $e)
            <h3 class="sub-title">{{ ucfirst($e->name) }} @if ($e->name === $carrier->environment)<x-status value="active" />@endif</h3>
            <x-facts :items="array_filter([
                'Address' => $e->base_url ?? '–',
                'Credentials' => $e->credential_names.' (values only on the server)',
                'Our IP registered' => ($e->ip_registered ? 'Yes' : 'No').' · TLS check '.($e->verify_tls ? 'on' : 'off'),
                'Notes' => $e->notes,
            ], fn ($v) => $v !== null)" style="margin-bottom:14px" />
        @endforeach
    </x-section>

    <x-section title="Settings">
        <form method="post" action="{{ route('staff.carriers.settings', $carrier) }}">
            @csrf
            <div class="form-grid">
                @foreach ($settingKeys as $k)
                    @php([$label, $unit] = \App\Models\Carrier::SETTING_LABELS[$k] ?? [ucfirst(Fmt::label($k)), ''])
                    <div class="field"><label for="s-{{ $k }}">{{ $label }}</label><input id="s-{{ $k }}" type="text" inputmode="numeric" name="{{ $k }}" value="{{ $carrier->setting($k) }}" @disabled(! $admin)>@if ($unit)<div class="hint">{{ $unit }}</div>@endif</div>
                @endforeach
                <div class="field wide"><label for="notes">Notes</label><textarea id="notes" name="notes" rows="3" @disabled(! $admin)>{{ $carrier->notes }}</textarea></div>
            </div>
            @if ($admin)<div class="form-foot"><button class="btn" type="submit">Save settings</button></div>@endif
        </form>
    </x-section>

    <x-section title="Functions" lead="What the carrier offers, and what EcoMobile uses. Only switched-on functions accept requests." flush>
        <div class="table-scroll"><table>
            <thead><tr><th>Function</th><th>Carrier's call</th><th>Kind</th><th>Answer</th><th>Status</th>@if ($admin)<th></th>@endif</tr></thead>
            <tbody>
            @foreach ($labels as $key => [$label, $changes, $method])
                @php($f = $functions[$key] ?? null)
                <tr>
                    <td>{{ $label }}@if (! $method)<span class="sub">not built yet</span>@endif</td>
                    <td class="wrap">{{ $f?->carrier_call ?? '–' }}@if ($f?->notes)<span class="sub">{{ $f->notes }}</span>@endif</td>
                    <td>{{ $changes ? 'Change' : 'Lookup' }}</td>
                    <td>{{ $f?->async ? 'Later' : 'At once' }}</td>
                    <td><x-status :value="$f?->enabled ? 'on' : 'off'" /></td>
                    @if ($admin)
                        <td><form method="post" action="{{ route('staff.carriers.function', [$carrier, $key]) }}" class="inline-form">@csrf
                            <input type="hidden" name="enabled" value="{{ $f?->enabled ? 0 : 1 }}">
                            <button class="btn ghost sm" type="submit" @disabled(! $f?->enabled && ! $method)>{{ $f?->enabled ? 'Switch off' : 'Switch on' }}</button></form></td>
                    @endif
                </tr>
            @endforeach
            </tbody>
        </table></div>
    </x-section>
@endsection
