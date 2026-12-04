@extends('layouts.staff')
@section('title', 'Carriers')
@section('content')
    <x-head title="Carriers" lead="The carriers the BSS connects to, their status, and requests waiting for them." />
    <x-section flush>
        @if ($carriers->isEmpty())
            <p class="empty">No carriers yet: run carriers:setup on the server.</p>
        @else
            <div class="table-scroll"><table>
                <thead><tr><th>Carrier</th><th>Network</th><th>Status</th><th>API</th><th>Activated by</th><th class="num">Plans</th><th class="num">Waiting</th><th class="num">Unclear</th></tr></thead>
                <tbody>
                @foreach ($carriers as $c)
                    @php($q = $queue[$c->code] ?? collect())
                    <tr>
                        <td><a href="{{ route('staff.carriers.show', $c) }}"><b>{{ $c->name }}</b></a><span class="sub code">{{ $c->code }}</span></td>
                        <td>{{ strtoupper(implode(', ', $c->networks ?? [])) }}</td>
                        <td><x-status :value="$c->status" /></td>
                        <td><x-status :value="$c->circuit === 'closed' ? 'reachable' : 'down'" /></td>
                        <td>{{ $c->handled_by === 'bss' ? 'BSS' : 'Telgoo5' }}</td>
                        <td class="num"><a href="{{ route('staff.carriers.plans', $c) }}">{{ $c->plans_count }}</a></td>
                        <td class="num">{{ ($q['waiting'] ?? 0) + ($q['sending'] ?? 0) }}</td>
                        <td class="num">@if ($q['unclear'] ?? 0)<a href="{{ route('staff.queue', ['carrier' => $c->code, 'status' => 'unclear']) }}"><x-status value="unclear" :label="(string) $q['unclear']" /></a>@else 0 @endif</td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
        @endif
    </x-section>
@endsection
