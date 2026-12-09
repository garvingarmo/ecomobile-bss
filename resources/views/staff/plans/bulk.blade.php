@extends('layouts.staff')
@section('title', 'Bulk edit plans')
@section('content')
    @php($v = fn ($k, $d = '') => old($k, data_get($in, $k, $d)))
    <x-head title="Bulk edit plans" :lead="'The same change to '.$plans->count().' plan(s). Only what you set changes; everything left as Unchanged stays as it is. You see every change before it is applied, and each plan\'s history records it with your reason.'" />

    <form method="post" action="{{ route('staff.plans.bulk') }}">
        @csrf
        @foreach ($plans as $p)<input type="hidden" name="codes[]" value="{{ $p->code }}">@endforeach

        <x-section title="Plans">
            <p>@foreach ($plans as $p)<span class="code">{{ $p->code }}</span>@if ($p->kind === 'addon') (top-up)@endif{{ $loop->last ? '' : ', ' }}@endforeach</p>
        </x-section>

        <x-section title="Change">
            <div class="form-grid">
                <div class="field"><label>Status</label><select name="status"><option value="">Unchanged</option>@foreach (\App\Models\Plan::STATUSES as $s)<option value="{{ $s }}" @selected($v('status') === $s)>{{ ucfirst($s) }}</option>@endforeach</select></div>
                <div class="field"><label>Hotspot</label><select name="hotspot"><option value="">Unchanged</option><option value="none" @selected($v('hotspot') === 'none')>None</option><option value="unlimited" @selected($v('hotspot') === 'unlimited')>Not limited</option><option value="mb" @selected($v('hotspot') === 'mb')>This many MB:</option></select>
                    <input type="number" name="hotspot_mb" min="1" value="{{ $v('hotspot_mb') }}" placeholder="MB" aria-label="Hotspot MB" style="margin-top:6px">@error('hotspot_mb')<div class="err">{{ $message }}</div>@enderror</div>
                <div class="field"><label>Price</label><select name="price_mode"><option value="">Unchanged</option><option value="set" @selected($v('price_mode') === 'set')>Set to $</option><option value="change" @selected($v('price_mode') === 'change')>Raise or lower by $ (e.g. 2 or -2)</option></select>
                    <input type="number" name="price" step="0.01" value="{{ $v('price') }}" placeholder="$" aria-label="Price" style="margin-top:6px">@error('price')<div class="err">{{ $message }}</div>@enderror
                    <select name="existing_lines" style="margin-top:6px" aria-label="Existing lines"><option value="next_renewal" @selected($v('existing_lines', 'next_renewal') === 'next_renewal')>Existing lines: at their next renewal</option><option value="immediate" @selected($v('existing_lines') === 'immediate')>Existing lines: at once</option></select></div>
            </div>
            <div class="form-grid" style="margin-top:12px">
                <div class="field"><label>Add sales channels</label><div class="checks">@foreach (\App\Models\Plan::CHANNELS as $k => $l)<label><input type="checkbox" name="channels_add[]" value="{{ $k }}" @checked(in_array($k, (array) $v('channels_add', []), true))> {{ $l }}</label>@endforeach</div></div>
                <div class="field"><label>Remove sales channels</label><div class="checks">@foreach (\App\Models\Plan::CHANNELS as $k => $l)<label><input type="checkbox" name="channels_remove[]" value="{{ $k }}" @checked(in_array($k, (array) $v('channels_remove', []), true))> {{ $l }}</label>@endforeach</div></div>
            </div>
            <div class="form-grid" style="margin-top:12px">
                @foreach (\App\Plans\PlanBulk::SWITCHES as $k => $l)
                    <div class="field"><label>{{ $l }}</label><select name="switch[{{ $k }}]"><option value="">Unchanged</option><option value="1" @selected($v('switch.'.$k) === '1')>Yes</option><option value="0" @selected($v('switch.'.$k) === '0')>No</option></select></div>
                @endforeach
            </div>
        </x-section>

        @if ($preview !== null)
            <x-section title="Preview" lead="Nothing is saved yet." flush>
                <div class="table-scroll"><table>
                    <thead><tr><th>Plan</th><th>Changes</th></tr></thead>
                    <tbody>
                    @foreach ($preview as $r)
                        <tr>
                            <td><b>{{ $r['plan']->code }}</b><span class="sub">{{ $r['plan']->name }}</span></td>
                            <td>
                                @if ($r['problems'])<div class="err" style="display:block">Not changed: {{ implode(' ', $r['problems']) }}</div>@endif
                                @if ($r['lines'])@foreach ($r['lines'] as $line)<div>{{ $line }}</div>@endforeach @elseif (! $r['problems'])<span class="sub">Nothing to change</span>@endif
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table></div>
            </x-section>
        @endif

        <div class="form-foot">
            <x-reason placeholder="e.g. add Self-activation to all T-Mobile plans" :value="$in['reason'] ?? ''" />
            <button class="btn ghost" type="submit" name="confirm" value="0">Preview</button>
            @if ($preview !== null && collect($preview)->contains(fn ($r) => $r['lines'] && ! $r['problems']))
                <input type="hidden" name="previewed" value="{{ $hash }}">
                <button class="btn" type="submit" name="confirm" value="1" data-confirm="Apply these changes to the plans shown?">Apply these changes</button>
            @endif
            <a class="btn ghost" href="{{ route('staff.plans') }}">Cancel</a>
        </div>
    </form>
@endsection
