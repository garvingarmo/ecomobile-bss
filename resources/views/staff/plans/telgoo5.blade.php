@extends('layouts.staff')
@section('title', 'Sync with Telgoo5')
@section('content')
    @php($word = $kind === 'addon' ? 'top-ups' : 'plans')
    @php($admin = auth()->user()->hasRole('admin'))
    <x-head :title="'Sync '.$word.' with Telgoo5'" :lead="'The BSS is the one place for '.$word.'; Telgoo5 changes only when EcoMobile instructs Telgoo5. This reads Telgoo5\'s list for every state the BSS serves (or one state) and flags each BSS '.rtrim($word, 's').' whose Telgoo5 code is missing, not offered in a state, or whose price or data differs. The BSS has one price per '.rtrim($word, 's').': Telgoo5\'s price can be taken when it is the same in every state that offers it. Tick the ones to take (or tick all), then Take Telgoo5\'s price. Nothing is changed in Telgoo5.'">
        <x-slot:tabs>@include('staff.plans._tabs')</x-slot:tabs>
        <x-slot:actions><a class="btn ghost" href="{{ route($kind === 'addon' ? 'staff.topups' : 'staff.plans') }}">Back to the list</a></x-slot:actions>
    </x-head>
    @error('sync')<div class="msg warn">{{ $message }}</div>@enderror
    @error('codes')<div class="msg warn">{{ $message }}</div>@enderror

    <x-section>
        <form method="get" action="{{ route('staff.plans.telgoo5') }}" class="inline-form" style="gap:8px">
            <input type="hidden" name="kind" value="{{ $kind }}">
            <input type="hidden" name="fresh" value="1">
            <label>State <select name="state" aria-label="State">
                <option value="ALL" @selected($state === 'ALL')>All states ({{ count($allStates) }})</option>
                @foreach (collect($allStates)->push($state)->reject(fn ($s) => $s === 'ALL')->unique()->sort() as $st)<option value="{{ $st }}" @selected($state === $st)>{{ $st }}</option>@endforeach
            </select></label>
            <button class="btn" type="submit">Read Telgoo5 again</button>
            <span class="sub">{{ $state === 'ALL' ? 'States read: '.implode(', ', $states) : 'State '.$state }}@if ($zip && $kind === 'plan') · asked with ZIP {{ $zip }}@endif · lists from {{ $read_at }} or up to 10 minutes before</span>
        </form>
        @if ($error)<p class="err" style="margin-top:8px">{{ $error }}</p>@endif
    </x-section>

    @if ($rows)
        <form method="post" action="{{ route('staff.plans.telgoo5.sync') }}">
            @csrf
            <input type="hidden" name="kind" value="{{ $kind }}"><input type="hidden" name="state" value="{{ $state }}">
            <x-section flush>
                <div class="table-scroll"><table>
                    <thead><tr><th>@if ($admin)<input type="checkbox" data-tick-all="codes[]" aria-label="Tick all" title="Tick all">@endif</th><th>BSS {{ rtrim($word, 's') }}</th><th>Carrier</th><th style="text-align:right">BSS price</th><th>Telgoo5 code</th><th>Telgoo5 {{ rtrim($word, 's') }}</th><th style="text-align:right">Telgoo5 price</th><th>Check</th></tr></thead>
                    <tbody>
                    @foreach ($rows as $r)
                        @php($differs = $r['t5_price'] !== null && $r['t5_price'] !== $r['bss_price'])
                        <tr>
                            <td>@if ($admin && $differs)<input type="checkbox" name="codes[]" value="{{ $r['plan']->code }}" aria-label="Take Telgoo5's price for {{ $r['plan']->code }}">@endif</td>
                            <td><a href="{{ route('staff.plans.show', $r['plan']) }}"><b>{{ $r['plan']->code }}</b></a><span class="sub">{{ $r['plan']->name }}</span></td>
                            <td>@forelse ($r['mappings'] as $m){{ $m->carrier->name }} <span class="code">{{ $m->carrierPlan->code }}</span>@if (! $loop->last)<br>@endif @empty{{ $r['networks'] ? implode(', ', $r['networks']) : '–' }}<span class="sub">no carrier plan linked</span>@endforelse
                                @if ($r['t5_carriers'])<span class="sub">Telgoo5: {{ implode(', ', $r['t5_carriers']) }}</span>@endif</td>
                            <td style="text-align:right">{{ $r['bss_price'] !== null ? Fmt::money($r['bss_price']) : '–' }}</td>
                            <td class="code">{{ $r['code'] ?: '–' }}</td>
                            <td>{{ $r['t5_name'] ?: '–' }}</td>
                            <td style="text-align:right">@if ($r['t5_price'] !== null){{ Fmt::money($r['t5_price']) }}@if ($state === 'ALL' && $r['states_found'])<span class="sub">in {{ $r['states_found'] }} state{{ $r['states_found'] === 1 ? '' : 's' }}</span>@endif @elseif ($r['prices'])varies @else – @endif</td>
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
