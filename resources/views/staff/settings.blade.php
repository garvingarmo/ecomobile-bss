@extends('layouts.staff')
@section('title', 'Settings: '.$title)
@section('content')
    <x-head :title="$title" lead="Settings take effect at once. Every change needs a reason and is kept in the history below.">
        <x-slot:tabs>@foreach (\App\Support\SettingsRegistry::GROUPS as $g => $t)<x-tab :href="route('staff.settings', $g)" :on="$g === $group">{{ $t }}</x-tab>@endforeach</x-slot:tabs>
    </x-head>


    <form method="post" action="{{ route('staff.settings.save', $group) }}">
        @csrf
        @foreach (\App\Support\SettingsRegistry::sections($group) as $sectionTitle => $section)
            @php
                [$sectionLead, $keys] = $section;
            @endphp
            <x-section :title="count(\App\Support\SettingsRegistry::sections($group)) > 1 ? $sectionTitle : null" :lead="$sectionLead">
                @if (in_array($section[2] ?? null, ['prepaid', 'postpaid'], true))
                    @php
                        $kind = $section[2];
                        $prefix = $kind === 'postpaid' ? 'plans.postpaid.' : 'plans.';
                        $life = collect($kind === 'postpaid' ? ['grace_days', 'suspended_days', 'number_retention_days', 'reactivation_fee_cents'] : ['grace_days', 'number_retention_days', 'reactivation_fee_cents'])
                            ->mapWithKeys(fn ($k) => [$k => ['value' => (int) $values[$prefix.$k], 'own' => false]])->all();
                    @endphp
                @endif
                <div class="settings-list">
                @foreach ($keys as $key)
                    @php
                        $def = $settings[$key];
                        [$g, $label, $type, $default, $min, $max, $help] = $def;
                        $field = str_replace('.', '__', $key);
                    @endphp
                    @if (in_array($section[2] ?? null, ['prepaid', 'postpaid'], true) && $loop->index === 1)
                        <div class="setting-timeline">@include('staff.plans._timeline', ['life' => $life, 'kind' => $kind])</div>
                    @endif
                    <div class="setting">
                        <div class="setting-text">
                            <label for="{{ $field }}">{{ $label }}</label>
                            <div class="hint">{{ $help }} Default {{ match ($type) { 'choice' => $def[7][$default] ?? $default, 'money' => Fmt::money($default), 'bool' => ($default ? 'on' : 'off'), default => $default } }}{{ $type === 'int' ? ", from {$min} to {$max}" : '' }}.</div>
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
            </x-section>
        @endforeach
        <x-section>
            <div class="form-foot" style="margin:0;padding:0;border:0"><x-reason placeholder="e.g. owner's decision, Dec 4" /><button class="btn" type="submit">Save</button></div>
        </x-section>
    </form>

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
