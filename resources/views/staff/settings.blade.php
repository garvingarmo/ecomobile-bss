@extends('layouts.staff')
@section('title', 'Settings: '.$title)
@section('content')
    <div class="actions" style="margin-bottom:8px">@foreach (\App\Support\SettingsRegistry::GROUPS as $g => $t)<a class="btn {{ $g === $group ? '' : 'ghost' }}" style="min-height:36px;padding:0 12px" href="{{ route('staff.settings', $g) }}">{{ $t }}</a>@endforeach</div>
    <h1>Settings: {{ $title }}</h1>
    <p class="lead">Take effect at once. Every change needs a reason and is kept below.</p>
    <div class="card">
        <form method="post" action="{{ route('staff.settings.save', $group) }}" class="stack" style="max-width:720px">
            @csrf
            @foreach ($settings as $key => $def)
                @php([$g, $label, $type, $default, $min, $max, $help] = $def)
                @php($field = str_replace('.', '__', $key))
                <div>
                    <label for="{{ $field }}">{{ $label }}</label>
                    @if ($type === 'choice')
                        <select id="{{ $field }}" name="{{ $field }}" style="max-width:280px">@foreach ($def[7] as $v => $l)<option value="{{ $v }}" @selected(old($field, $values[$key]) === $v)>{{ $l }}</option>@endforeach</select>
                    @elseif ($type === 'bool')
                        <label style="font-weight:400"><input type="checkbox" id="{{ $field }}" name="{{ $field }}" value="1" @checked($values[$key])> On</label>
                    @else
                        <input id="{{ $field }}" type="text" inputmode="numeric" name="{{ $field }}" value="{{ old($field, $values[$key]) }}" style="max-width:160px">
                    @endif
                    <div class="hint">{{ $help }} Default {{ $type === 'choice' ? ($def[7][$default] ?? $default) : $default }}{{ $type === 'int' ? ", from {$min} to {$max}" : '' }}.</div>
                    @error($field)<div class="err">{{ $message }}</div>@enderror
                </div>
            @endforeach
            <div>
                <label for="reason">Why</label>
                <input id="reason" type="text" name="reason" required minlength="5" maxlength="255" placeholder="e.g. owner's decision, Dec 4">
                @error('reason')<div class="err">{{ $message }}</div>@enderror
            </div>
            <div class="actions"><button class="btn" type="submit">Save</button></div>
        </form>
    </div>

    <h2>History</h2>
    <div class="table-wrap">
        <table>
            <thead><tr><th>When (UTC)</th><th>Setting</th><th>From</th><th>To</th><th>By</th><th>Why</th></tr></thead>
            <tbody>
            @forelse ($history as $h)
                <tr><td>{{ $h->created_at }}</td><td>{{ $settings[$h->key][1] ?? $h->key }}</td>
                    <td>{{ json_encode($h->old_value) }}</td><td><b>{{ json_encode($h->new_value) }}</b></td>
                    <td class="small">{{ $h->by }}</td><td class="small">{{ $h->reason }}</td></tr>
            @empty
                <tr><td colspan="6" class="muted">No changes yet: all settings are at their defaults.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
@endsection
