@extends('layouts.staff')
@section('title', 'Plans: compare with Telgoo5')
@section('content')
    <x-head title="Plans compared with Telgoo5" lead="The BSS is the one place for plans; Telgoo5 changes only when EcoMobile instructs Telgoo5. This reads Telgoo5's plan list for one state (nothing is changed) and flags each BSS plan whose Telgoo5 code is missing, not offered there, or whose price or data differs." />

    <x-section>
        <form method="get" action="{{ route('staff.plans.telgoo5') }}" class="inline-form" style="gap:8px">
            <input type="text" name="state" value="{{ $state }}" maxlength="2" style="max-width:80px" aria-label="State">
            <button class="btn" type="submit">Compare</button>
            @if ($zip)<span class="sub">Asked with ZIP {{ $zip }}</span>@endif
        </form>
        @if ($error)<p class="err" style="margin-top:8px">{{ $error }}</p>@endif
    </x-section>

    @if ($rows)
        <x-section flush>
            <div class="table-scroll"><table>
                <thead><tr><th>BSS plan</th><th style="text-align:right">BSS price</th><th>Telgoo5 code</th><th>Telgoo5 plan</th><th style="text-align:right">Telgoo5 price</th><th>Check</th></tr></thead>
                <tbody>
                @foreach ($rows as $r)
                    <tr>
                        <td><a href="{{ route('staff.plans.show', $r['plan']) }}"><b>{{ $r['plan']->code }}</b></a><span class="sub">{{ $r['plan']->name }}</span></td>
                        <td style="text-align:right">{{ $r['bss_price'] !== null ? Fmt::money($r['bss_price']) : '–' }}</td>
                        <td class="code">{{ $r['code'] ?: '–' }}</td>
                        <td>{{ $r['t5']['plan_name'] ?? '–' }}</td>
                        <td style="text-align:right">{{ $r['t5_price'] !== null ? Fmt::money($r['t5_price']) : '–' }}</td>
                        <td>@if ($r['flags']){!! Fmt::badge('bad', implode('; ', $r['flags'])) !!}@else{!! Fmt::badge('ok', 'matches') !!}@endif</td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
        </x-section>
    @endif
@endsection
