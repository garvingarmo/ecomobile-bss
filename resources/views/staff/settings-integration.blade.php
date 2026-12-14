@extends('layouts.staff')
@section('title', 'Integration: '.$i['name'])
@section('content')
    @php
        $I = \App\Integrations\Integrations::class;
        [$tone, $label] = $I::status($key);
        $meta = (array) ($row?->secrets_meta ?? []);
    @endphp
    <x-head :title="$i['name']" :lead="$i['used_for']" :back="route('staff.integrations')" back-label="Integrations">
        <x-slot:meta>{{ $i['kind'] }} · {!! Fmt::badge($tone, $label) !!}</x-slot:meta>
        <x-slot:actions>@isset($i['carrier'])<a class="btn ghost" href="{{ route('staff.carriers.show', $i['carrier']) }}">Carrier page</a>@endisset</x-slot:actions>
    </x-head>
    @if ($errors->any())<div class="msg bad" data-flash>{{ $errors->first() }}</div>@endif

    @if (\App\Integrations\IntegrationTester::testable($key))
        @php
            $last = \App\Integrations\IntegrationTester::last($key);
            $inBrowser = in_array($key, \App\Integrations\IntegrationTester::IN_BROWSER, true);
        @endphp
        <x-section title="Test" lead="{{ $inBrowser ? 'Runs an address search from this page, as the customer form does.' : 'A read-only check: a lookup or a key check. Nothing is changed.' }}">
            <x-slot:actions>
                <form method="post" action="{{ route('staff.integrations.test', $key) }}" @if ($inBrowser) data-maps-test data-key="{{ config('services.google_maps.key') }}" @endif>@csrf
                    @if ($inBrowser)<input type="hidden" name="tone"><input type="hidden" name="detail">@endif
                    <button class="btn" type="submit">Test {{ $i['name'] }}</button>
                </form>
            </x-slot:actions>
            @if ($last)
                <p>{!! Fmt::badge($last['tone'], $last['title']) !!} <span class="sub" style="display:inline">{{ Fmt::dateTime(\Illuminate\Support\Carbon::parse($last['at'])) }}, {{ $last['by'] }}</span></p>
                <p class="wrap" style="margin:6px 0 0">{{ $last['detail'] }}</p>
            @else
                <p class="empty">Not tested yet.</p>
            @endif
        </x-section>
    @endif

    @if ($i['secrets'])
        <x-section title="Keys" lead="Entered here, a key is stored encrypted and never shown again; it replaces the one in the server's .env. Leave a box empty to keep the key as it is. Saving asks for the code from your authenticator app.">
            <form method="post" action="{{ route('staff.integrations.keys', $key) }}" autocomplete="off">
                @csrf
                <div class="table-scroll" style="border:1px solid var(--line);border-radius:10px"><table>
                    <thead><tr><th>Key</th><th>Now</th><th>New value</th><th></th></tr></thead>
                    <tbody>
                    @foreach ($i['secrets'] as $env => [$path, $label2])
                        @php
                            $src = $I::secretSource($row, $env, $path);
                            $len = strlen((string) config($path));
                        @endphp
                        <tr>
                            <td><b>{{ $label2 }}</b><span class="sub code">{{ $env }}</span></td>
                            <td>
                                @if ($src === 'page')
                                    {!! Fmt::badge('ok', 'Set ('.$meta[$env]['length'].' characters)') !!}
                                    <span class="sub">Entered here by {{ \Illuminate\Support\Str::before($meta[$env]['by'], ' <') }}, {{ Fmt::dateTime(\Illuminate\Support\Carbon::parse($meta[$env]['at'])) }}</span>
                                @elseif ($src === 'env')
                                    {!! Fmt::badge('ok', 'Set ('.$len.' characters)') !!}<span class="sub">In .env on the server</span>
                                @else
                                    {!! Fmt::badge('warn', 'Not set') !!}
                                @endif
                            </td>
                            <td><input type="password" name="keys[{{ $env }}]" autocomplete="new-password" spellcheck="false" maxlength="4096" placeholder="{{ $src ? 'Enter to replace' : 'Enter the key' }}" aria-label="New {{ $label2 }}"></td>
                            <td>@if ($src === 'page')<label class="check"><input type="checkbox" name="remove[{{ $env }}]" value="1"> Remove{{ (string) env($env) !== '' ? ' (use .env)' : '' }}</label>@endif</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table></div>
                <div class="form-grid" style="margin-top:12px">
                    <div class="field"><label>Authenticator code</label><input type="text" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="7" required placeholder="6 digits">@error('code')<div class="err">{{ $message }}</div>@enderror</div>
                </div>
                <div class="form-foot"><x-reason placeholder="e.g. new token from PWG" /><button class="btn" type="submit">Save keys</button></div>
            </form>
        </x-section>
    @endif

    @if ($key === 'networkip')
        <x-section title="Look up an account" lead="Read-only (getAccountDetails): whether this NetworkIP login can see an account, e.g. the NETIP ACCOUNT ID Telgoo5 shows for a customer.">
            <form method="post" action="{{ route('staff.integrations.networkip-account') }}" class="pf-form">@csrf
                <input type="text" name="account" inputmode="numeric" maxlength="16" required placeholder="Account ID, e.g. 10000897" aria-label="Account ID" value="{{ old('account', session('networkip_account.account')) }}">
                <button class="btn" type="submit">Look up</button>
                @error('account')<div class="err">{{ $message }}</div>@enderror
            </form>
            @if ($a = session('networkip_account'))
                @if ($a['ok'])
                    <div class="msg ok" style="margin:12px 0 8px">Found: this login can see account {{ $a['account'] }}.</div>
                    <x-facts cols="2" :items="$a['data']" />
                @else
                    <div class="msg bad" style="margin:12px 0 0">Account {{ $a['account'] }}: {{ $a['message'] }}</div>
                @endif
            @endif
        </x-section>
    @endif

    @if ($key === 'telispire')
        @php
            $pw = ((array) ($row?->secrets_meta ?? []))[\App\Integrations\TelispirePassword::ENV] ?? null;
            $lastRun = \Illuminate\Support\Facades\Cache::get(\App\Integrations\TelispirePassword::LAST);
        @endphp
        <x-section title="Password change" lead="Telispire locks a password older than 30 days. The BSS changes it on the 1st of every month (04:23) and keeps the new one here, encrypted; it is never shown. A missed 1st is caught up the next day. This Telispire user must be used by the BSS only.">
            <x-facts cols="2" :items="[
                'Last changed' => $pw ? Fmt::dateTime(\Illuminate\Support\Carbon::parse($pw['at'])).' by '.\Illuminate\Support\Str::before($pw['by'], ' <') : 'Not by the BSS yet (from .env)',
                'Telispire says it expires' => ($pw['expires'] ?? null) ? substr($pw['expires'], 0, 10) : '–',
                'Next change' => now()->day === 1 && ! ($pw && \Illuminate\Support\Carbon::parse($pw['at'])->isToday()) ? 'Today, 04:23' : now()->addMonthNoOverflow()->startOfMonth()->toDateString().' 04:23',
                'Last run' => $lastRun ? new \Illuminate\Support\HtmlString(Fmt::badge($lastRun['tone'], $lastRun['title']).' '.e(Fmt::dateTime(\Illuminate\Support\Carbon::parse($lastRun['at'])))) : '–',
            ]" />
            @if ($lastRun && $lastRun['tone'] === 'bad')<p class="msg bad" style="margin-top:10px">{{ $lastRun['detail'] }}</p>@endif
            <details class="edit-block" style="margin-top:12px">
                <summary class="edit-summary">Change the password now</summary>
                <form method="post" action="{{ route('staff.integrations.telispire-password') }}" data-confirm="Change the Telispire password now? Anything else using this Telispire user will stop working.">
                    @csrf
                    <div class="form-grid"><div class="field"><label>Authenticator code</label><input type="text" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="7" required placeholder="6 digits"></div></div>
                    <div class="form-foot"><x-reason placeholder="e.g. Telispire asked for a reset" /><button class="btn" type="submit">Change password</button></div>
                </form>
            </details>
        </x-section>
    @endif

    @if ($key === 'api_clients')
        <x-section title="API clients" lead="Systems allowed to call the BSS API. Switching one off refuses its calls at once; its key stays." flush>
            @if ($channels->isEmpty())
                <p class="empty">No API clients yet.</p>
            @else
                <div class="table-scroll"><table>
                    <thead><tr><th>Client</th><th>Key ID</th><th>Status</th><th>Allowed from</th><th>Last used</th><th></th></tr></thead>
                    <tbody>
                    @foreach ($channels as $c)
                        <tr>
                            <td><b>{{ $c->name }}</b><span class="sub code">{{ $c->code }}</span></td>
                            <td class="code">{{ $c->key_id }}</td>
                            <td>{!! Fmt::badge($c->active ? 'ok' : 'neutral', $c->active ? 'On' : 'Off') !!}</td>
                            <td>@if ($c->allowed_ips){{ implode(', ', $c->allowed_ips) }}@else {!! Fmt::badge('warn', 'Any IP address') !!} @endif
                                <details class="edit-block" style="margin-top:6px"><summary class="edit-summary">Change</summary>
                                    <form method="post" action="{{ route('staff.integrations.channel.ips', $c) }}" style="margin-top:6px">@csrf
                                        <textarea name="allowed_ips" rows="2" placeholder="One per line, e.g. 203.0.113.10 or 203.0.113.0/28. Empty: any." aria-label="Allowed IP addresses">{{ old('allowed_ips', implode("\n", (array) $c->allowed_ips)) }}</textarea>
                                        @error('allowed_ips')<div class="err">{{ $message }}</div>@enderror
                                        <input type="text" name="reason" placeholder="Reason" minlength="3" maxlength="255" required aria-label="Reason" style="margin-top:6px">
                                        <button class="btn sm" type="submit" style="margin-top:6px">Save</button>
                                    </form></details></td>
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
        </x-section>
        <x-section title="New client or new secret" lead="Give a new code to add a client. An existing code gets a new secret and its old secret stops working at once. The secret is shown once, on the next page: copy it into the calling system's secret store.">
            <form method="post" action="{{ route('staff.integrations.channel.new') }}" autocomplete="off">
                @csrf
                <div class="form-grid">
                    <div class="field"><label>Code</label><input type="text" name="code" value="{{ old('code') }}" required maxlength="30" placeholder="e.g. portal">@error('code')<div class="err">{{ $message }}</div>@enderror</div>
                    <div class="field"><label>Name</label><input type="text" name="name" value="{{ old('name') }}" required maxlength="100" placeholder="e.g. Dealer portal">@error('name')<div class="err">{{ $message }}</div>@enderror</div>
                    <div class="field"><label>Authenticator code</label><input type="text" name="auth_code" inputmode="numeric" autocomplete="one-time-code" maxlength="7" required placeholder="6 digits">@error('auth_code')<div class="err">{{ $message }}</div>@enderror</div>
                </div>
                <div class="form-foot"><x-reason placeholder="e.g. connect the dealer portal" /><button class="btn" type="submit" data-confirm="Create the client, or replace its secret if the code exists?">Create / new secret</button></div>
            </form>
        </x-section>
    @endif

    <x-section title="Settings and information" :lead="$i['plain'] ? 'A setting saved here replaces the one in .env; empty = as in .env.' : null">
        <form method="post" action="{{ route('staff.integrations.save', $key) }}">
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
                            <textarea name="info[{{ $field }}]" rows="3" maxlength="2000">{{ $v }}</textarea><div class="hint">Never keys or passwords here: use Keys above.</div>
                        @else
                            <input type="{{ $type === 'email' ? 'email' : 'text' }}" name="info[{{ $field }}]" value="{{ $v }}" maxlength="255">
                        @endif
                        @error("info.{$field}")<div class="err">{{ $message }}</div>@enderror
                    </div>
                @endforeach
            </div>
            <div class="form-foot"><x-reason placeholder="e.g. new support contact" /><button class="btn" type="submit">Save</button></div>
            @if ($row?->updated_by)<p class="hint" style="margin-top:6px">Last saved by {{ \Illuminate\Support\Str::before($row->updated_by, ' <') }}, {{ Fmt::dateTime($row->updated_at) }}.</p>@endif
        </form>
    </x-section>

    <x-section title="History" lead="Every change to this integration, with its reason. Keys show only their length." flush>
        @if ($history->isEmpty())
            <p class="empty">No changes yet.</p>
        @else
            <div class="table-scroll"><table>
                <thead><tr><th>When</th><th>What</th><th>From</th><th>To</th><th>By</th><th>Reason</th></tr></thead>
                <tbody>
                @foreach ($history as $h)
                    <tr><td>{{ Fmt::dateTime($h->created_at) }}</td><td class="code">{{ \Illuminate\Support\Str::after($h->key, "integration.{$key}.") }}</td>
                        <td class="wrap">{{ $h->old_value ?? '–' }}</td><td class="wrap">{{ $h->new_value ?? '(as in .env)' }}</td>
                        <td>{{ \Illuminate\Support\Str::before($h->by, ' <') }}</td><td class="wrap">{{ $h->reason }}</td></tr>
                @endforeach
                </tbody>
            </table></div>
        @endif
    </x-section>
@endsection
