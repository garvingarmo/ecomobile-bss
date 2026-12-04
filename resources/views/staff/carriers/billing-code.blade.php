@extends('layouts.staff')
@section('title', $code->code.' · '.$carrier->name)
@section('content')
    @php
        $admin = auth()->user()->hasRole('admin');
    @endphp
    <x-head :title="$code->code" :status="$code->status" :back="route('staff.carriers.billing-codes', $carrier)" :back-label="$carrier->name.' billing codes'">
        <x-slot:meta><span>Name <b>{{ $code->name }}</b></span><span>Per month <b>{{ Fmt::money($code->costOn()) }}</b></span><span>Plans on it <b>{{ $code->plans->pluck('code')->implode(', ') ?: 'none' }}</b></span></x-slot:meta>
    </x-head>
    @if ($errors->any())<div class="msg bad">{{ $errors->first() }}</div>@endif

    @php
        $C = \App\Models\CarrierBillingCode::class;
        $perUse = $code->rate_minute_micros !== null || $code->rate_text_micros !== null || $code->rate_mb_micros !== null;
    @endphp
    <x-section title="Rules" :lead="'As data, for cost estimates and the weekly review. '.$carrier->name.'\'s own wording is below.'">
        <x-facts cols="2" :items="array_filter([
            'Kind' => $perUse ? 'Pay per use' : ($code->pooled ? 'Pooled: lines on this code share the allowance' : 'Per line'),
            'Monthly rate' => Fmt::money($code->costOn()).' per line',
            'Counts' => $code->unit ? $C::UNITS[$code->unit] : null,
            'Included' => $code->included_units !== null ? number_format($code->included_units).($code->unit === 'mb' ? ' MB' : ' units').($code->pooled ? ' per line, pooled' : ' per line') : null,
            'Overage' => $code->overage_micros !== null ? $C::rate($code->overage_micros).' per '.($code->unit === 'mb' ? 'MB' : 'unit') : null,
            'Per minute' => $code->unlimited_talk ? 'Unlimited' : ($code->rate_minute_micros !== null ? $C::rate($code->rate_minute_micros) : null),
            'Per text' => $code->unlimited_text ? 'Unlimited' : ($code->rate_text_micros !== null ? $C::rate($code->rate_text_micros) : null),
            'Per MB' => $code->rate_mb_micros !== null ? $C::rate($code->rate_mb_micros) : null,
            'Minimum ARPU' => $code->min_arpu_cents !== null ? Fmt::money($code->min_arpu_cents).' average across lines on this code' : null,
        ], fn ($v) => $v !== null)" />
        @if ($code->tiers)
            <div class="block-label" style="margin-top:16px">Tiers (EcoMobile chooses)</div>
            <div class="table-scroll" style="border:1px solid var(--line);border-radius:10px"><table>
                <thead><tr><th class="num">Units</th><th class="num">Per month</th><th class="num">Overage</th></tr></thead>
                <tbody>@foreach ($code->tiers as $t)<tr><td class="num">{{ number_format($t['units']) }}{{ $code->unit === 'mb' ? ' MB' : '' }}</td><td class="num">{{ Fmt::money($t['mrc_cents']) }}</td><td class="num">{{ $C::rate($t['overage_micros'] ?? null) }}</td></tr>@endforeach</tbody>
            </table></div>
        @endif
        @if ($code->rules)<p class="hint" style="margin-top:14px;white-space:pre-line">{{ $carrier->name }}: {{ $code->rules }}</p>@endif
    </x-section>

    <x-section title="Estimate for a line" lead="What one line would cost on this code for a month's usage. For a pooled code, as if the pool averaged this usage.">
        <form method="get" action="{{ route('staff.carriers.billing-codes.show', [$carrier, $code]) }}">
            <div class="form-grid">
                <div class="field"><label>Minutes</label><input type="text" inputmode="numeric" name="minutes" value="{{ $use['minutes'] ?? '' }}" placeholder="0"></div>
                <div class="field"><label>Texts</label><input type="text" inputmode="numeric" name="texts" value="{{ $use['texts'] ?? '' }}" placeholder="0"></div>
                <div class="field"><label>Data (MB)</label><input type="text" inputmode="numeric" name="mb" value="{{ $use['mb'] ?? '' }}" placeholder="0"></div>
                <div class="field" style="align-self:end"><button class="btn ghost" type="submit">Estimate</button></div>
            </div>
        </form>
        @if ($estimate)
            <div class="msg ok" style="margin:14px 0 0"><b>{{ Fmt::money($estimate['cents']) }} a month</b> · {{ $estimate['detail'] }}</div>
        @endif
    </x-section>

    <x-section title="Rate history" lead="A new rate ends the current one the day before it starts." flush>
        @if ($code->costs->isEmpty())
            <p class="empty">No rate yet.</p>
        @else
            <div class="table-scroll"><table>
                <thead><tr><th>From</th><th>To</th><th class="num">Per month</th><th>Set by</th><th>Note</th></tr></thead>
                <tbody>
                @foreach ($code->costs as $k)
                    <tr><td>{{ Fmt::date($k->effective_from) }}</td><td>{{ $k->effective_to ? Fmt::date($k->effective_to) : 'Now' }}</td><td class="num">{{ Fmt::money($k->monthly_cents) }}</td><td>{{ $k->set_by }}</td><td class="wrap">{{ $k->note }}</td></tr>
                @endforeach
                </tbody>
            </table></div>
        @endif
        @if ($admin)
            <form method="post" action="{{ route('staff.carriers.billing-codes.cost', [$carrier, $code]) }}" style="padding:16px 18px 18px;border-top:1px solid var(--line)">
                @csrf
                <div class="form-grid">
                    <div class="field"><label>Per month ($)</label><input type="text" name="monthly" inputmode="decimal" required></div>
                    <div class="field"><label>From</label><input type="date" name="effective_from" value="{{ now()->toDateString() }}" required></div>
                    <div class="field"><label>Note</label><input type="text" name="note" placeholder="e.g. new rate sheet"></div>
                </div>
                <div class="form-foot"><button class="btn" type="submit">Set rate</button></div>
            </form>
        @endif
    </x-section>

    @if ($admin)
        <x-section title="Edit" lead="A code that a plan uses cannot be retired: give those plans another code first. Tiers are set in the billing code file.">
            <form method="post" action="{{ route('staff.carriers.billing-codes.update', [$carrier, $code]) }}">
                @csrf
                @php
                    $r = fn ($m) => $m === null ? '' : rtrim(rtrim(number_format($m / 1_000_000, 6, '.', ''), '0'), '.');
                @endphp
                <div class="form-grid">
                    <div class="field"><label>Code</label><input type="text" name="code" value="{{ old('code', $code->code) }}" maxlength="40"></div>
                    <div class="field"><label>Name</label><input type="text" name="name" value="{{ old('name', $code->name) }}" maxlength="100"></div>
                    <div class="field"><label>Status</label><select name="status">@foreach ($C::STATUSES as $s)<option value="{{ $s }}" @selected($code->status === $s)>{{ ucfirst($s) }}</option>@endforeach</select></div>
                    <div class="field"><label>Counts</label><select name="unit"><option value="">Nothing (pay per use)</option>@foreach ($C::UNITS as $k => $l)<option value="{{ $k }}" @selected($code->unit === $k)>{{ $l }}</option>@endforeach</select></div>
                    <div class="field"><label>Included per line</label><input type="text" inputmode="numeric" name="included_units" value="{{ old('included_units', $code->included_units) }}"></div>
                    <div class="field"><label>Overage ($ per unit)</label><input type="text" inputmode="decimal" name="overage" value="{{ old('overage', $r($code->overage_micros)) }}"></div>
                    <div class="field"><label>Per minute ($)</label><input type="text" inputmode="decimal" name="rate_minute" value="{{ old('rate_minute', $r($code->rate_minute_micros)) }}"></div>
                    <div class="field"><label>Per text ($)</label><input type="text" inputmode="decimal" name="rate_text" value="{{ old('rate_text', $r($code->rate_text_micros)) }}"></div>
                    <div class="field"><label>Per MB ($)</label><input type="text" inputmode="decimal" name="rate_mb" value="{{ old('rate_mb', $r($code->rate_mb_micros)) }}"></div>
                    <div class="field"><label>Minimum ARPU ($)</label><input type="text" inputmode="decimal" name="min_arpu" value="{{ old('min_arpu', $code->min_arpu_cents === null ? '' : number_format($code->min_arpu_cents / 100, 2, '.', '')) }}"></div>
                    <div class="field wide checks">@foreach (['pooled' => 'Pooled', 'unlimited_talk' => 'Unlimited talk', 'unlimited_text' => 'Unlimited text'] as $k => $l)<label><input type="checkbox" name="{{ $k }}" value="1" @checked($code->$k)> {{ $l }}</label>@endforeach</div>
                    <div class="field wide"><label>Rules in {{ $carrier->name }}'s words</label><textarea name="rules" rows="3">{{ old('rules', $code->rules) }}</textarea></div>
                </div>
                <div class="form-foot"><button class="btn" type="submit">Save</button></div>
            </form>
        </x-section>
    @endif
@endsection
