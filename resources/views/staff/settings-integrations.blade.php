@extends('layouts.staff')
@section('title', 'Settings: Integrations')
@section('content')
    @php
        $I = \App\Integrations\Integrations::class;
    @endphp
    <x-head title="Integrations" lead="Each outside service the BSS uses. Open one to enter its keys, change its settings and keep its account and support information. Every change needs a reason.">
        <x-slot:tabs>@include('staff._settings-tabs', ['current' => 'integrations'])</x-slot:tabs>
    </x-head>

    <x-section flush>
        <div class="table-scroll"><table>
            <thead><tr><th>Integration</th><th>Kind</th><th>Status</th><th>Keys</th><th>Last test</th><th></th></tr></thead>
            <tbody>
            @foreach ($integrations as $key => $i)
                @php
                    [$tone, $label] = $I::status($key);
                    $set = collect($i['secrets'])->filter(fn ($d) => config($d[0]))->count();
                @endphp
                <tr>
                    <td><a href="{{ route('staff.integrations.show', $key) }}"><b>{{ $i['name'] }}</b></a><span class="sub">{{ $i['used_for'] }}</span></td>
                    <td>{{ $i['kind'] }}</td>
                    <td>{!! Fmt::badge($tone, $label) !!}</td>
                    <td>{{ $i['secrets'] ? $set.' of '.count($i['secrets']).' set' : '–' }}</td>
                    <td>@php($t = \App\Integrations\IntegrationTester::last($key))@if ($t){!! Fmt::badge($t['tone'], $t['title']) !!}<span class="sub">{{ \Illuminate\Support\Carbon::parse($t['at'])->diffForHumans() }}</span>@else – @endif</td>
                    <td><div class="inline-form" style="gap:6px;flex-wrap:nowrap">
                        @unless (in_array($key, \App\Integrations\IntegrationTester::IN_BROWSER, true))
                            <form method="post" action="{{ route('staff.integrations.test', $key) }}">@csrf<input type="hidden" name="back" value="list"><button class="btn sm" type="submit">Test</button></form>
                        @endunless
                        <a class="btn ghost sm" href="{{ route('staff.integrations.show', $key) }}">Open</a>
                    </div></td>
                </tr>
            @endforeach
            </tbody>
        </table></div>
    </x-section>
@endsection
