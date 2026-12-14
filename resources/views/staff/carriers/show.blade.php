@extends('layouts.staff')
@section('title', $carrier->name)
@section('content')
    @php
        $admin = auth()->user()->hasRole('admin');
        $F = \App\Carriers\Functions::class;
        $contacts = $carrier->contacts ?? [];
        $builtCount = count($F::BUILT[$carrier->code] ?? []);
        $onCount = $functions->where('enabled', true)->count();
    @endphp
    <x-head :title="$carrier->name" :status="$carrier->status" :back="route('staff.carriers')" back-label="Carriers">
        <x-slot:tabs>@include('staff.carriers._tabs')</x-slot:tabs>
        <x-slot:meta>
            <span>Network <b>{{ strtoupper(implode(', ', $carrier->networks ?? [])) }}</b></span>
            <span>Kind <b>{{ strtoupper($carrier->kind) }}</b></span>
            <span>Activated by <b>{{ $carrier->handled_by === 'bss' ? 'the BSS' : 'Telgoo5' }}</b></span>
            <span>API {!! Fmt::badge($carrier->circuit === 'closed' ? 'reachable' : 'down') !!}</span>
        </x-slot:meta>
        <x-slot:actions>
            <a class="btn ghost" href="{{ route('staff.sims.lookup') }}">SIM lookup</a>
            <a class="btn ghost" href="{{ route('staff.queue', ['carrier' => $carrier->code]) }}">Queue</a>
        </x-slot:actions>
    </x-head>
    @if ($errors->any())<div class="msg bad" data-flash>{{ $errors->first() }}</div>@endif

    <div class="stats">
        <div class="stat"><div class="n">{{ ($queue['waiting']->n ?? 0) + ($queue['sending']->n ?? 0) }}</div><div class="l">requests waiting{{ isset($queue['waiting']) ? ' · oldest '.\Illuminate\Support\Carbon::parse($queue['waiting']->oldest)->diffForHumans() : '' }}</div></div>
        <div class="stat"><div class="n">{{ $queue['unclear']->n ?? 0 }}</div><div class="l">unclear (staff to check)</div></div>
        <div class="stat"><div class="n">{{ $onCount }} / {{ $builtCount }}</div><div class="l">functions on / built (of {{ count($F::ALL) }})</div></div>
        <div class="stat"><div class="n text">{{ $carrier->last_ok_at?->diffForHumans() ?? 'Never' }}</div><div class="l">last answer · {{ $carrier->failures_in_row }} failures in a row (down at {{ $carrier->setting('breaker_failures') }})</div></div>
    </div>

    <x-section title="Contacts" :lead="'Who to call at '.$carrier->name.'. Staff only.'">
        @if ($contacts)
            <div class="table-scroll" style="border:1px solid var(--line);border-radius:10px"><table>
                <thead><tr><th>Role</th><th>Name</th><th>Email</th><th>Phone</th><th>Notes</th></tr></thead>
                <tbody>@foreach ($contacts as $c)<tr><td>{{ $c['role'] ?? '–' }}</td><td>{{ $c['name'] ?? '–' }}</td><td>@if (! empty($c['email']))<a href="mailto:{{ $c['email'] }}">{{ $c['email'] }}</a>@else – @endif</td><td>{{ $c['phone'] ?? '–' }}</td><td class="wrap">{{ $c['notes'] ?? '' }}</td></tr>@endforeach</tbody>
            </table></div>
        @else
            <p class="empty" style="margin:0">No contacts yet.</p>
        @endif
        @if ($admin)
            <details style="margin-top:14px">
                <summary class="small" style="cursor:pointer;font-weight:600;color:var(--action)">Edit contacts</summary>
                <form method="post" action="{{ route('staff.carriers.contacts', $carrier) }}" style="margin-top:12px">
                    @csrf
                    @foreach (array_merge($contacts, array_fill(0, 2, [])) as $i => $c)
                        <div class="form-grid" style="margin-bottom:10px">
                            <div class="field"><label>Role</label><input type="text" name="contacts[{{ $i }}][role]" value="{{ $c['role'] ?? '' }}" placeholder="e.g. Support, Escalation, Account manager"></div>
                            <div class="field"><label>Name</label><input type="text" name="contacts[{{ $i }}][name]" value="{{ $c['name'] ?? '' }}"></div>
                            <div class="field"><label>Email</label><input type="text" name="contacts[{{ $i }}][email]" value="{{ $c['email'] ?? '' }}"></div>
                            <div class="field"><label>Phone</label><input type="text" name="contacts[{{ $i }}][phone]" value="{{ $c['phone'] ?? '' }}"></div>
                            <div class="field"><label>Notes</label><input type="text" name="contacts[{{ $i }}][notes]" value="{{ $c['notes'] ?? '' }}"></div>
                        </div>
                    @endforeach
                    <div class="form-foot"><span class="hint">Leave a row empty to remove it.</span><button class="btn" type="submit">Save contacts</button></div>
                </form>
            </details>
        @endif
    </x-section>

    @php
        $builtKeys = collect($F::AREAS)->map(fn ($keys) => array_values(array_filter($keys, fn ($k) => $F::built($carrier->code, $k) !== null)))->filter();
        $notBuilt = collect($F::AREAS)->map(fn ($keys) => array_values(array_filter($keys, fn ($k) => $F::built($carrier->code, $k) === null)))->filter();
    @endphp
    <x-section title="Functions" :lead="'What EcoMobile can use at '.$carrier->name.'. Only functions that are on accept requests. Not tested = built, waiting for its first test with the carrier.'" flush>
        @if ($builtKeys->isEmpty())
            <p class="empty">Nothing built for {{ $carrier->name }} yet.</p>
        @else
            <div class="table-scroll"><table class="fn-table">
                <colgroup><col class="c-fn"><col class="c-call"><col class="c-state"><col class="c-last">@if ($admin)<col class="c-act">@endif</colgroup>
                <thead><tr><th>Function</th><th>{{ $carrier->name }} call</th><th>State</th><th>Last call</th>@if ($admin)<th></th>@endif</tr></thead>
                @foreach ($builtKeys as $area => $keys)
                    <tbody>
                    <tr class="group-row"><th colspan="{{ $admin ? 5 : 4 }}">{{ $area }}</th></tr>
                    @foreach ($keys as $key)
                        @php
                            $f = $functions[$key] ?? null;
                            $built = $F::built($carrier->code, $key);
                            $last = $lastCalls[$key] ?? null;
                            $on = (bool) $f?->enabled;
                        @endphp
                        <tr>
                            <td class="wrap"><b>{{ $F::label($key) }}</b><span class="sub">{{ $F::USED_FOR[$key] }}</span></td>
                            <td class="wrap"><span class="code">{{ $F::sends($carrier->code, $key) ?? ($f?->carrier_call ?: '–') }}</span>@if ($f?->notes)<span class="sub">{{ $f->notes }}</span>@endif</td>
                            <td>{!! Fmt::badge($on ? 'ok' : 'neutral', $on ? 'On' : 'Off') !!}<span class="sub">{{ $built === 'live' ? 'live' : 'not tested' }}</span></td>
                            <td>@if ($last)<a href="{{ route('staff.calls.show', $last) }}">{!! Fmt::badge($last->outcome) !!}</a><span class="sub">{{ $last->created_at->diffForHumans() }}</span>@else<span class="muted">none yet</span>@endif</td>
                            @if ($admin)
                                <td class="act"><form method="post" action="{{ route('staff.carriers.function', [$carrier, $key]) }}">@csrf
                                    <input type="hidden" name="enabled" value="{{ $on ? 0 : 1 }}">
                                    <button class="btn {{ $on ? 'ghost' : '' }} sm" type="submit">{{ $on ? 'Switch off' : 'Switch on' }}</button></form></td>
                            @endif
                        </tr>
                    @endforeach
                    </tbody>
                @endforeach
            </table></div>
        @endif
        @if ($notBuilt->isNotEmpty())
            <details class="fold">
                <summary>Not built yet ({{ $notBuilt->flatten()->count() }})</summary>
                <div class="table-scroll"><table class="fn-table">
                    <colgroup><col class="c-fn"><col class="c-call"><col></colgroup>
                    @foreach ($notBuilt as $area => $keys)
                        <tbody>
                        <tr class="group-row"><th colspan="3">{{ $area }}</th></tr>
                        @foreach ($keys as $key)
                            @php
                                $f = $functions[$key] ?? null;
                            @endphp
                            <tr>
                                <td class="wrap"><b>{{ $F::label($key) }}</b></td>
                                <td class="wrap"><span class="code">{{ $f?->carrier_call ?: ($f?->offered === false ? 'not offered' : '–') }}</span></td>
                                <td class="wrap muted">{{ $F::USED_FOR[$key] }}</td>
                            </tr>
                        @endforeach
                        </tbody>
                    @endforeach
                </table></div>
            </details>
        @endif
    </x-section>

    <x-section title="Recent calls" flush>
        <x-slot:actions><a class="btn ghost sm" href="{{ route('staff.calls', ['supplier' => $carrier->code]) }}">All calls</a></x-slot:actions>
        @if ($recentCalls->isEmpty())
            <p class="empty">No calls yet.</p>
        @else
            <div class="table-scroll"><table>
                <thead><tr><th>When</th><th>Operation</th><th>Result</th><th>Error</th><th class="num">ms</th></tr></thead>
                <tbody>@foreach ($recentCalls as $c)<tr><td><a href="{{ route('staff.calls.show', $c) }}">{{ Fmt::dateTime($c->created_at) }}</a></td><td>{{ $c->operation }}</td><td><x-status :value="$c->outcome" /></td><td class="wrap">{{ $c->error_code ? $c->error_code.': '.\Illuminate\Support\Str::limit($c->error_message, 80) : '–' }}</td><td class="num">{{ number_format($c->duration_ms) }}</td></tr>@endforeach</tbody>
            </table></div>
        @endif
    </x-section>

    @if ($admin)
        <x-section title="Status" lead="Live or sandbox: requests are sent. Any other status: requests are stored and wait (nothing is lost).">
            <form method="post" action="{{ route('staff.carriers.status', $carrier) }}">
                @csrf
                <div class="form-grid"><div class="field"><label>Status</label><select name="status">@foreach (\App\Models\Carrier::STATUSES as $s)<option value="{{ $s }}" @selected($carrier->status === $s)>{{ ucfirst($s) }}</option>@endforeach</select></div></div>
                <div class="form-foot"><x-reason /><button class="btn" type="submit">Change status</button></div>
            </form>
        </x-section>
        <x-section title="New lines created by" lead="Telgoo5: new lines are created through Telgoo5 as the dealer portal does today (needs the bridge and New activations through Telgoo5 on, Integrations > Telgoo5). The BSS: created directly at this carrier.">
            <form method="post" action="{{ route('staff.carriers.handled-by', $carrier) }}" data-confirm="Change who creates this carrier's new lines?">
                @csrf
                <div class="form-grid"><div class="field"><label>Created by</label><select name="handled_by"><option value="telgoo5" @selected($carrier->handled_by !== 'bss')>Telgoo5</option><option value="bss" @selected($carrier->handled_by === 'bss')>The BSS (direct)</option></select>
                    <div class="hint">Now: {{ $carrier->handled_by === 'bss' ? 'the BSS' : 'Telgoo5' }}{{ $carrier->handled_by !== 'bss' && ! app(\App\Telgoo5\Activation::class)->routes($carrier) ? ' (not in use yet: the Telgoo5 switches are off, or this carrier has no Telgoo5 code)' : '' }}.</div></div></div>
                <div class="form-foot"><x-reason /><button class="btn" type="submit">Save</button></div>
            </form>
        </x-section>
    @endif

    <x-section title="Connection">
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
                    @php
                        [$label, $unit] = \App\Models\Carrier::SETTING_LABELS[$k] ?? [ucfirst(Fmt::label($k)), ''];
                    @endphp
                    <div class="field"><label for="s-{{ $k }}">{{ $label }}</label><input id="s-{{ $k }}" type="text" inputmode="{{ in_array($k, \App\Models\Carrier::TEXT_SETTINGS, true) ? 'text' : 'numeric' }}" name="{{ $k }}" value="{{ $carrier->setting($k) }}" @disabled(! $admin)>@if ($unit)<div class="hint">{{ $unit }}</div>@endif</div>
                @endforeach
                <div class="field wide"><label for="notes">Notes</label><textarea id="notes" name="notes" rows="3" @disabled(! $admin)>{{ $carrier->notes }}</textarea></div>
            </div>
            @if ($admin)<div class="form-foot"><button class="btn" type="submit">Save settings</button></div>@endif
        </form>
    </x-section>
@endsection
