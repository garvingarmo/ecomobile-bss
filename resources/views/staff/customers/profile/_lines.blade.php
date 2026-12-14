{{-- Customer profile > Lines: pick a line, then everything about it, its features, and the carrier's live status --}}
@if ($lines->isEmpty())
    <x-section><p class="empty" style="margin:0">No lines yet.@if ($admin) <a href="{{ route('staff.customers.activate', $c) }}">Activate a line</a>.@endif</p></x-section>
@else
    @php
        $l = $line;
        $grace = $l->plan->lifecycle()['grace_days']['value'] ?? 0;
        $graceEnds = $l->paid_through ? $l->paid_through->copy()->addDays($grace) : null;
        try {
            $price = app(\App\Billing\RenewalPrice::class)->forLine($l);
        } catch (\Throwable) {
            $price = null;
        }
        $accountType = ['single' => 'Single', 'family' => 'Family', 'multi_line' => 'Multi-line'][$l->plan->account_type ?? 'single'] ?? 'Single';
        $port = $l->portIn;
        $ild = $l->ildAccount;
        $live = session('live');
        $esim = $l->is_esim || \App\Inventory\EsimQr::isEsim($l);
        $t5Line = $l->byTelgoo5();
        $t5d = (array) ($l->t5_data ?? []);
        $holder = $l->holder();
        $planName = $t5Line && ! empty($t5d['plan_name']) ? $t5d['plan_name'] : $l->plan->name;
        if ($t5Line) {
            $cents = $t5d['plan_price_cents'] ?? $t5d['renewal_cents'] ?? null;
            $price = $cents !== null ? ['total' => (int) $cents, 'tax' => 0] : null;
            if (! empty($t5d['grace_until'])) {
                $graceEnds = \Illuminate\Support\Carbon::parse($t5d['grace_until']);
                $grace = $l->paid_through ? (int) $l->paid_through->copy()->startOfDay()->diffInDays($graceEnds) : $grace;
            }
            $accountType = ! empty($t5d['family']) ? 'Family' : 'Single';
        }
    @endphp

    {{-- every line of the account, switchable (owner, Dec 14 2026); the chosen line's details and actions follow --}}
    <div class="block-label" style="margin:0 0 8px">{{ $lines->count() === 1 ? '1 line' : $lines->count().' lines' }} on this account</div>
    @if ($lines->isNotEmpty())
        <div class="pf-lines" role="list">
            @foreach ($lines as $o)
                <a role="listitem" href="{{ route('staff.customers.show', [$c, 'tab' => 'lines', 'line' => $o->id]) }}" @class(['pf-linepick', 'on' => $o->id === $l->id])>
                    <b>{{ $o->numberLabel() }}</b>@if (! empty($o->holder()['name']) && ($o->holder()['own'] || ! $o->byTelgoo5())){{ $o->holder()['name'] }} · @endif{{ Fmt::label($o->status) }} · {{ $o->byTelgoo5() && ! empty($o->t5_data['plan_name']) ? $o->t5_data['plan_name'] : $o->plan->name }}
                </a>
            @endforeach
        </div>
    @endif

    <div class="pf-grid">
        <x-section class="full">
            <div class="ln-head">
                <span class="ln-num">{{ $l->numberLabel() }}</span>
                <x-status :value="$l->status" />
                <span class="pf-chip light">{{ $l->carrier->name }}</span>
                @if ($esim)<span class="pf-chip light">eSIM</span>@endif
                @if ($t5Line)<span class="pf-chip grey">Run by Telgoo5</span>@endif
                @if ($l->label)<span class="pf-chip grey">{{ $l->label }}</span>@endif
            </div>
            @if ($l->attention)<div class="msg warn" style="margin:12px 0 0">{{ $l->attention }}</div>@endif

            <div class="ln-actions">
                <form method="post" action="{{ route('staff.profile.live', [$c, $l]) }}">@csrf<button class="btn" type="submit">Live status</button></form>
                @if (! $t5Line && auth()->user()->hasRole('csr_manager') && ($l->t5_enrollment_id || \App\Lines\RunBy::missing($l)))
                    <form method="post" action="{{ route('staff.lines.take-over', $l) }}" data-confirm="Set this line's plan, billing code and dates from what {{ $l->carrier->name }} holds now?" data-busy="Reading {{ $l->carrier->name }}…">@csrf
                        <button class="btn ghost" type="submit">Take over from {{ $l->carrier->name }}</button></form>
                @endif
                @if ($t5Line && $l->msisdn)<a class="btn ghost" href="{{ route('staff.telgoo5.lookup', ['q' => $l->msisdn]) }}">Telgoo5 fields</a>@endif
                @if ($esim)
                    <form method="post" action="{{ route('staff.lines.esim', $l) }}" target="_blank">@csrf
                        <input type="hidden" name="reason" value="shown on the customer profile, caller verified">
                        <button class="btn ghost" type="submit">eSIM QR</button>
                    </form>
                    <form method="post" action="{{ route('staff.profile.send-qr', [$c, $l]) }}" data-confirm="Email the eSIM QR to {{ $c->email ?? 'the customer' }}?">@csrf<button class="btn ghost" type="submit">Send QR to customer</button></form>
                @endif
            </div>

            @if ($live && ($live['line'] ?? null) === $l->id)
                <div class="ln-live">
                    <div class="block-label">At the carrier now ({{ $live['at'] }}{{ ! empty($live['source']) ? ' · '.$live['source'] : '' }})</div>
                    @if (! empty($live['sections']))
                        @foreach ($live['sections'] as $title => $facts)
                            <div class="live-sub">{{ $title }}</div>
                            <x-facts cols="2" :items="$facts" />
                            @if ($title === 'Network' && preg_match('/^\d{14,16}$/', (string) ($facts['Phone (IMEI)'] ?? '')) && auth()->user()->hasRole('csr_manager'))
                                <form method="post" action="{{ route('staff.lines.change', $l) }}" data-busy="Checking…" style="margin-top:8px">@csrf
                                    <input type="hidden" name="change" value="device_check"><input type="hidden" name="imei" value="{{ $facts['Phone (IMEI)'] }}">
                                    <button class="btn ghost sm" type="submit">Check this phone</button>
                                </form>
                            @endif
                        @endforeach
                        @if (! empty($live['purchases']))
                            <div class="live-sub">Plans and add-ons at the carrier ({{ count($live['purchases']) }})</div>
                            <div class="table-scroll"><table class="live-table">
                                <thead><tr><th>Plan</th><th>Code</th><th>Balance</th><th>Valid</th></tr></thead>
                                <tbody>
                                @foreach ($live['purchases'] as $p)
                                    @foreach ($p['balances'] ?: [['uom' => '', 'balance' => '', 'from' => null, 'to' => null]] as $i => $b)
                                        <tr>
                                            <td>{{ $i === 0 ? $p['name'] : '' }}</td><td class="code">{{ $i === 0 ? $p['code'] : '' }}</td>
                                            <td>{{ $b['balance'] !== '' ? \App\Lines\LiveStatus::amount($b['uom'], $b['balance']) : '–' }}</td>
                                            <td class="muted">@if (\App\Lines\LiveStatus::queued($p))Queued, not started @else{{ $b['from'] ? \Illuminate\Support\Str::before($b['from'], ' ') : '' }}{{ $b['to'] ? ' → '.\Illuminate\Support\Str::before($b['to'], ' ') : '' }}@endif</td>
                                        </tr>
                                    @endforeach
                                @endforeach
                                </tbody>
                            </table></div>
                        @endif
                        @if (! empty($live['features']))
                            <div class="live-sub">Features (SOCs) at the carrier ({{ count($live['features']) }})</div>
                            <div class="lc-feats">@foreach ($live['features'] as $f)<span class="pf-chip grey">{{ $f }}</span>@endforeach</div>
                        @endif
                        @foreach ($live['notes'] ?? [] as $note)<p class="hint" style="margin:10px 0 0">{{ $note }}</p>@endforeach
                    @else
                        <x-facts cols="2" :items="$live['facts']" />
                    @endif
                </div>
            @endif

            <div style="margin-top:16px">
                <x-facts cols="2" :items="[
                    'Line holder' => isset($holder['name']) ? $holder['name'].(! $holder['own'] && $t5Line ? ' (the account holder: this line\'s own holder is not read from Telgoo5 yet)' : '') : null,
                    'Holder contact' => implode(' · ', array_filter([$holder['email'] ?? null, isset($holder['phone']) ? Fmt::phone($holder['phone']) : null])) ?: null,
                    'MDN' => $l->numberLabel(),
                    'SIM (ICCID)' => $l->iccid,
                    'IMEI' => $l->imei,
                    'Make / model' => $l->make_model,
                    'eSIM' => $esim ? 'Yes' : 'No',
                    'Carrier' => $l->carrier->name,
                    'Ported MDN' => $port ? $port->msisdn.' · '.Fmt::label($port->status) : 'No (new number)',
                    'Account type' => $accountType.($lines->count() > 1 ? ' · '.$lines->count().' lines on the account' : ''),
                    'Run by' => $t5Line ? 'Telgoo5 (actions go to Telgoo5)' : 'The BSS',
                    'Current plan' => $planName,
                    'Plan price' => $price ? Fmt::money($price['total']).($price['tax'] ? ' (incl. '.Fmt::money($price['tax']).' tax)' : '') : null,
                    'Plan expires' => $l->paid_through ? Fmt::dateTime($l->paid_through) : null,
                    'Plan grace' => $graceEnds ? 'Until '.Fmt::date($graceEnds).' ('.$grace.' days)' : null,
                    'Billing code' => $l->billingCode?->code,
                    'Plan at the carrier' => $t5Line ? null : ($l->carrierPlan ? $l->carrierPlan->code.' · '.$l->carrierPlan->name.($l->carrierPlan->code === (string) $l->carrier->setting('suspend_plan') ? ' (suspend plan)' : '') : null),
                    'Home billing code' => $t5Line ? null : ($l->homeBillingCode ? $l->homeBillingCode->code.' (comes back on a top-up of the same plan)' : null),
                    'Hotlined' => $t5Line ? null : ($l->hotlined ? 'Yes' : 'No'),
                    'Suspended since' => ! $t5Line && $l->suspended_at ? Fmt::dateTime($l->suspended_at).' · grace '.$grace.' days' : null,
                    'EcoMobile enrollment ID' => $l->enrollment_id,
                    'Telgoo5 enrollment ID' => $l->t5_enrollment_id,
                    'Telgoo5 account number' => $t5Line ? ($holder['account_no'] ?? $c->t5_account_number) : null,
                    'NetIP account ID' => $ild?->netip_account_id ?? ($netip['account'] ?? ($l->t5_data['netip_account'] ?? ($ild ? 'Not known yet' : ($netip['message'] ?? 'No ILD account')))),
                    'Activated' => $l->activated_at ? Fmt::dateTime($l->activated_at) : null,
                ]" />
            </div>

            @if (! $t5Line && $admin && $l->msisdn === null && $l->status === 'active')
                <form method="post" action="{{ route('staff.lines.number', $l) }}" class="pf-form" style="margin-top:12px">@csrf
                    <span class="muted">The carrier did not send the number at activation:</span>
                    <input type="text" inputmode="numeric" name="msisdn" maxlength="14" placeholder="10 digits" aria-label="Phone number" required>
                    <button class="btn" type="submit">Save number</button>
                </form>
            @endif

            @if ($admin)
                <details class="edit-block" style="margin-top:12px"><summary class="edit-summary">Edit line details</summary>
                    <form method="post" action="{{ route('staff.profile.line', [$c, $l]) }}">@csrf
                        <div class="form-grid">
                            <div class="field"><label for="imei">IMEI</label><input type="text" id="imei" name="imei" value="{{ $l->imei }}" inputmode="numeric" maxlength="16">@error('imei')<div class="err">{{ $message }}</div>@enderror</div>
                            <div class="field"><label for="mm">Make / model</label><input type="text" id="mm" name="make_model" value="{{ $l->make_model }}" maxlength="80" placeholder="e.g. Apple iPhone 15"></div>
                            <div class="field"><label for="t5le">Telgoo5 enrollment ID</label><input type="text" id="t5le" name="t5_enrollment_id" value="{{ $l->t5_enrollment_id }}" maxlength="20"></div>
                            @if ($ild)<div class="field"><label for="nip">NetIP account ID</label><input type="text" id="nip" name="netip_account_id" value="{{ $ild->netip_account_id }}" inputmode="numeric" maxlength="20">@error('netip_account_id')<div class="err">{{ $message }}</div>@enderror</div>@endif
                            <div class="field"><label for="runby">Run by</label>
                                <select id="runby" name="run_by"><option value="telgoo5" @selected($t5Line)>Telgoo5 (changes go through Telgoo5)</option><option value="bss" @selected(! $t5Line)>The BSS (straight to {{ $l->carrier->name }})</option></select>
                                <div class="hint">Moving to the BSS: the BSS renews, suspends and changes the line at {{ $l->carrier->name }} from now on. Telgoo5 still has the account: stop its renewals and autopay there, or both will act.</div></div>
                            <div class="field wide checks"><label><input type="checkbox" name="is_esim" value="1" @checked($l->is_esim)> eSIM</label></div>
                        </div>
                        <div class="form-foot"><button class="btn" type="submit">Save</button></div>
                    </form>
                </details>
            @endif
        </x-section>

        <x-section class="full" title="Features" lead="What is on the line now.">
            <div class="feat-list">
                <div class="feat"><span>Wi-Fi Calling</span><span class="muted">{{ $l->wifi_calling ? Fmt::label($l->wifi_calling) : 'Off' }}</span></div>
                <div class="feat"><span>911 address</span><span class="muted">{{ $l->e911Text() ?? 'The physical address' }}</span></div>
                <div class="feat"><span>International calling (NetworkIP)</span><span class="muted">{{ $ild ? Fmt::label($ild->status) : ($netip['message'] ?? 'Not set up') }}</span></div>
                <div class="feat"><span>Hotline</span><span class="muted">{{ $l->hotlined ? 'On' : 'Off' }}</span></div>
            </div>
        </x-section>

        @if ($t5Line)
            <x-section title="Recent line history">
                @php
                    $ev = $l->events()->limit(8)->get();
                @endphp
                @if ($ev->isEmpty())<p class="empty" style="margin:0">Nothing yet.</p>@else
                    <ul class="tl">
                        @foreach ($ev as $e)
                            <li><div class="tl-top"><b>{{ \Illuminate\Support\Str::headline($e->event) }}</b><span>{{ Fmt::dateTime($e->created_at) }}</span></div><div class="tl-text">{{ $e->summary }}</div></li>
                        @endforeach
                    </ul>
                    <a href="{{ route('staff.customers.show', [$c, 'tab' => 'history']) }}">All history →</a>
                @endif
            </x-section>
        @endif

        @if (! $t5Line && $port)
            @include('staff.lines._port', ['line' => $l])
        @endif

        @include('staff.customers.profile._actions')

        @include('staff.customers.profile._family')

        @unless ($t5Line)
            @include('staff.lines._steps', ['line' => $l])
        @endunless

        @if ($l->t5_diff && ! $t5Line)
            <x-section title="Compared with Telgoo5" class="full">
                @if ($t5Down)<p class="err">Telgoo5 did not answer, so the line could not be compared: {{ $t5Down }}</p>@endif
                <div class="inline-form" style="flex-wrap:wrap;gap:8px">
                    <span>
                        @if ($l->t5_diff)
                            <span class="err" style="display:inline">Out of step with Telgoo5 ({{ \App\Http\Controllers\Staff\Telgoo5Controller::describe($l->t5_diff) }})</span>
                        @elseif ($l->t5_checked_at)
                            Matches Telgoo5 ({{ Fmt::dateTime($l->t5_checked_at) }})
                        @else
                            Not compared with Telgoo5 yet
                        @endif
                    </span>
                    <form method="post" action="{{ route('staff.lines.telgoo5.check', $l) }}">@csrf<button class="btn ghost sm" type="submit">Check with Telgoo5</button></form>
                    @if ($l->t5_diff && $admin)
                        <form method="post" action="{{ route('staff.lines.telgoo5.take', $l) }}" data-confirm="Put Telgoo5's values on this BSS line? Telgoo5 is not changed.">@csrf<button class="btn sm" type="submit">Take Telgoo5's values</button></form>
                    @endif
                    @if ($l->msisdn)<a class="btn ghost sm" href="{{ route('staff.telgoo5.lookup', ['q' => $l->msisdn]) }}">Telgoo5 view</a>@endif
                </div>
            </x-section>
        @endif
    </div>
@endif
