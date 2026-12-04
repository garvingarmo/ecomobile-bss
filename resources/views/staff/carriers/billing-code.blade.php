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
    @endphp
    <x-section title="Rules" :lead="'As data, for cost estimates and the weekly review. '.$carrier->name.'\'s own wording is below.'">
        <div class="table-scroll" style="border:1px solid var(--line);border-radius:10px"><table>
            <thead><tr><th>Service</th><th>How it is charged</th><th>Detail</th></tr></thead>
            <tbody>
            @foreach ($C::SERVICES as $k => $s)
                <tr><td><b>{{ $s['label'] }}</b></td><td>{{ $code->{$k.'_mode'} ? $C::MODES[$code->{$k.'_mode'}] : 'Not set' }}</td><td class="wrap">{{ $code->describe($k) }}</td></tr>
            @endforeach
            @if ($code->sharedServices())
                <tr><td><b>Shared allowance</b></td><td>{{ $code->sharedLabel() }}</td><td class="wrap">{{ $code->describeShared() }}</td></tr>
            @endif
            </tbody>
        </table></div>
        <x-facts cols="2" :items="array_filter([
            'Lines' => $code->pooled ? 'Pooled: lines on this code share the allowance' : 'Per line: each line has its own allowance',
            'Monthly rate' => Fmt::money($code->costOn()).' per line',
            'Minimum ARPU' => $code->min_arpu_cents !== null ? Fmt::money($code->min_arpu_cents).' average across lines' : null,
        ], fn ($v) => $v !== null)" style="margin-top:16px" />
        @if ($code->tiers)
            <div class="block-label" style="margin-top:16px">Tiers (EcoMobile chooses)</div>
            <div class="table-scroll" style="border:1px solid var(--line);border-radius:10px"><table>
                <thead><tr><th class="num">{{ $code->tiersOn() === 'shared' ? 'Shared units' : 'Data' }}</th><th class="num">Per month</th><th class="num">Overage</th></tr></thead>
                <tbody>@foreach ($code->tiers as $t)<tr><td class="num">{{ $code->tiersOn() === 'shared' ? number_format($t['units']) : Fmt::data($t['units']) }}</td><td class="num">{{ Fmt::money($t['mrc_cents']) }}</td><td class="num">{{ $C::rate($t['overage_micros'] ?? null) }}</td></tr>@endforeach</tbody>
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
                </div>
                <div class="block-label" style="margin-top:16px">Voice, text and data</div>
                <p class="hint" style="margin:0 0 10px">Included amount: what a line gets before the rate applies. Pay per use: the rate from the first minute, text or MB. Shared allowance: counted together with the other shared services (e.g. MB + minutes as units).</p>
                <div class="table-scroll" style="border:1px solid var(--line);border-radius:10px"><table>
                    <thead><tr><th>Service</th><th>How it is charged</th><th>Included</th><th>Rate ($ each)</th></tr></thead>
                    <tbody>
                    @foreach ($C::SERVICES as $k => $sv)
                        <tr>
                            <td><b>{{ $sv['label'] }}</b></td>
                            <td><select name="{{ $k }}_mode" aria-label="{{ $sv['label'] }}: how it is charged"><option value="">Not set</option>@foreach ($C::MODES as $m => $l)<option value="{{ $m }}" @selected(old($k.'_mode', $code->{$k.'_mode'}) === $m)>{{ $l }}</option>@endforeach</select></td>
                            <td><input type="text" inputmode="numeric" name="{{ $k }}_included" value="{{ old($k.'_included', $code->{$k.'_included'}) }}" placeholder="{{ $sv['many'] }}" aria-label="{{ $sv['label'] }} included ({{ $sv['many'] }})" style="min-width:90px"></td>
                            <td><input type="text" inputmode="decimal" name="rate_{{ ['talk' => 'minute', 'text' => 'text', 'data' => 'mb'][$k] }}" value="{{ old('rate_'.['talk' => 'minute', 'text' => 'text', 'data' => 'mb'][$k], $r($code->{$sv['rate']})) }}" placeholder="per {{ $sv['one'] }}" aria-label="{{ $sv['label'] }} rate per {{ $sv['one'] }}" style="min-width:90px"></td>
                        </tr>
                    @endforeach
                    </tbody>
                </table></div>
                <div class="form-grid" style="margin-top:16px">
                    <div class="field"><label>Shared allowance (units per line)</label><input type="text" inputmode="numeric" name="shared_units" value="{{ old('shared_units', $code->shared_units) }}"><span class="hint">For services set to Shared allowance</span></div>
                    <div class="field"><label>Shared overage ($ per unit)</label><input type="text" inputmode="decimal" name="shared_overage" value="{{ old('shared_overage', $r($code->shared_overage_micros)) }}"></div>
                    <div class="field"><label>Minimum ARPU ($)</label><input type="text" inputmode="decimal" name="min_arpu" value="{{ old('min_arpu', $code->min_arpu_cents === null ? '' : number_format($code->min_arpu_cents / 100, 2, '.', '')) }}"></div>
                    <div class="field wide checks"><label><input type="checkbox" name="pooled" value="1" @checked(old('pooled', $code->pooled))> Pooled: the lines on this code share their allowances</label></div>
                    <div class="field wide"><label>Rules in {{ $carrier->name }}'s words</label><textarea name="rules" rows="3">{{ old('rules', $code->rules) }}</textarea></div>
                </div>
                <div class="form-foot"><button class="btn" type="submit">Save</button></div>
            </form>
        </x-section>
    @endif
@endsection
