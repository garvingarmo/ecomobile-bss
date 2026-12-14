{{--
    The carrier's answer to a line change, shown inside the box that sent it (owner, Dec 14 2026: not at the top of the
    page). Expects $box (network, voicemail, device, number, cancel). The network lookup is shown as a panel.
--}}
@php
    $r = session('line_change');
@endphp
@if (is_array($r) && ($r['box'] ?? null) === $box && ($r['line'] ?? null) === $l->id)
    <div @class(['lc-result', 'bad' => $r['tone'] === 'bad']) role="status">
        <div class="lc-result-head">
            {!! Fmt::badge($r['tone'] === 'ok' ? 'ok' : 'bad', $r['tone'] === 'ok' ? 'Done' : 'Not done') !!}
            <span class="lc-result-text">{{ $r['text'] }}</span>
            <span class="muted lc-result-at">{{ \Illuminate\Support\Carbon::parse($r['at'])->format('g:i:s a') }}</span>
        </div>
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
