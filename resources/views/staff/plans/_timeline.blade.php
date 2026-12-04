{{-- A prepaid line that is not renewed (decision 35). $life: Plan::lifecycle() shape [key => [value, own]]. --}}
@php
    $G = $life['grace_days']; $R = $life['number_retention_days']; $F = $life['reactivation_fee_cents'];
    $own = fn ($x) => ! empty($showOwn) && $x['own'] ? ' (this plan)' : '';
@endphp
<ol class="timeline">
    <li><b>Plan expires</b><span>not renewed{{ ($life['reminder_days']['value'] ?? 0) ? ' · reminder '.$life['reminder_days']['value'].' days before'.$own($life['reminder_days']) : '' }}</span></li>
    <li><b>{{ $G['value'] }} {{ $G['value'] === 1 ? 'day' : 'days' }} grace</b><span>line suspended, a top-up brings it back{{ $own($G) }}</span></li>
    <li><b>Deactivated</b><span>after the grace period</span></li>
    <li><b>{{ $R['value'] }} {{ $R['value'] === 1 ? 'day' : 'days' }} to reactivate</b><span>same number, fee {{ Fmt::money($F['value']) }}{{ $own($R) }}{{ $F['own'] && ! $R['own'] ? $own($F) : '' }}</span></li>
    <li><b>Number released</b><span>can no longer be reactivated</span></li>
</ol>
