{{-- What the carrier says about a phone (QueryDevice): Lines tab phone check and Inventory → Device check. Expects $dv. --}}
@php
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
