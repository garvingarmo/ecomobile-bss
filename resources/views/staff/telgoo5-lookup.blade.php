@extends('layouts.staff')
@section('title', 'Customer lookup')
@section('content')
    @php
        $admin = auth()->user()->hasRole('admin');
    @endphp

    @if (! $api)
        <x-head title="Customer lookup" />
        <x-section>
            <form method="get" action="{{ route('staff.customers') }}" class="pf-search">
                <input type="search" name="q" value="{{ $q }}" placeholder="Number, SIM, IMEI, account, enrollment, name, email or address" aria-label="Search" required maxlength="80">
                <button class="btn" type="submit">Look up</button>
            </form>
            @if (! $on)<p class="err" style="margin-top:8px">The Telgoo5 bridge is off: Settings &gt; Integrations &gt; Telgoo5.</p>@endif
            @if ($error)<p class="err" style="margin-top:8px">{{ $error }}</p>@endif
            @error('line')<p class="err" style="margin-top:8px">{{ $message }}</p>@enderror
        </x-section>
    @else
        @php
            $r = function (string ...$keys) use ($raw) {
                foreach ($keys as $k) {
                    $v = trim((string) ($raw[$k] ?? ''));
                    if ($v !== '' && $v !== '0000-00-00') {
                        return $v;
                    }
                }

                return null;
            };
            $name = trim(ucwords(strtolower(($r('first_name') ?? '').' '.($r('last_name') ?? '')))) ?: 'Customer';
            $initials = strtoupper(substr((string) $r('first_name'), 0, 1).substr((string) $r('last_name'), 0, 1));
            $addr = fn (string $p) => trim(implode(', ', array_filter([trim(($r($p.'address_one', $p.'address1') ?? '').' '.($r($p.'address_two', $p.'address2') ?? '')),
                $r($p.'city'), trim(($r($p.'state') ?? '').' '.($r($p.'zip', $p.'zip_code') ?? ''))])), ' ,') ?: null;
            $service = $addr('service_') ?? $addr('');
            $mailing = $addr('billing_');
            $phone = fn ($v) => $v && preg_match('/^\d{10}$/', $v) ? preg_replace('/^(\d{3})(\d{3})(\d{4})$/', '($1) $2-$3', $v) : $v;
            $esim = collect(json_decode($raw['e_sim_details'] ?? '[]', true) ?: [])->first();
            $isEsim = $esim && (string) ($esim['is_esim'] ?? '1') !== '0';
            $liveWord = $live ? \App\Telgoo5\Bridge::liveWord((string) $live['status']) : null;
            $tabs = ['overview' => 'Overview', 'line' => 'Line', 'ild' => 'International calling', 'telgoo5' => 'Telgoo5 fields'];
        @endphp

        <section class="pf-hero">
            <a class="crumb" href="{{ route('staff.customers') }}">← New search</a>
            <div class="pf-top" style="margin-top:8px">
                <div class="pf-avatar" aria-hidden="true">{{ $initials ?: '?' }}</div>
                <div class="pf-name">
                    <h1>{{ $name }} <x-status :value="$api['status']" /> <span class="pf-chip">Telgoo5</span></h1>
                    <div class="pf-meta">
                        <span>Number <b>{{ $phone($api['number']) }}</b></span>
                        <span>Telgoo5 account <b class="code">{{ $r('account_no') ?? '–' }}</b></span>
                        <span>Enrollment <b class="code">{{ $r('enrollment_id') ?? '–' }}</b></span>
                        @if ($api['activated_at'])<span>Since <b>{{ $api['activated_at'] }}</b></span>@endif
                    </div>
                </div>
                <div class="pf-actions">
                    @if ($line)<a class="btn" href="{{ route('staff.customers.show', [$line->customer_id, 'tab' => 'lines', 'line' => $line->id]) }}">Open in the BSS</a>@endif
                </div>
            </div>
            <div class="pf-stats">
                <div class="pf-stat"><div class="l">Wallet</div><div class="n">{{ $api['balance_cents'] !== null ? Fmt::money($api['balance_cents']) : '–' }}</div></div>
                <div class="pf-stat"><div class="l">Plan expires</div><div class="n">{{ $api['paid_through'] ?? '–' }}</div></div>
                <div class="pf-stat"><div class="l">Renewal price</div><div class="n">{{ $api['renewal_cents'] !== null ? Fmt::money($api['renewal_cents']) : '–' }}</div></div>
                <div class="pf-stat"><div class="l">At the carrier</div><div class="n">{{ $liveWord ?? 'No answer' }}</div></div>
            </div>
        </section>

        @if ($errors->any())<div class="msg bad" data-flash>{{ $errors->first() }}</div>@endif
        @if ($line && $line->t5_diff)<div class="msg warn">The BSS copy of this line is out of step with Telgoo5: {{ \App\Http\Controllers\Staff\Telgoo5Controller::describe($line->t5_diff) }}.</div>@endif

        <nav class="pf-tabs" aria-label="Customer sections" data-pf-tabs>
            @foreach (array_filter($tabs) as $k => $label)
                <a href="#t-{{ $k }}" @class(['pf-tab', 'on' => $loop->first]) data-pf-tab="t-{{ $k }}">{{ $label }}</a>
            @endforeach
        </nav>

        <div class="pf-panel" id="t-overview">
            <div class="pf-grid">
                <x-section title="Customer information">
                    <x-facts :items="[
                        'Name' => $name,
                        'Email' => strtolower((string) $r('email_id', 'email')) ?: null,
                        'Phone number' => $phone($api['number']),
                        'Alternate phone' => $phone($r('alternate_mobile_no', 'alternate_phone_number')),
                        'Physical address (911)' => $service,
                        'Mailing address' => $mailing && $mailing !== $service ? $mailing : 'Same as physical',
                    ]" />
                </x-section>
                <x-section title="Account and IDs">
                    <x-facts :items="[
                        'EcoMobile account number' => $line?->customer?->account_number ?? 'Not in the BSS yet',
                        'Run by Telgoo5' => 'Yes',
                        'Telgoo5 account number' => $r('account_no'),
                        'Telgoo5 enrollment ID' => $r('enrollment_id'),
                        'Telgoo5 customer ID' => $r('customer_id'),
                        'NetIP account ID' => $ild['pin'] ?? null,
                        'Family' => $api['family'] ? ($api['family']['is_main'] ? 'Main line of '.(count($api['family']['members'] ?? []) + 1).' lines' : 'Member · main line '.$phone($api['family']['main'])) : 'Single line',
                        'Account activation date' => $api['activated_at'],
                    ]" />
                </x-section>
            </div>
        </div>

        <div class="pf-panel" id="t-line">
            <div class="pf-grid">
                <x-section class="full">
                    <div class="ln-head">
                        <span class="ln-num">{{ $phone($api['number']) }}</span>
                        <x-status :value="$api['status']" />
                        @if ($api['network'])<span class="pf-chip light">{{ $api['network'] }}</span>@endif
                        @if ($isEsim)<span class="pf-chip light">eSIM</span>@endif
                    </div>
                    @if ($live)
                        <div class="ln-live">
                            <div class="block-label">Live status at the carrier</div>
                            <x-facts cols="2" :items="['Status' => $liveWord, 'Next renewal' => $live['renews'] ?? '–', 'Activated at the carrier' => $live['activated'] ?? '–',
                                'Carrier package balance' => $live['data_kb'] !== null ? number_format($live['data_kb'] / 1048576, 2).' GB (not the plan\'s data)' : '–']" />
                        </div>
                    @else
                        <div class="msg warn" style="margin:14px 0 0">The carrier's live status did not answer.</div>
                    @endif
                    <div style="margin-top:16px">
                        <x-facts cols="2" :items="[
                            'MDN' => $phone($api['number']),
                            'SIM (ICCID)' => $api['iccid'],
                            'IMEI' => $api['imei'],
                            'Make / model' => trim(($r('device_make', 'make', 'handset_make') ?? '').' '.($r('device_model', 'model', 'handset_model') ?? '')) ?: null,
                            'eSIM' => $isEsim ? 'Yes' : 'No',
                            'Carrier' => $api['network'] ?? $r('carrier'),
                            'Ported MDN' => $r('port_in_mdn', 'portin_mdn', 'ported_mdn'),
                            'Account type' => $api['family'] ? 'Family' : 'Single',
                            'Current plan' => $api['plan_name'],
                            'Plan price' => $api['renewal_cents'] !== null ? Fmt::money($api['renewal_cents']) : null,
                            'Plan expires' => $api['paid_through'],
                            'Plan grace' => $r('grace_period_expiry_date', 'grace_expiry_date'),
                            'Billing code' => $r('soc', 'billing_code', 'plan_code'),
                            'Telgoo5 line status' => $r('line_status'),
                        ]" />
                    </div>
                </x-section>
                <x-section title="Usage this period" :lead="$usage ? 'From '.$usage['from'].' to '.$usage['to'].'.' : null">
                    @if ($usage && $usage['known'])
                        <div class="pf-stats light">
                            <div class="pf-stat"><div class="l">Data</div><div class="n">{{ number_format($usage['data_mb'] / 1024, 2) }} GB</div></div>
                            <div class="pf-stat"><div class="l">Minutes</div><div class="n">{{ number_format($usage['minutes']) }}</div></div>
                            <div class="pf-stat"><div class="l">Texts</div><div class="n">{{ number_format($usage['texts']) }}</div></div>
                        </div>
                    @else
                        <p class="empty" style="margin:0">No usage answer from Telgoo5.</p>
                    @endif
                </x-section>
                <x-section title="In the BSS">
                    @if ($line)
                        <p style="margin:0">This line is in the BSS. {{ $line->t5_diff ? 'It is out of step with Telgoo5.' : 'It matches Telgoo5.' }}</p>
                        <p style="margin:10px 0 0"><a class="btn ghost sm" href="{{ route('staff.customers.show', [$line->customer_id, 'tab' => 'lines', 'line' => $line->id]) }}">Open the BSS profile</a></p>
                    @else
                        <p class="muted" style="margin:0">Not in the BSS yet. It comes in with the Telgoo5 customer upload; until then everything here is read from Telgoo5 and actions go through Telgoo5.</p>
                    @endif
                </x-section>
            </div>
        </div>

        <div class="pf-panel" id="t-ild">
            <x-section title="International calling (NetworkIP)" lead="Read from NetworkIP by the phone number. Nothing is changed.">
                @if ($ild === null)
                    <p class="empty" style="margin:0">NetworkIP keys are not set (Settings > Integrations > NetworkIP).</p>
                @elseif ($ild['pin'])
                    <x-facts cols="2" :items="['NetIP account ID' => $ild['pin']] + collect($ild['data'])->only(['pinStatus', 'retailPlan', 'unlimitedEnabled', 'unlimitedExpire', 'ildBalance', 'promoBalance', 'lastUseDate'])->filter(fn ($v) => $v !== '')->all()" />
                @elseif (($ild['data']['faultCode'] ?? null) !== null && ! str_starts_with((string) $ild['message'], 'HTTP'))
                    <p class="empty" style="margin:0">No NetworkIP account is registered to this number (NetworkIP: {{ $ild['message'] }}).</p>
                @else
                    <p class="err" style="margin:0">NetworkIP refused the request ({{ $ild['message'] }}){{ str_contains((string) $ild['message'], '403') ? ': usually this server\'s address is not allowed by NetworkIP, or the keys are no longer valid' : '' }}.</p>
                @endif
            </x-section>
        </div>

        <div class="pf-panel" id="t-telgoo5">
            <x-section title="Telgoo5's fields" lead="As Telgoo5 returned them; PINs, passwords, SSN, date of birth and the eSIM code are left out." flush>
                <div class="table-scroll"><table>
                    <tbody>
                    @foreach ($raw as $k => $v)
                        <tr><td class="code">{{ $k }}</td><td style="word-break:break-all">{{ $v }}</td></tr>
                    @endforeach
                    </tbody>
                </table></div>
            </x-section>
            @if ($admin)
                <x-section title="What the BSS API answers" lead="GET /api/v1/lines/{number}: what the dealer portal receives for this line.">
                    <pre class="code" style="white-space:pre-wrap;word-break:break-all;margin:0">{{ json_encode(['line' => $api], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>
                </x-section>
            @endif
        </div>
    @endif
@endsection
