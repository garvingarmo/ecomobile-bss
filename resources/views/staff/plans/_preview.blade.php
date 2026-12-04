{{-- A plan as dealers and customers see it (portal, My Account): no carrier, no internal name. --}}
@php
    $taxIncluded = ($plan->tax_mode ?? \App\Support\Settings::get('plans.tax_display')) === 'included';
    $per = $plan->cycle_type === 'month' ? 'month' : $plan->cycle_days.' days';
@endphp
<div class="preview-card">
    @if ($plan->badge)<span class="preview-badge">{{ $plan->badge }}</span>@endif
    <div class="preview-name">{{ $plan->name }}</div>
    <div class="preview-price">{{ $price ? Fmt::money($price['price']) : 'No price' }}<span>/ {{ $per }}{{ $taxIncluded ? ', tax included' : ' + tax' }}</span></div>
    <div class="preview-allowance">{{ Fmt::allowance($plan) }}</div>
    @if ($plan->description)<p class="preview-desc">{{ $plan->description }}</p>@endif
    <ul class="preview-list">
        @if ($plan->hotspot_mb === 0)<li>No hotspot</li>@elseif ($plan->hotspot_mb)<li>Hotspot {{ Fmt::data($plan->hotspot_mb) }}</li>@endif
        @if ($plan->international)<li>International calling</li>@endif
        @if ($plan->esim_allowed || $plan->physical_allowed)<li>{{ collect(['eSIM' => $plan->esim_allowed, 'SIM card' => $plan->physical_allowed])->filter()->keys()->implode(' or ') }}</li>@endif
        @if ($price && ($price['activation_fee'] || $price['sim_fee']))<li>{{ collect(['Activation '.Fmt::money($price['activation_fee']) => $price['activation_fee'], 'SIM '.Fmt::money($price['sim_fee']) => $price['sim_fee']])->filter()->keys()->implode(' · ') }}</li>@endif
        @if ($plan->max_lines > 1)<li>Up to {{ $plan->max_lines }} lines</li>@endif
    </ul>
</div>
