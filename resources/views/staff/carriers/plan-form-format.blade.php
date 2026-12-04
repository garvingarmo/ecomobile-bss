@extends('layouts.staff')
@section('title', ($plan->exists ? $plan->code : 'New plan').' · '.$carrier->name)
@section('content')
    @php
        $sections = [];
        foreach ($fields as $k => $d) { $sections[$d[0]][$k] = $d; }
        $val = fn ($k) => old("v.$k", $values[$k] ?? null);
        $throttles = old('v.throttles', $values['throttles'] ?? []);
        $throttles = array_values(array_merge(is_array($throttles) ? $throttles : [], [['speed' => '', 'threshold' => ''], ['speed' => '', 'threshold' => '']]));
    @endphp
    <p class="small"><a href="{{ route('staff.carriers.plans', $carrier) }}">← {{ $carrier->name }} plans</a></p>
    <h1>{{ $plan->exists ? 'Plan '.$plan->code : 'Add a plan' }}</h1>
    <p class="lead">{{ $carrier->name }}'s plan set-up, with {{ $carrier->name }}'s own fields. Not shown to dealers or customers.</p>
    @if ($plan->exists && ($plan->raw['format'] ?? null) !== $format->id())
        <div class="msg bad">This plan was entered before {{ $carrier->name }}'s format was added: fill in the fields below and save.</div>
    @endif
    @if ($errors->any())<div class="msg bad">Please check the fields marked below.</div>@endif

    <form method="post" action="{{ $plan->exists ? route('staff.carriers.plans.update', [$carrier, $plan]) : route('staff.carriers.plans.create', $carrier) }}" class="stack" style="max-width:none">
        @csrf
        @foreach ($sections as $title => $defs)
            <div class="card">
                <h2>{{ $title }}</h2>
                @if ($title === 'Throttles')
                    @php [, , , $speeds, , $help] = $defs['throttles']; @endphp
                    <p class="small muted">{{ $help }}</p>
                    @foreach ($throttles as $i => $t)
                        <div class="grid" style="margin-bottom:8px">
                            <div><label>Speed</label><select name="v[throttles][{{ $i }}][speed]"><option value=""></option>@foreach ($speeds as $sk => $sl)<option value="{{ $sk }}" @selected(($t['speed'] ?? '') === $sk)>{{ $sl }}</option>@endforeach</select>@error("v.throttles.$i.speed")<div class="err">{{ $message }}</div>@enderror</div>
                            <div><label>Threshold (MB)</label><input type="text" inputmode="numeric" name="v[throttles][{{ $i }}][threshold]" value="{{ $t['threshold'] ?? '' }}">@error("v.throttles.$i.threshold")<div class="err">{{ $message }}</div>@enderror</div>
                        </div>
                    @endforeach
                    <p class="small muted">Save to get more empty rows.</p>
                @else
                    @php $switches = array_filter($defs, fn ($d) => $d[2] === 'switch'); @endphp
                    <div class="grid" style="margin:0">
                        @foreach ($defs as $k => [$sec, $label, $type, $options, $required])
                            @continue($type === 'switch')
                            <div>
                                <label>{{ $label }}@if ($required) <span class="muted">*</span>@endif</label>
                                @if ($type === 'billing_code')
                                    <select name="v[{{ $k }}]"><option value=""></option>@foreach ($options as $ok => $ol)<option value="{{ $ok }}" @selected($val($k) === $ok)>{{ $ol }}</option>@endforeach</select>
                                    @if (! $options)<div class="small err">No billing codes yet: <a href="{{ route('staff.carriers.billing-codes', $carrier) }}">add them first</a>.</div>@endif
                                @elseif ($type === 'choice')
                                    <select name="v[{{ $k }}]"><option value=""></option>@foreach ($options as $ok => $ol)<option value="{{ $ok }}" @selected($val($k) === $ok)>{{ $ol }}</option>@endforeach</select>
                                @elseif ($type === 'bool')
                                    <select name="v[{{ $k }}]"><option value="0" @selected(! $val($k))>No</option><option value="1" @selected((bool) $val($k))>Yes</option></select>
                                @elseif ($type === 'textarea')
                                    <textarea name="v[{{ $k }}]" rows="2">{{ $val($k) }}</textarea>
                                @else
                                    <input type="text" name="v[{{ $k }}]" value="{{ $val($k) }}" @if (in_array($type, ['int', 'money'], true)) inputmode="{{ $type === 'int' ? 'numeric' : 'decimal' }}" @endif @if ($k === $format->codeField()) maxlength="60" @endif>
                                @endif
                                @if (! empty($fields[$k][5]))<div class="small muted">{{ $fields[$k][5] }}</div>@endif
                                @error("v.$k")<div class="err">{{ $message }}</div>@enderror
                            </div>
                        @endforeach
                    </div>
                    @if ($switches)
                        <div class="actions" style="margin-top:14px">
                            @foreach ($switches as $k => [, $label])
                                <label style="font-weight:400"><input type="checkbox" name="v[{{ $k }}]" value="1" @checked((bool) $val($k))> {{ $label }}</label>
                            @endforeach
                        </div>
                    @endif
                @endif
            </div>
        @endforeach

        <div class="card">
            <h2>In the BSS</h2>
            <div class="grid" style="margin:0">
                <div><label>Status</label><select name="status">@foreach (\App\Models\CarrierPlan::STATUSES as $s)<option value="{{ $s }}" @selected(old('status', $plan->status) === $s)>{{ $s }}</option>@endforeach</select></div>
                <div><label>Area limits</label><input type="text" name="area_limits" value="{{ old('area_limits', $plan->area_limits) }}" maxlength="255"></div>
            </div>
            <div class="actions">
                @foreach (['esim_allowed' => 'eSIM allowed', 'byod_allowed' => 'BYOD allowed', 'pool_capable' => 'Can pool (family)'] as $k => $l)
                    <label style="font-weight:400"><input type="checkbox" name="{{ $k }}" value="1" @checked(old($k, $plan->$k))> {{ $l }}</label>
                @endforeach
            </div>
            <div><label>Notes</label><textarea name="notes" rows="2">{{ old('notes', $plan->notes) }}</textarea></div>
            <div class="actions"><button class="btn" type="submit">Save plan</button></div>
        </div>
    </form>

    @if ($plan->exists && ($plan->raw['format'] ?? null) === $format->id())
        <div class="card">
            <h2>How the BSS reads it</h2>
            <p class="small muted">Worked out from {{ $carrier->name }}'s fields when the plan is saved. EcoMobile plans and the checks use these.</p>
            <div class="table-wrap"><table>
                <tbody>
                @php
                    $labels = ['billing_code_id' => 'Billing code', 'data_mb' => 'Total data', 'high_speed_mb' => 'High-speed data', 'talk_minutes' => 'Talk', 'texts' => 'Texts',
                        'validity_days' => 'Days', 'hotspot_mb' => 'Hotspot', 'international' => 'International', 'balances_at_renewal' => 'Balances at renewal'];
                    $bc = $plan->billingCode;
                    $show = fn ($k, $v) => match (true) {
                        $k === 'billing_code_id' => $bc ? $bc->code.' ('.$bc->name.(($m = $bc->costOn()) !== null ? ', $'.number_format($m / 100, 2).' a month' : '').')' : 'not set',
                        $v === null => 'not set',
                        in_array($k, ['data_mb', 'high_speed_mb', 'hotspot_mb'], true) => number_format($v).' MB',
                        $k === 'talk_minutes' => number_format($v).' minutes',
                        is_bool($v) => $v ? 'yes' : 'no',
                        $k === 'balances_at_renewal' => str_replace('_', ' ', $v),
                        default => is_int($v) ? number_format($v) : (string) $v,
                    };
                @endphp
                @foreach ($format->explain() as $k => $from)
                    <tr><th style="width:200px">{{ $labels[$k] ?? $k }}</th><td>{{ $show($k, $plan->$k) }}</td><td class="small muted">from {{ $from }}</td></tr>
                @endforeach
                </tbody>
            </table></div>
        </div>
    @endif

    @if ($format->costPerLine())
        <div class="card"><h2>Wholesale cost</h2><p class="small">{{ $carrier->name }}'s cost is per line, through the line's billing code, not per plan: see <a href="{{ route('staff.carriers.billing-codes', $carrier) }}">billing codes</a>.</p></div>
    @else
        @include('staff.carriers._cost')
    @endif
@endsection
