@extends('layouts.staff')
@section('title', 'Sync with Telgoo5')
@section('content')
    @php($word = $kind === 'addon' ? 'top-ups' : 'plans')
    @php($admin = auth()->user()->hasRole('admin'))
    <x-head :title="'Sync '.$word.' with Telgoo5'" :lead="'The BSS is the one place for '.$word.'; Telgoo5 changes only when EcoMobile instructs Telgoo5. This reads Telgoo5\'s list for one state and flags each BSS '.rtrim($word, 's').' whose Telgoo5 code is missing, not offered there, or whose price or data differs. Tick the ones whose price should be taken from Telgoo5, then Take Telgoo5\'s price. Nothing is changed in Telgoo5.'">
        <x-slot:tabs>@include('staff.plans._tabs')</x-slot:tabs>
        <x-slot:actions><a class="btn ghost" href="{{ route($kind === 'addon' ? 'staff.topups' : 'staff.plans') }}">Back to the list</a></x-slot:actions>
    </x-head>
    @error('sync')<div class="msg warn">{{ $message }}</div>@enderror
    @error('codes')<div class="msg warn">{{ $message }}</div>@enderror

    <x-section>
        <form method="get" action="{{ route('staff.plans.telgoo5') }}" class="inline-form" style="gap:8px">
            <input type="hidden" name="kind" value="{{ $kind }}">
            <label>State <input type="text" name="state" value="{{ $state }}" maxlength="2" style="max-width:80px" aria-label="State"></label>
            <button class="btn" type="submit">Read Telgoo5 again</button>
            @if ($zip && $kind === 'plan')<span class="sub">Asked with ZIP {{ $zip }}</span>@endif
        </form>
        @if ($error)<p class="err" style="margin-top:8px">{{ $error }}</p>@endif
    </x-section>

    @if ($rows)
        <form method="post" action="{{ route('staff.plans.telgoo5.sync') }}">
            @csrf
            <input type="hidden" name="kind" value="{{ $kind }}"><input type="hidden" name="state" value="{{ $state }}">
            <x-section flush>
                <div class="table-scroll"><table>
                    <thead><tr><th>@if ($admin)<input type="checkbox" data-tick-all="codes[]" aria-label="Tick all" title="Tick all">@endif</th><th>BSS {{ rtrim($word, 's') }}</th><th style="text-align:right">BSS price</th><th>Telgoo5 code</th><th>Telgoo5 {{ rtrim($word, 's') }}</th><th style="text-align:right">Telgoo5 price</th><th>Check</th></tr></thead>
                    <tbody>
                    @foreach ($rows as $r)
                        @php($differs = $r['t5_price'] !== null && $r['t5_price'] !== $r['bss_price'])
                        <tr>
                            <td>@if ($admin && $differs)<input type="checkbox" name="codes[]" value="{{ $r['plan']->code }}" aria-label="Take Telgoo5's price for {{ $r['plan']->code }}">@endif</td>
                            <td><a href="{{ route('staff.plans.show', $r['plan']) }}"><b>{{ $r['plan']->code }}</b></a><span class="sub">{{ $r['plan']->name }}</span></td>
                            <td style="text-align:right">{{ $r['bss_price'] !== null ? Fmt::money($r['bss_price']) : '–' }}</td>
                            <td class="code">{{ $r['code'] ?: '–' }}</td>
                            <td>{{ $r['t5_name'] ?: '–' }}</td>
                            <td style="text-align:right">{{ $r['t5_price'] !== null ? Fmt::money($r['t5_price']) : '–' }}</td>
                            <td>@if ($r['flags']){!! Fmt::badge('bad', implode('; ', $r['flags'])) !!}@else{!! Fmt::badge('ok', 'matches') !!}@endif</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table></div>
            </x-section>
            @if ($admin && collect($rows)->contains(fn ($r) => $r['t5_price'] !== null && $r['t5_price'] !== $r['bss_price']))
                <div class="form-foot">
                    <div class="field"><label>Existing lines get the new price</label><select name="existing_lines"><option value="next_renewal">At their next renewal</option><option value="immediate">At once</option></select></div>
                    <x-reason placeholder="e.g. match Telgoo5's prices" />
                    <button class="btn" type="submit" data-confirm="Take Telgoo5's price for the ticked ones? Each change goes into its history.">Take Telgoo5's price</button>
                </div>
            @endif
        </form>
    @endif
@endsection
