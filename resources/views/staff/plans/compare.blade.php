@extends('layouts.staff')
@section('title', 'Compare plans')
@section('content')
    <x-head title="Compare plans" :back="route('staff.plans')" back-label="Plans" />
    @php
        $plans = $rows->pluck('plan');
        $line = fn ($fn) => $rows->map($fn)->all();
        $facts = [
            'Status' => $line(fn ($r) => Fmt::badge($r['plan']->status)),
            'Price' => $line(fn ($r) => $r['price'] ? Fmt::money($r['price']['price']).' / '.($r['plan']->cycle_type === 'month' ? 'month' : $r['plan']->cycle_days.' days') : '–'),
            'One-time fees' => $line(fn ($r) => $r['price'] ? Fmt::money($r['price']['activation_fee']).' activation · '.Fmt::money($r['price']['sim_fee']).' SIM' : '–'),
            'Talk' => $line(fn ($r) => $r['plan']->unlimited_talk ? 'Unlimited' : Fmt::number($r['plan']->talk_minutes).' minutes'),
            'Text' => $line(fn ($r) => $r['plan']->unlimited_text ? 'Unlimited' : Fmt::number($r['plan']->texts).' texts'),
            'High-speed data' => $line(fn ($r) => $r['plan']->unlimited_data ? 'Unlimited' : Fmt::data($r['plan']->high_speed_mb ?? $r['plan']->data_mb)),
            'After high speed' => $line(fn ($r) => $r['plan']->after_high_speed ?: '–'),
            'Hotspot' => $line(fn ($r) => $r['plan']->hotspot_mb === null ? 'Not limited' : ($r['plan']->hotspot_mb === 0 ? 'None' : Fmt::data($r['plan']->hotspot_mb))),
            'Sold in' => $line(fn ($r) => implode(', ', array_map(fn ($c) => \App\Models\Plan::CHANNELS[$c] ?? $c, $r['plan']->channels ?? [])) ?: '–'),
            'Carrier' => $line(fn ($r) => $r['mappings']->map(fn ($m) => $m->carrier->name.' '.$m->carrierPlan->code.($m->carrierPlan->billingCode ? ' ('.$m->carrierPlan->billingCode->code.')' : ''))->implode(', ') ?: '–'),
            'Wholesale a month' => $line(fn ($r) => Fmt::money($r['wholesale'])),
            'Margin a month' => $line(fn ($r) => Fmt::money($r['margin'])),
            'Checks' => $line(fn ($r) => count($r['problems']) + count($r['warnings']) ? count($r['problems']).' to fix, '.count($r['warnings']).' to check' : 'OK'),
        ];
    @endphp
    <x-section title="As customers see them">
        <div class="preview-wrap">
            @foreach ($rows as $r)
                @include('staff.plans._preview', ['plan' => $r['plan'], 'price' => $r['price']])
            @endforeach
        </div>
    </x-section>
    <x-section title="Side by side" flush>
        <div class="table-scroll"><table class="compare">
            <thead><tr><th></th>@foreach ($plans as $p)<th><a href="{{ route('staff.plans.show', $p) }}">{{ $p->name }}</a><span class="sub code">{{ $p->code }}</span></th>@endforeach</tr></thead>
            <tbody>
            @foreach ($facts as $label => $values)
                <tr><th scope="row">{{ $label }}</th>@foreach ($values as $v)<td class="wrap">{{ $v }}</td>@endforeach</tr>
            @endforeach
            </tbody>
        </table></div>
    </x-section>
@endsection
