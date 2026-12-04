@extends('layouts.staff')
@section('title', 'Settings: '.$title)
@section('content')
    <x-head :title="$title" lead="Settings take effect at once. Every change needs a reason and is kept in the history below.">
        <x-slot:tabs>@foreach (\App\Support\SettingsRegistry::GROUPS as $g => $t)<x-tab :href="route('staff.settings', $g)" :on="$g === $group">{{ $t }}</x-tab>@endforeach</x-slot:tabs>
    </x-head>

    @if ($group === 'plans')
        @php
            $G = $values['plans.grace_days'];
            $R = $values['plans.number_retention_days'];
        @endphp
        <x-section title="A prepaid line that is not renewed" lead="From these settings. A plan can set its own grace period.">
            <ol class="timeline">
                <li><b>Plan expires</b><span>not renewed</span></li>
                <li><b>{{ $G }} {{ $G === 1 ? 'day' : 'days' }} grace</b><span>line suspended, a top-up brings it back</span></li>
                <li><b>Deactivated</b><span>after the grace period</span></li>
                <li><b>{{ $R }} {{ $R === 1 ? 'day' : 'days' }} to reactivate</b><span>same number, fee {{ Fmt::money($values['plans.reactivation_fee_cents']) }}</span></li>
                <li><b>Number released</b><span>can no longer be reactivated</span></li>
            </ol>
        </x-section>
    @endif

    <x-section>
        <form method="post" action="{{ route('staff.settings.save', $group) }}">
            @csrf
            <div class="settings-list">
                @foreach ($settings as $key => $def)
                    @php([$g, $label, $type, $default, $min, $max, $help] = $def)
                    @php($field = str_replace('.', '__', $key))
                    <div class="setting">
                        <div class="setting-text">
                            <label for="{{ $field }}">{{ $label }}</label>
                            <div class="hint">{{ $help }} Default {{ match ($type) { 'choice' => $def[7][$default] ?? $default, 'money' => Fmt::money($default), default => $default } }}{{ $type === 'int' ? ", from {$min} to {$max}" : '' }}.</div>
                        </div>
                        <div class="setting-input">
                            @if ($type === 'choice')
                                <select id="{{ $field }}" name="{{ $field }}">@foreach ($def[7] as $v => $l)<option value="{{ $v }}" @selected(old($field, $values[$key]) === $v)>{{ $l }}</option>@endforeach</select>
                            @elseif ($type === 'bool')
                                <div class="checks"><label><input type="checkbox" id="{{ $field }}" name="{{ $field }}" value="1" @checked($values[$key])> On</label></div>
                            @elseif ($type === 'money')
                                <input id="{{ $field }}" type="text" inputmode="decimal" name="{{ $field }}" value="{{ old($field, number_format($values[$key] / 100, 2, '.', '')) }}">
                            @else
                                <input id="{{ $field }}" type="text" inputmode="numeric" name="{{ $field }}" value="{{ old($field, $values[$key]) }}">
                            @endif
                            @error($field)<div class="err">{{ $message }}</div>@enderror
                        </div>
                    </div>
                @endforeach
            </div>
            <div class="form-foot"><x-reason placeholder="e.g. owner's decision, Dec 4" /><button class="btn" type="submit">Save</button></div>
        </form>
    </x-section>

    <x-section title="History" flush>
        @if ($history->isEmpty())
            <p class="empty">No changes yet: all settings are at their defaults.</p>
        @else
            <div class="table-scroll"><table>
                <thead><tr><th>When (UTC)</th><th>Setting</th><th>From</th><th>To</th><th>By</th><th>Reason</th></tr></thead>
                <tbody>
                @foreach ($history as $h)
                    <tr><td>{{ Fmt::dateTime($h->created_at) }}</td><td>{{ $settings[$h->key][1] ?? $h->key }}</td>
                        <td>{{ json_encode($h->old_value) }}</td><td><b>{{ json_encode($h->new_value) }}</b></td>
                        <td>{{ $h->by }}</td><td class="wrap">{{ $h->reason }}</td></tr>
                @endforeach
                </tbody>
            </table></div>
        @endif
    </x-section>
@endsection
