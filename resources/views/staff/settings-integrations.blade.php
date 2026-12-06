@extends('layouts.staff')
@section('title', 'Settings: Integrations')
@section('content')
    @php
        $I = \App\Integrations\Integrations::class;
    @endphp
    <x-head title="Integrations" lead="Each outside service the BSS uses. Keys and passwords stay in the server's .env (security standard): this page only says whether each is set and gives the command to set it. Plain settings saved here override .env; empty = as in .env. Every change needs a reason.">
        <x-slot:tabs>@include('staff._settings-tabs', ['current' => 'integrations'])</x-slot:tabs>
    </x-head>
    @if ($errors->any())<div class="msg bad">{{ $errors->first() }}</div>@endif

    <x-section flush>
        <div class="table-scroll"><table>
            <thead><tr><th>Integration</th><th>Kind</th><th>Status</th><th>Keys</th></tr></thead>
            <tbody>
            @foreach ($integrations as $key => $i)
                @php
                    [$tone, $label] = $I::status($key);
                    $set = collect($i['secrets'])->filter(fn ($d) => config($d[0]))->count();
                @endphp
                <tr>
                    <td><a href="#{{ $key }}"><b>{{ $i['name'] }}</b></a></td>
                    <td>{{ $i['kind'] }}</td>
                    <td>{!! Fmt::badge($tone, $label) !!}</td>
                    <td>{{ $i['secrets'] ? $set.' of '.count($i['secrets']).' set' : '–' }}</td>
                </tr>
            @endforeach
            </tbody>
        </table></div>
    </x-section>

    @foreach ($integrations as $key => $i)
        @php
            [$tone, $label] = $I::status($key);
            $row = $rows[$key] ?? null;
        @endphp
        <section id="{{ $key }}">
        <x-section :title="$i['name']" :lead="$i['used_for']">
            <x-slot:actions><span style="align-self:center">{!! Fmt::badge($tone, $label) !!}</span>@if (isset($i['carrier']))<a class="btn ghost sm" href="{{ route('staff.carriers.show', $i['carrier']) }}">Carrier page</a>@endif</x-slot:actions>

            @if ($i['secrets'])
                <div class="block-label">Keys (in .env on the server)</div>
                <div class="table-scroll" style="border:1px solid var(--line);border-radius:10px"><table>
                    <thead><tr><th>Key</th><th>Name in .env</th><th>Status</th></tr></thead>
                    <tbody>
                    @foreach ($i['secrets'] as $env => [$path, $label2])
                        @php
                            $v = (string) config($path);
                        @endphp
                        <tr><td>{{ $label2 }}</td><td class="code">{{ $env }}</td><td>{!! $v !== '' ? Fmt::badge('ok', 'Set ('.strlen($v).' characters)') : Fmt::badge('warn', 'Not set') !!}</td></tr>
                    @endforeach
                    </tbody>
                </table></div>
                <details class="edit-block" style="margin-top:10px">
                    <summary class="edit-summary">Set or change a key on the server</summary>
                    <p class="hint">Run the line for the key on the server, paste the key when the cursor waits (nothing is shown) and press Enter. It prints only "… set (N characters)". Never paste keys in chat or on this page.</p>
                    @foreach ($i['secrets'] as $env => [$path, $label2])
                        <div class="block-label" style="margin-top:8px">{{ $label2 }}</div>
                        <pre class="code" style="white-space:pre-wrap;word-break:break-all;background:var(--field);padding:10px 12px;border-radius:8px;margin:4px 0 0">{{ $I::command($env) }}</pre>
                    @endforeach
                </details>
            @endif

            @if ($key === 'api_clients')
                @if ($channels->isEmpty())
                    <p class="empty">No API clients yet.</p>
                @else
                    <div class="table-scroll" style="border:1px solid var(--line);border-radius:10px"><table>
                        <thead><tr><th>Client</th><th>Key ID</th><th>Status</th><th>Last used</th><th></th></tr></thead>
                        <tbody>
                        @foreach ($channels as $c)
                            <tr>
                                <td><b>{{ $c->name }}</b><span class="sub code">{{ $c->code }}</span></td>
                                <td class="code">{{ $c->key_id }}</td>
                                <td>{!! Fmt::badge($c->active ? 'ok' : 'neutral', $c->active ? 'On' : 'Off') !!}</td>
                                <td>{{ $c->last_used_at ? $c->last_used_at->diffForHumans() : 'never' }}</td>
                                <td><form method="post" action="{{ route('staff.integrations.channel', $c) }}" class="inline-form" data-confirm="{{ $c->active ? 'Switch this API client off? Its calls will be refused.' : 'Switch this API client on?' }}">@csrf
                                    <input type="hidden" name="active" value="{{ $c->active ? 0 : 1 }}">
                                    <input type="text" name="reason" placeholder="Reason" maxlength="255" required aria-label="Reason">
                                    <button class="btn ghost sm" type="submit">{{ $c->active ? 'Switch off' : 'Switch on' }}</button></form></td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table></div>
                @endif
                <p class="hint" style="margin-top:10px">A new client or a new key (the secret is shown once, on the server):</p>
                <pre class="code" style="white-space:pre-wrap;word-break:break-all;background:var(--field);padding:10px 12px;border-radius:8px;margin:4px 0 0">cd /home/bssadmin/bss && runuser -u bssadmin -- env HOME=/home/bssadmin /opt/cpanel/ea-php85/root/usr/bin/php artisan channel:create &lt;code&gt; "&lt;name&gt;" [--rotate]</pre>
            @endif

            <form method="post" action="{{ route('staff.integrations.save', $key) }}" style="margin-top:16px">
                @csrf
                @if ($i['plain'])
                    <div class="block-label">Settings</div>
                    <div class="form-grid">
                        @foreach ($i['plain'] as $field => [$path, $label2, $type, $env, $choices, $help])
                            @php
                                $saved = ((array) ($row?->settings ?? []))[$field] ?? null;
                                $envV = $I::envValue($env);
                                $name = "settings[{$field}]";
                                $fromEnv = 'As in .env'.($envV !== null && $envV !== '' ? ': '.($choices[$envV] ?? $envV) : ' (not set)');
                            @endphp
                            <div class="field{{ $type === 'url' ? ' span2' : '' }}">
                                <label>{{ $label2 }}</label>
                                @if ($type === 'choice')
                                    <select name="{{ $name }}"><option value="">{{ $fromEnv }}</option>@foreach ($choices as $cv => $cl)<option value="{{ $cv }}" @selected(old("settings.{$field}", $saved) === $cv)>{{ $cl }}</option>@endforeach</select>
                                @elseif ($type === 'bool')
                                    <select name="{{ $name }}"><option value="">{{ $fromEnv }}</option><option value="1" @selected((string) old("settings.{$field}", $saved) === '1')>On</option><option value="0" @selected((string) old("settings.{$field}", $saved) === '0')>Off</option></select>
                                @else
                                    <input type="text" name="{{ $name }}" value="{{ old("settings.{$field}", $saved) }}" placeholder="{{ $fromEnv }}" @if ($type === 'int') inputmode="numeric" @endif>
                                @endif
                                @if ($help)<div class="hint">{{ $help }}</div>@endif
                                @error("settings.{$field}")<div class="err">{{ $message }}</div>@enderror
                            </div>
                        @endforeach
                    </div>
                @endif
                <div class="block-label" style="margin-top:12px">Information</div>
                <div class="form-grid">
                    @foreach ($I::INFO as $field => [$label2, $type])
                        @php
                            $v = old("info.{$field}", ((array) ($row?->info ?? []))[$field] ?? '');
                        @endphp
                        <div class="field{{ $type === 'textarea' ? ' wide' : '' }}">
                            <label>{{ $label2 }}</label>
                            @if ($type === 'textarea')
                                <textarea name="info[{{ $field }}]" rows="3" maxlength="2000">{{ $v }}</textarea><div class="hint">Never passwords or keys here.</div>
                            @else
                                <input type="{{ $type === 'email' ? 'email' : 'text' }}" name="info[{{ $field }}]" value="{{ $v }}" maxlength="255">
                            @endif
                            @error("info.{$field}")<div class="err">{{ $message }}</div>@enderror
                        </div>
                    @endforeach
                </div>
                <div class="form-foot"><x-reason placeholder="e.g. new support contact from PWG" /><button class="btn" type="submit">Save {{ $i['name'] }}</button></div>
                @if ($row?->updated_by)<p class="hint" style="margin-top:6px">Last saved by {{ \Illuminate\Support\Str::before($row->updated_by, ' <') }}, {{ Fmt::dateTime($row->updated_at) }}.</p>@endif
            </form>
        </x-section>
        </section>
    @endforeach

    <x-section title="History" lead="Every change on this page, with its reason." flush>
        @if ($history->isEmpty())
            <p class="empty">No changes yet.</p>
        @else
            <div class="table-scroll"><table>
                <thead><tr><th>When</th><th>What</th><th>From</th><th>To</th><th>By</th><th>Reason</th></tr></thead>
                <tbody>
                @foreach ($history as $h)
                    <tr><td>{{ Fmt::dateTime($h->created_at) }}</td><td class="code">{{ \Illuminate\Support\Str::after($h->key, 'integration.') }}</td>
                        <td class="wrap">{{ $h->old_value ?? '–' }}</td><td class="wrap">{{ $h->new_value ?? '(as in .env)' }}</td>
                        <td>{{ \Illuminate\Support\Str::before($h->by, ' <') }}</td><td class="wrap">{{ $h->reason }}</td></tr>
                @endforeach
                </tbody>
            </table></div>
        @endif
    </x-section>
@endsection
