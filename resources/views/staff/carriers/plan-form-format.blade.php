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
    <x-head :title="$plan->exists ? 'Plan '.$plan->code.($plan->name ? ' · '.$plan->name : '') : 'Add a plan'" :status="$plan->exists ? $plan->status : null"
        :back="route('staff.carriers.plans', $carrier)" :back-label="$carrier->name.' plans'"
        :lead="$carrier->name.'\'s plan set-up, with '.$carrier->name.'\'s own fields. Not shown to dealers or customers.'" />
    @if ($plan->exists && ($plan->raw['format'] ?? null) !== $format->id())
        <div class="msg bad">This plan was entered before {{ $carrier->name }}'s format was added: fill in the fields below and save.</div>
    @endif
    @if ($errors->any())<div class="msg bad">Please check the fields marked below.</div>@endif

    @if ($plan->exists && ($plan->raw['format'] ?? null) === $format->id())
        @php
            $PF = \App\Carriers\PlanFormats\PlanFormats::class;
            $shown = [];
            foreach ($fields as $k => $d) {
                if (! array_key_exists($k, $values) || $d[2] === 'switch' || $d[2] === 'throttles') { continue; }
                $shown[$d[0]][$d[1]] = $PF::display($format, $k, $values[$k]) ?: '–';
            }
            $on = collect($fields)->filter(fn ($d, $k) => $d[2] === 'switch' && ! empty($values[$k]))->map(fn ($d) => $d[1])->values();
        @endphp
        <x-section :title="'As '.$carrier->name.' has it'" :lead="'The plan\'s settings at '.$carrier->name.', read only. Change them under Edit below.'">
            @foreach ($shown as $title => $items)
                <div class="block-label" @if (! $loop->first) style="margin-top:16px" @endif>{{ $title }}</div>
                <x-facts cols="2" :items="$items" />
            @endforeach
            <div class="block-label" style="margin-top:16px">Throttles</div>
            <p style="margin:0">{{ $PF::display($format, 'throttles', $values['throttles'] ?? []) }}</p>
            <div class="block-label" style="margin-top:16px">Switched on</div>
            @if ($on->isEmpty())<p class="empty" style="margin:0">None.</p>@else<div class="tags">@foreach ($on as $t)<span class="tag">{{ $t }}</span>@endforeach</div>@endif
        </x-section>

        <x-section title="EcoMobile plans on it" :lead="$usedBy->isEmpty() ? 'No EcoMobile plan uses this carrier plan yet.' : null">
            @if ($usedBy->isNotEmpty())<div class="tags">@foreach ($usedBy as $ep)<a class="tag" href="{{ route('staff.plans.show', $ep) }}">{{ $ep->code }} · {{ $ep->name }}</a>@endforeach</div>@endif
        </x-section>
    @endif

    @if ($plan->exists && ($plan->raw['format'] ?? null) === $format->id())
        @php
            $bc = $plan->billingCode;
            $mb = fn ($v) => $v === null ? 'Not set' : number_format($v).' MB';
            $labels = ['billing_code_id' => 'Billing code', 'data_mb' => 'Total data', 'high_speed_mb' => 'High-speed data', 'talk_minutes' => 'Talk', 'texts' => 'Texts',
                'validity_days' => 'Days', 'hotspot_mb' => 'Hotspot', 'international' => 'International', 'balances_at_renewal' => 'Balances at renewal'];
            $show = fn ($k, $v) => match (true) {
                $k === 'billing_code_id' => $bc ? $bc->code.' ('.$bc->name.(($m = $bc->costOn()) !== null ? ', '.Fmt::money($m).' a month' : '').')' : 'Not set',
                in_array($k, ['data_mb', 'high_speed_mb', 'hotspot_mb'], true) => $mb($v),
                $v === null => 'Not set',
                $k === 'talk_minutes' => number_format($v).' minutes',
                is_bool($v) => $v ? 'Yes' : 'No',
                $k === 'balances_at_renewal' => ucfirst(Fmt::label($v)),
                default => is_int($v) ? number_format($v) : (string) $v,
            };
            $read = [];
            foreach ($format->explain() as $k => $from) { $read[$labels[$k] ?? $k] = new \Illuminate\Support\HtmlString(e($show($k, $plan->$k)).' <span class="muted small">· from '.e($from).'</span>'); }
        @endphp
        <x-section title="How the BSS reads it" :lead="'Worked out from '.$carrier->name.'\'s fields when the plan is saved. EcoMobile plans and the checks use these.'">
            <x-facts cols="2" :items="$read" />
        </x-section>
    @endif

    @php
        $editOpen = ! $plan->exists || $errors->any() || ($plan->raw['format'] ?? null) !== $format->id();
    @endphp
    <details class="edit-block" @if ($editOpen) open @endif>
    <summary class="edit-summary">{{ $plan->exists ? 'Edit '.$carrier->name.' settings' : 'Plan set-up' }}</summary>
    <form method="post" action="{{ $plan->exists ? route('staff.carriers.plans.update', [$carrier, $plan]) : route('staff.carriers.plans.create', $carrier) }}">
        @csrf
        @foreach ($sections as $title => $defs)
            <x-section :title="$title" :lead="$title === 'Throttles' ? $defs['throttles'][5] : null">
                @if ($title === 'Throttles')
                    @php
                        $speeds = $defs['throttles'][3];
                    @endphp
                    @foreach ($throttles as $i => $t)
                        <div class="form-grid" style="margin-bottom:10px">
                            <div class="field"><label>Speed</label><select name="v[throttles][{{ $i }}][speed]"><option value=""></option>@foreach ($speeds as $sk => $sl)<option value="{{ $sk }}" @selected(($t['speed'] ?? '') === $sk)>{{ $sl }}</option>@endforeach</select>@error("v.throttles.$i.speed")<div class="err">{{ $message }}</div>@enderror</div>
                            <div class="field"><label>Threshold (MB)</label><input type="text" inputmode="numeric" name="v[throttles][{{ $i }}][threshold]" value="{{ $t['threshold'] ?? '' }}">@error("v.throttles.$i.threshold")<div class="err">{{ $message }}</div>@enderror</div>
                        </div>
                    @endforeach
                    <p class="hint">Save to get more empty rows.</p>
                @else
                    @php
                        $switches = array_filter($defs, fn ($d) => $d[2] === 'switch');
                    @endphp
                    <div class="form-grid">
                        @foreach ($defs as $k => [$sec, $label, $type, $options, $required])
                            @continue($type === 'switch')
                            <div @class(['field', 'span2' => $type === 'billing_code'])>
                                <label>{{ $label }}@if ($required) <span class="muted">*</span>@endif</label>
                                @if ($type === 'billing_code')
                                    <select name="v[{{ $k }}]"><option value=""></option>@foreach ($options as $ok => $ol)<option value="{{ $ok }}" @selected($val($k) === $ok)>{{ $ol }}</option>@endforeach</select>
                                    @if (! $options)<div class="err">No billing codes yet: <a href="{{ route('staff.carriers.billing-codes', $carrier) }}">add them first</a>.</div>@endif
                                @elseif ($type === 'choice')
                                    <select name="v[{{ $k }}]"><option value=""></option>@foreach ($options as $ok => $ol)<option value="{{ $ok }}" @selected($val($k) === $ok)>{{ $ol }}</option>@endforeach</select>
                                @elseif ($type === 'bool')
                                    <select name="v[{{ $k }}]"><option value="0" @selected(! $val($k))>No</option><option value="1" @selected((bool) $val($k))>Yes</option></select>
                                @elseif ($type === 'textarea')
                                    <textarea name="v[{{ $k }}]" rows="2">{{ $val($k) }}</textarea>
                                @else
                                    <input type="text" name="v[{{ $k }}]" value="{{ $val($k) }}" @if (in_array($type, ['int', 'money'], true)) inputmode="{{ $type === 'int' ? 'numeric' : 'decimal' }}" @endif @if ($k === $format->codeField()) maxlength="60" @endif>
                                @endif
                                @if (! empty($fields[$k][5]))<div class="hint">{{ $fields[$k][5] }}</div>@endif
                                @error("v.$k")<div class="err">{{ $message }}</div>@enderror
                            </div>
                        @endforeach
                    </div>
                    @if ($switches)
                        <div class="checks grid-checks" style="margin-top:16px">
                            @foreach ($switches as $k => [, $label])
                                <label><input type="checkbox" name="v[{{ $k }}]" value="1" @checked((bool) $val($k))> {{ $label }}</label>
                            @endforeach
                        </div>
                    @endif
                @endif
            </x-section>
        @endforeach

        <x-section title="In the BSS">
            <div class="form-grid">
                <div class="field"><label>Status</label><select name="status">@foreach (\App\Models\CarrierPlan::STATUSES as $s)<option value="{{ $s }}" @selected(old('status', $plan->status) === $s)>{{ ucfirst($s) }}</option>@endforeach</select></div>
                <div class="field"><label>Area limits</label><input type="text" name="area_limits" value="{{ old('area_limits', $plan->area_limits) }}" maxlength="255"></div>
                <div class="field wide checks">@foreach (['esim_allowed' => 'eSIM allowed', 'byod_allowed' => 'BYOD allowed', 'pool_capable' => 'Can pool (family)'] as $k => $l)<label><input type="checkbox" name="{{ $k }}" value="1" @checked(old($k, $plan->$k))> {{ $l }}</label>@endforeach</div>
                <div class="field wide"><label>Notes</label><textarea name="notes" rows="2">{{ old('notes', $plan->notes) }}</textarea></div>
            </div>
            <div class="form-foot"><button class="btn" type="submit">Save plan</button></div>
        </x-section>
    </form>
    </details>

    @if ($format->costPerLine())
        <x-section title="Wholesale cost"><p class="empty" style="margin:0">{{ $carrier->name }}'s cost is per line, through the line's billing code, not per plan: see <a href="{{ route('staff.carriers.billing-codes', $carrier) }}">billing codes</a>.</p></x-section>
    @else
        @include('staff.carriers._cost')
    @endif
@endsection
