{{-- A line that is not renewed / not paid (decision 35). $life: Plan::lifecycle() shape [key => [value, own]]; $kind: prepaid | postpaid. --}}
@php
    $kind ??= isset($life['suspended_days']) ? 'postpaid' : 'prepaid';
    $G = $life['grace_days']; $R = $life['number_retention_days']; $F = $life['reactivation_fee_cents'];
    $own = fn ($x) => ! empty($showOwn) && $x['own'] ? ' (this plan)' : '';
    $days = fn ($n) => $n.' '.($n === 1 ? 'day' : 'days');
@endphp
<ol @class(['timeline', 'six' => $kind === 'postpaid'])>
    @if ($kind === 'postpaid')
        <li><b>Bill due</b><span>not paid</span></li>
        <li><b>{{ $days($G['value']) }} grace</b><span>line keeps working{{ $own($G) }}</span></li>
        <li><b>{{ $days($life['suspended_days']['value']) }} suspended</b><span>a payment brings it back</span></li>
    @else
        <li><b>Plan expires</b><span>not renewed</span></li>
        <li><b>{{ $days($G['value']) }} grace</b><span>line suspended, a top-up brings it back{{ $own($G) }}</span></li>
    @endif
    <li><b>Deactivated</b><span>after the {{ $kind === 'postpaid' ? 'suspension' : 'grace period' }}</span></li>
    <li><b>{{ $days($R['value']) }} to reactivate</b><span>same number, fee {{ Fmt::money($F['value']) }}{{ $own($R) }}{{ $F['own'] && ! $R['own'] ? $own($F) : '' }}</span></li>
    <li><b>Number released</b><span>can no longer be reactivated</span></li>
</ol>
