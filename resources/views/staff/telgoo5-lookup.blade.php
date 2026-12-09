@extends('layouts.staff')
@section('title', 'Customer lookup')
@section('content')
    @php
        $admin = auth()->user()->hasRole('admin');
    @endphp
    <x-head title="Customer lookup" lead="This customer is still run by Telgoo5 (not loaded in the BSS yet): read from Telgoo5 now. Actions go through Telgoo5; Telgoo5 wins.">
        <x-slot:actions><a class="btn ghost" href="{{ route('staff.lookup') }}">New search</a></x-slot:actions>
    </x-head>

    <x-section>
        <form method="get" action="{{ route('staff.lookup') }}" class="inline-form" style="flex-wrap:wrap;gap:8px">
            <input type="text" name="q" value="{{ $q }}" placeholder="Number, SIM, IMEI, account, enrollment, name, email or address" aria-label="Search" required maxlength="80" style="min-width:320px">
            <button class="btn" type="submit">Look up</button>
        </form>
        @if (! $on)<p class="err" style="margin-top:8px">The Telgoo5 bridge is off: Settings &gt; Integrations &gt; Telgoo5.</p>@endif
        @if ($error)<p class="err" style="margin-top:8px">{{ $error }}</p>@endif
        @error('line')<p class="err" style="margin-top:8px">{{ $message }}</p>@enderror
    </x-section>

    @if ($api)
        @php
            $r = fn ($k) => trim((string) ($raw[$k] ?? ''));
        @endphp
        <x-section :title="trim(ucwords(strtolower($r('first_name').' '.$r('last_name')))) ?: 'Customer'" lead="Run by Telgoo5">
            <x-facts :items="array_filter([
                'Number' => $api['number'],
                'Status' => ucfirst(str_replace('_', ' ', $api['status'])),
                'Network' => $api['network'],
                'Plan' => $api['plan_name'],
                'Paid through' => $api['paid_through'],
                'Balance on the line' => $api['balance_cents'] !== null ? Fmt::money($api['balance_cents']) : null,
                'Renewal price' => $api['renewal_cents'] !== null ? Fmt::money($api['renewal_cents']) : null,
                'Family' => $api['family'] ? ($api['family']['is_main'] ? 'Main line of '.(count($api['family']['members'] ?? []) + 1).' lines' : 'Member; main line '.$api['family']['main']) : null,
                'SIM' => $api['iccid'] ? '…'.substr($api['iccid'], -4) : null,
                'IMEI' => $api['imei'],
                'Email' => strtolower($r('email_id')) ?: null,
                'Service address' => trim($r('service_address_one').' '.$r('service_address_two').', '.$r('service_city').' '.$r('service_state').' '.$r('service_zip'), ' ,') ?: null,
                'Enrollment / account' => $r('enrollment_id').($r('account_no') ? ' · '.$r('account_no') : ''),
            ], fn ($v) => $v !== null && $v !== '')" />
            @if ($line)
                <p style="margin-top:10px"><a href="{{ route('staff.lookup.show', ['customer' => $line->customer_id, 'line' => $line->id]) }}">Open in the BSS</a> ·
                    @if ($line->t5_diff)<span class="err" style="display:inline">out of step: {{ \App\Http\Controllers\Staff\Telgoo5Controller::describe($line->t5_diff) }}</span>@else matches Telgoo5 @endif</p>
            @else
                <p class="sub" style="margin-top:10px">Not in the BSS yet (loaded with the Telgoo5 upload).</p>
            @endif
        </x-section>

        <x-section title="Usage this period" :lead="$usage ? 'From '.$usage['from'].' to '.$usage['to'].' (Telgoo5 get_usage).' : null">
            @if ($usage && $usage['known'])
                <x-facts :items="['Data used' => number_format($usage['data_mb'] / 1024, 2).' GB', 'Minutes' => number_format($usage['minutes']), 'Texts' => number_format($usage['texts'])]" />
            @else
                <p class="empty">No usage answer from Telgoo5.</p>
            @endif
            <p class="sub" style="margin-top:8px">
                @if ($live)At the carrier now: <b>{{ $live['status'] ?: '–' }}</b>@if ($live['renews']) · next renewal {{ $live['renews'] }}@endif · carrier package balance {{ $live['data_kb'] !== null ? number_format($live['data_kb'] / 1048576, 2).' GB' : '–' }} (the carrier's package every line sits on, not the plan's data).@else The carrier's live status did not answer.@endif
            </p>
        </x-section>

        @if ($admin)
            <x-section title="Top up through Telgoo5" lead="Cash already taken: the amount goes onto the line (a family member's renewal goes to the main line). Only a line that is Dispatched, Active or Suspend. Recorded with your name and reason.">
                @if (in_array($api['status'], ['pending_payment', 'active', 'suspended'], true))
                    <form method="post" action="{{ route('staff.telgoo5.top-up') }}" autocomplete="off" data-confirm="Add this amount to {{ $api['number'] }}?">
                        @csrf
                        <input type="hidden" name="number" value="{{ $api['number'] }}"><input type="hidden" name="ref" value="{{ $ref }}">
                        <div class="inline-form" style="flex-wrap:wrap;gap:8px">
                            <input type="number" name="amount" step="0.01" min="1" max="200" required placeholder="Amount $" aria-label="Amount" style="max-width:130px">
                            <input type="text" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="7" required placeholder="Authenticator code" aria-label="Authenticator code" style="max-width:170px">
                            <input type="text" name="reason" minlength="3" maxlength="200" required placeholder="Reason" aria-label="Reason">
                            <button class="btn" type="submit">Top up</button>
                        </div>
                        @error('code')<div class="err">{{ $message }}</div>@enderror
                    </form>
                @else
                    <p class="empty">This line cannot be topped up now ({{ str_replace('_', ' ', $api['status']) }}).</p>
                @endif
            </x-section>

            @php
                $topups = \App\Models\Plan::where('kind', 'addon')->where('status', 'active')->whereNotNull('t5_plan_code')->orderBy('display_order')->get()
                    ->filter(fn ($a) => (\App\Models\Plan::NETWORKS[($a->networks ?? [])[0] ?? ''] ?? null) === $api['network']);
            @endphp
            <x-section title="Give a top-up" lead="Data or international calling. Paid: the money was taken. Free: payment skipped (e.g. extra data); your reason is kept on the line.">
                @if (in_array($api['status'], ['active', 'suspended'], true) && $topups->isNotEmpty())
                    <form method="post" action="{{ route('staff.telgoo5.give-topup') }}" autocomplete="off" data-confirm="Give this top-up to {{ $api['number'] }}?">
                        @csrf
                        <input type="hidden" name="number" value="{{ $api['number'] }}"><input type="hidden" name="ref" value="{{ $ref }}">
                        <div class="inline-form" style="flex-wrap:wrap;gap:8px">
                            <select name="addon" aria-label="Top-up">@foreach ($topups as $a)<option value="{{ $a->code }}">{{ $a->name }} · {{ Fmt::money(app(\App\Plans\PlanPricing::class)->current($a)['price'] ?? 0) }}</option>@endforeach</select>
                            <select name="free" aria-label="Paid or free"><option value="0">Paid (money taken)</option><option value="1">Free (skip payment)</option></select>
                            <input type="text" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="7" required placeholder="Authenticator code" aria-label="Authenticator code" style="max-width:170px">
                            <input type="text" name="reason" minlength="3" maxlength="200" required placeholder="Reason" aria-label="Reason">
                            <button class="btn" type="submit">Give top-up</button>
                        </div>
                    </form>
                @else
                    <p class="empty">{{ $topups->isEmpty() ? 'No top-ups for this network in the BSS.' : 'A top-up needs an active line.' }}</p>
                @endif
            </x-section>

            <x-section title="Line changes" lead="Through Telgoo5, with your reason in the call log. Wi-Fi Calling ON is sent OFF then ON, with the service address as the 911 address.">
                <div class="form-grid">
                    <form method="post" action="{{ route('staff.telgoo5.line-change') }}" data-confirm="Change Wi-Fi Calling on {{ $api['number'] }}?">
                        @csrf<input type="hidden" name="number" value="{{ $api['number'] }}">
                        <div class="block-label">Wi-Fi Calling</div>
                        <div class="inline-form" style="flex-wrap:wrap;gap:8px">
                            <select name="change" aria-label="Wi-Fi Calling"><option value="wifi_on">Turn on</option><option value="wifi_off">Turn off</option></select>
                            <input type="text" name="reason" minlength="3" maxlength="200" required placeholder="Reason" aria-label="Reason">
                            <button class="btn ghost" type="submit">Save</button>
                        </div>
                    </form>
                    <form method="post" action="{{ route('staff.telgoo5.line-change') }}" data-confirm="Give {{ $api['number'] }} a NEW phone number? The current number is lost.">
                        @csrf<input type="hidden" name="number" value="{{ $api['number'] }}"><input type="hidden" name="change" value="number">
                        <div class="block-label">New phone number</div>
                        <div class="inline-form" style="flex-wrap:wrap;gap:8px">
                            <input type="text" name="zip" inputmode="numeric" maxlength="5" placeholder="ZIP for the new number (optional)" aria-label="ZIP">
                            <input type="text" name="reason" minlength="3" maxlength="200" required placeholder="Reason" aria-label="Reason">
                            <button class="btn ghost" type="submit">Change number</button>
                        </div>
                    </form>
                    <form method="post" action="{{ route('staff.telgoo5.line-change') }}" data-confirm="Change the SIM of {{ $api['number'] }}? The old SIM stops working.">
                        @csrf<input type="hidden" name="number" value="{{ $api['number'] }}">
                        <div class="block-label">New SIM or eSIM (the number stays)</div>
                        <div class="inline-form" style="flex-wrap:wrap;gap:8px">
                            <select name="change" aria-label="SIM or eSIM"><option value="sim">New physical SIM</option><option value="esim">New eSIM</option></select>
                            <input type="text" name="new_sim" inputmode="numeric" maxlength="22" placeholder="New SIM number (physical)" aria-label="New SIM number">
                            <select name="sim_reason" aria-label="Why">@foreach (\App\Telgoo5\Bridge::SIM_REASONS as $k => [$label])<option value="{{ $k }}">{{ $label }}</option>@endforeach</select>
                            <input type="text" name="reason" minlength="3" maxlength="200" required placeholder="Reason" aria-label="Reason">
                            <button class="btn ghost" type="submit">Change SIM</button>
                        </div>
                    </form>
                </div>
            </x-section>
        @endif

        <x-section title="International calling (NetworkIP)" lead="Read from NetworkIP by the phone number (Telgoo5's API does not return the NETIP account ID). Nothing is changed.">
            @if ($ild === null)
                <p class="empty">NetworkIP keys are not set (Settings > Integrations > NetworkIP).</p>
            @elseif ($ild['pin'])
                <x-facts :items="['NETIP account / PIN' => $ild['pin']] + collect($ild['data'])->only(['pinStatus', 'retailPlan', 'unlimitedEnabled', 'unlimitedExpire', 'ildBalance', 'promoBalance', 'lastUseDate'])->filter(fn ($v) => $v !== '')->all()" />
            @elseif (($ild['data']['faultCode'] ?? null) !== null && ! str_starts_with((string) $ild['message'], 'HTTP'))
                <p class="empty">No NetworkIP account is registered to this number (NetworkIP: {{ $ild['message'] }}).</p>
            @else
                <p class="err">NetworkIP refused the request ({{ $ild['message'] }}){{ str_contains((string) $ild['message'], '403') ? ': usually this server\'s address is not allowed by NetworkIP, or the keys are no longer valid' : '' }}.</p>
            @endif
        </x-section>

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
    @endif
@endsection
