@extends('layouts.staff')
@section('title', $customer->name())
@section('own-messages', '1')
@section('content')
    @php
        $admin = auth()->user()->hasRole('admin');
        $c = $customer;
        $v = $verified;
        $lines = $c->lines;
        $liveLines = $lines->whereIn('status', ['active', 'hotlined', 'suspended', 'pending_payment']);
        $nextExpiry = $liveLines->pluck('paid_through')->filter()->sort()->first();
        $initials = mb_strtoupper(mb_substr((string) $c->first_name, 0, 1).mb_substr((string) $c->last_name, 0, 1));
        $t5 = $c->managed_by === 'telgoo5' || $lines->contains(fn ($l) => $l->managed_by === 'telgoo5');
        $activated = $lines->pluck('activated_at')->filter()->sort()->first();
        $tabs = ['overview' => 'Overview', 'lines' => 'Lines', 'billing' => 'Billing', 'notes' => 'Notes', 'history' => 'History', 'access' => 'Access'];
        $counts = ['lines' => $lines->count(), 'notes' => isset($notes) ? $notes->whereNull('voided_at')->count() : null];
        $mailing = $c->addresses->firstWhere('kind', 'mailing');
        // run by Telgoo5: the wallet is Telgoo5's (on the account's main line)
        $t5Wallet = $c->managed_by === 'telgoo5' ? $lines->map(fn ($l) => $l->t5_data['wallet_cents'] ?? null)->filter(fn ($x) => $x !== null)->first() : null;
    @endphp

    {{-- Who the customer is: always shown (name, account, status), as Maven's summary card --}}
    <section class="pf-hero">
        <div class="pf-heroline">
            <a class="crumb" href="{{ route('staff.customers') }}">← Customers</a>
            {{-- the caller check, top right of the header (owner, Dec 13 2026) --}}
            @if ($v)
                @php
                    $how = $v->method === 'skipped' ? 'Not verified' : (\App\Models\CallerVerification::METHODS[$v->method] ?? $v->method);
                @endphp
                <div @class(['pf-caller', 'skipped' => $v->method === 'skipped'])
                    title="{{ $v->method === 'skipped' ? 'Caller not verified: viewing with a recorded reason' : 'Caller verified: '.$how }}, until {{ $v->expires_at->format('g:i a') }}">
                    <span>{{ $v->method === 'skipped' ? '!' : '✓' }} {{ $how }} · until {{ $v->expires_at->format('g:i a') }}</span>
                    <form method="post" action="{{ route('staff.profile.verify.end', $c) }}">@csrf<button class="btn ghost sm" type="submit">End</button></form>
                </div>
            @endif
        </div>
        <div class="pf-top" style="margin-top:8px">
            <div class="pf-avatar" aria-hidden="true">{{ $initials ?: '?' }}</div>
            <div class="pf-name">
                <h1>{{ $c->name() }} <x-status :value="$c->status" />@if ($t5) <span class="pf-chip">Telgoo5</span>@endif</h1>
                <div class="pf-meta">
                    <span>Account <b class="code">{{ $c->accountLabel() }}</b></span>
                    <span>{{ \App\Models\Customer::TYPES[$c->type ?? 'individual'] ?? 'Individual' }}@if ($c->business_name) · {{ $c->business_name }}@endif</span>
                    <span>Customer since <b>{{ Fmt::date($c->created_at) }}</b></span>
                </div>
            </div>
            <div class="pf-actions">
                <form method="post" action="{{ route('staff.profile.resync', $c) }}" data-confirm="Read this account again from Telgoo5 (customer info, autopay and cards) and NetworkIP? It can take a minute.">@csrf
                    <input type="hidden" name="tab" value="{{ $tab }}">
                    <button class="btn ghost" type="submit" title="Customer info, payment and NetworkIP, read again now">Resync</button>
                </form>
                @if ($admin)
                    <a class="btn ghost" href="{{ route('staff.customers.edit', $c) }}">Edit</a>
                    <a class="btn" href="{{ route('staff.customers.activate', $c) }}">Activate a line</a>
                @endif
            </div>
        </div>
        <div class="pf-stats">
            <div class="pf-stat"><div class="l">{{ $c->managed_by === 'telgoo5' ? 'Wallet (Telgoo5)' : 'Wallet' }}</div><div class="n">{{ $v ? Fmt::money((int) ($c->managed_by === 'telgoo5' ? ($t5Wallet ?? 0) : $c->wallet_cents)) : '•••' }}</div></div>
            <div class="pf-stat"><div class="l">Lines</div><div class="n">{{ $liveLines->count() }} <small>of {{ $lines->count() }} in service</small></div></div>
            <div class="pf-stat"><div class="l">Next plan expiry</div><div class="n">{{ $nextExpiry ? Fmt::date($nextExpiry) : '–' }}</div></div>
            @php
                // lines run by Telgoo5: Telgoo5's autopay (check_autopay), not the BSS setting (owner, Dec 12 2026)
                $t5Auto = $lines->filter(fn ($l) => $l->byTelgoo5() && isset($l->t5_data['autopay']));
                $t5On = $t5Auto->first(fn ($l) => ! empty($l->t5_data['autopay']['on']));
                $t5Run = $lines->contains(fn ($l) => $l->byTelgoo5());
            @endphp
            <div class="pf-stat"><div class="l">{{ $t5Run ? 'Autopay (Telgoo5)' : 'Autopay' }}</div><div class="n">@if ($t5Run){{ $t5On ? 'On' : ($t5Auto->isNotEmpty() ? 'Off' : 'Not read yet') }}@if ($t5On && $v && ! empty($t5On->t5_data['autopay']['card'])) <small>card •{{ $t5On->t5_data['autopay']['card'] }}</small>@endif @else{{ $c->autopay ? 'On' : 'Off' }}@endif</div></div>
        </div>
    </section>

    {{-- messages of the last action, under the header (owner, Dec 13 2026: not above it) --}}
    @if (session('ok'))<div class="msg ok" data-flash>{{ session('ok') }}</div>@endif
    @if (session('warn'))<div class="msg warn" data-flash>{{ session('warn') }}</div>@endif

    @if (session('resync'))
        <x-section title="Resync" lead="Read again just now from where each part is kept. Also saved as a note." class="pf-resync">
            <ul class="tl">
                @foreach (session('resync') as $o)
                    <li><div class="tl-top"><b>{{ $o['step'] }}@if ($o['line']) · {{ $o['line'] }}@endif</b><span>{!! Fmt::badge($o['ok'] ? 'ok' : 'bad', $o['ok'] ? 'done' : 'not done') !!}</span></div><div class="tl-text">{{ $o['text'] }}</div></li>
                @endforeach
            </ul>
        </x-section>
    @endif

    @if ($t5Down)<div class="msg warn">Telgoo5: {{ $t5Down }}</div>@endif
    @if ($errors->any() && ! $errors->hasAny(['pin', 'reason', 'id_type']))<div class="msg bad" data-flash>{{ $errors->first() }}</div>@endif

    @if (! $v)
        {{-- CPNI: personal details, line details, billing and notes stay hidden until the caller is verified --}}
        <section class="pf-gate">
            <h2>Verify the caller to see this customer</h2>
            <p class="muted" style="margin:4px 0 0">Personal details, line details, billing and notes stay hidden until the caller is verified. It lasts {{ \App\Models\CallerVerification::MINUTES }} minutes and is recorded.</p>
            <div class="pf-gate-ways">
                <div class="pf-way">
                    <div class="block-label">Account PIN</div>
                    <form method="post" action="{{ route('staff.profile.verify', $c) }}">@csrf
                        <input type="hidden" name="method" value="pin">
                        <input type="password" name="pin" inputmode="numeric" maxlength="12" autocomplete="off" placeholder="PIN the caller gives" aria-label="PIN the caller gives" required>
                        <button class="btn" type="submit">Verify</button>
                    </form>
                    @error('pin')<div class="err">{{ $message }}</div>@enderror
                </div>
                <div class="pf-way">
                    <div class="block-label">In person, photo ID</div>
                    <form method="post" action="{{ route('staff.profile.verify', $c) }}">@csrf
                        <input type="hidden" name="method" value="photo_id">
                        <select name="id_type" aria-label="ID shown" required>
                            <option value="">ID shown…</option><option value="drivers_license">Driver's license</option><option value="state_id">State ID</option><option value="passport">Passport</option><option value="other">Other photo ID</option>
                        </select>
                        <button class="btn ghost" type="submit">Verify</button>
                    </form>
                    @error('id_type')<div class="err">{{ $message }}</div>@enderror
                </div>
                <div class="pf-way">
                    <div class="block-label">Without verifying</div>
                    <form method="post" action="{{ route('staff.profile.verify', $c) }}">@csrf
                        <input type="hidden" name="method" value="skipped">
                        <input type="text" name="reason" minlength="5" maxlength="255" placeholder="Why, e.g. fixing a failed activation" aria-label="Reason" required>
                        <button class="btn ghost" type="submit">View</button>
                    </form>
                    @error('reason')<div class="err">{{ $message }}</div>@enderror
                </div>
            </div>
        </section>

        <x-section title="Lines" flush>
            @if ($lines->isEmpty())<p class="empty">No lines yet.</p>@else
                <div class="table-scroll"><table>
                    <thead><tr><th>Number</th><th>Status</th><th>Plan</th><th>Plan expires</th></tr></thead>
                    <tbody>@foreach ($lines as $l)
                        <tr><td><b>{{ $l->numberLabel() }}</b></td><td><x-status :value="$l->status" /></td><td>{{ $l->byTelgoo5() && ! empty($l->t5_data['plan_name']) ? $l->t5_data['plan_name'] : $l->plan->name }}</td><td>{{ $l->paid_through ? Fmt::date($l->paid_through) : '–' }}</td></tr>
                    @endforeach</tbody>
                </table></div>
            @endif
        </x-section>
    @else

        <nav class="pf-tabs" aria-label="Customer sections">
            @foreach ($tabs as $k => $label)
                <a href="{{ route('staff.customers.show', [$c, 'tab' => $k]) }}" @class(['pf-tab', 'on' => $tab === $k]) @if ($tab === $k) aria-current="page" @endif>{{ $label }}@if (! empty($counts[$k]))<span class="count">{{ $counts[$k] }}</span>@endif</a>
            @endforeach
        </nav>

        @if ($tab === 'overview')
            @include('staff.customers.profile._overview')
        @elseif ($tab === 'lines')
            @include('staff.customers.profile._lines')
        @elseif ($tab === 'billing')
            @include('staff.customers.profile._billing')
        @elseif ($tab === 'notes')
            @include('staff.customers.profile._notes')
        @elseif ($tab === 'history')
            <x-section title="Customer history" lead="Everything on the account, newest first: line changes, wallet movements and notes.">
                @if ($history->isEmpty())<p class="empty">Nothing yet.</p>@else
                    <ul class="tl">
                        @foreach ($history as $h)
                            <li class="tl-{{ $h['kind'] }}">
                                <div class="tl-top"><b>{{ $h['what'] }}</b><span>{{ Fmt::dateTime($h['at']) }}</span>@if ($h['line'])<span>· {{ $h['line'] }}</span>@endif<span>· {{ \Illuminate\Support\Str::before($h['by'], ' <') }}</span></div>
                                <div class="tl-text">{{ $h['text'] }}</div>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </x-section>
        @elseif ($tab === 'access')
            <x-section title="Access history" lead="Who opened this customer and how the caller was verified, and every look at a PIN or eSIM code." flush>
                @if ($access->isEmpty())<p class="empty">No looks recorded yet.</p>@else
                    <div class="table-scroll"><table>
                        <thead><tr><th>When</th><th>What</th><th>Detail</th><th>Who</th></tr></thead>
                        <tbody>@foreach ($access as $a)
                            <tr><td>{{ Fmt::dateTime($a['at']) }}</td><td>{{ $a['what'] }}</td><td class="wrap">{{ $a['detail'] ?? '' }}</td><td>{{ \Illuminate\Support\Str::before($a['by'], ' <') }}</td></tr>
                        @endforeach</tbody>
                    </table></div>
                @endif
            </x-section>
        @endif
    @endif
@endsection
