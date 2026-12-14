{{--
    The carrier's answer to a line change, shown inside the box that sent it (owner, Dec 14 2026: not at the top of the
    page), under the row or form that sent it. Expects $box (network, voicemail, device, number, cancel); $only (optional) limits it
    to those changes (e.g. ['hlr'] under the Look up row). The network lookup is shown as a panel.
--}}
@php
    $r = session('line_change');
@endphp
@if (is_array($r) && ($r['box'] ?? null) === $box && ($r['line'] ?? null) === $l->id && (empty($only) || in_array($r['change'] ?? null, $only, true)))
    <div @class(['lc-result', 'in-row' => ! empty($only), 'bad' => $r['tone'] === 'bad']) role="status">
        <div class="lc-result-head">
            {!! Fmt::badge($r['tone'] === 'ok' ? 'ok' : 'bad', $r['tone'] === 'ok' ? 'Done' : 'Not done') !!}
            <span class="lc-result-text">{{ $r['text'] }}</span>
            <span class="muted lc-result-at">{{ \Illuminate\Support\Carbon::parse($r['at'])->format('g:i:s a') }}</span>
        </div>
        @if (! empty($r['device']))
            @php
                $dv = $r['device'];
                $x = (array) ($dv['details'] ?? []);
                $yn = fn ($k) => isset($x[$k]) ? ucfirst(strtolower($x[$k])) : null;
            @endphp
            <x-facts :cols="2" :items="array_filter([
                'Phone' => $x['NAME'] ?? trim(($dv['make'] ?? '').' '.($dv['model'] ?? '')),
                'Compatibility' => isset($x['COMPATIBILITY']) ? ucfirst(strtolower($x['COMPATIBILITY'])) : (($dv['supported'] ?? false) ? 'Works on the network' : null),
                'Network technology' => $x['NETWORKTECHNOLOGY'] ?? ($dv['technology'] ?? null),
                'T-Mobile approved' => $yn('TMOBILEAPPROVED'),
                'VoLTE' => $yn('VOLTECOMPATIBLE'),
                '911 over VoLTE' => $yn('VOLTEEMERGENCYCALLING'),
                'Wi-Fi Calling' => $yn('WIFICOMPATIBLE') ?? $yn('VOWIFI'),
                'eSIM' => $yn('ESIM'),
                '5G (VoNR)' => $yn('VONRCOMPATIBLE'),
                'HD Voice' => $yn('HDVOICE'),
                'SIM size' => $yn('SIMSIZE'),
                'Device type' => $yn('DEVICETYPE'),
                'Operating system' => $x['OSNAME'] ?? null,
                'Year released' => $x['YEARRELEASED'] ?? null,
            ], fn ($v) => $v !== null && $v !== '')" />
            @if (! empty($x['BANDS']))
                <div class="lc-feat-label">Bands ({{ count(explode(',', $x['BANDS'])) }})</div>
                <div class="lc-feats">@foreach (explode(',', $x['BANDS']) as $band)<span class="pf-chip grey">{{ trim($band) }}</span>@endforeach</div>
            @endif
        @endif
        @if (! empty($r['hlr']))
            @php
                $h = $r['hlr'];
            @endphp
            <x-facts :cols="2" :items="[
                'SIM status' => $h['sim_status'] ?? null,
                'Phone (IMEI)' => $h['imei'] ?? 'Not seen by the network',
                'IMSI' => $h['imsi'] ?? null,
                'SIM' => $h['iccid'] ?? null,
            ]" />
            @if (! empty($h['features']))
                <div class="lc-feat-label">Features at the carrier ({{ count($h['features']) }})</div>
                <div class="lc-feats">@foreach ($h['features'] as $f)<span class="pf-chip grey">{{ $f }}</span>@endforeach</div>
            @endif
        @endif
    </div>
@endif
