@extends('layouts.staff')
@section('title', 'Approvals')
@section('content')
    {{-- SIM and eSIM swaps need a second person (owner, Dec 9 2026): another admin approves before the swap is sent. --}}
    <x-head title="Approvals" lead="SIM and eSIM swaps asked for by staff. A CSR Manager or admin approves before anything is sent; nobody approves their own request." />

    <x-section :title="'Waiting ('.$pending->count().')'" flush>
        @if ($pending->isEmpty())
            <p class="empty">Nothing waiting.</p>
        @else
            <div class="table-scroll"><table>
                <thead><tr><th>Asked</th><th>Customer / line</th><th>Change</th><th>Why</th><th>Asked by</th><th></th></tr></thead>
                <tbody>
                @foreach ($pending as $r)
                    @php
                        $d = (array) $r->detail;
                    @endphp
                    <tr>
                        <td>{{ Fmt::dateTime($r->created_at) }}</td>
                        <td><a href="{{ route('staff.customers.show', ['customer' => $r->line->customer_id, 'tab' => 'lines', 'line' => $r->line_id]) }}"><b>{{ $r->line->numberLabel() }}</b></a><span class="sub">{{ $r->line->customer?->name() }}</span></td>
                        <td>{{ \App\Models\LineRequest::KINDS[$r->kind] ?? $r->kind }}@if (! empty($d['new_sim']))<span class="sub code">SIM …{{ substr($d['new_sim'], -4) }}</span>@endif<span class="sub">{{ \App\Telgoo5\Bridge::SIM_REASONS[$d['sim_reason'] ?? '']['0'] ?? '' }}</span></td>
                        <td class="wrap">{{ $r->reason }}</td>
                        <td>{{ $r->requester?->name }}</td>
                        <td>
                            <div class="inline-form" style="gap:6px;flex-wrap:wrap">
                                @if ($r->requested_by !== auth()->id())
                                    <form method="post" action="{{ route('staff.approvals.approve', $r) }}" data-confirm="Send this {{ strtolower(\App\Models\LineRequest::KINDS[$r->kind]) }} for {{ $r->line->numberLabel() }} now? The old SIM stops working.">@csrf<button class="btn sm" type="submit">Approve and send</button></form>
                                @else
                                    <span class="sub">Yours: another admin approves</span>
                                @endif
                                <form method="post" action="{{ route('staff.approvals.reject', $r) }}" data-confirm="{{ $r->requested_by === auth()->id() ? 'Withdraw your request?' : 'Refuse this request?' }}">@csrf<button class="btn ghost sm" type="submit">{{ $r->requested_by === auth()->id() ? 'Withdraw' : 'Refuse' }}</button></form>
                            </div>
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
        @endif
    </x-section>

    <x-section title="Decided" lead="The last 50." flush>
        @if ($recent->isEmpty())
            <p class="empty">None yet.</p>
        @else
            <div class="table-scroll"><table>
                <thead><tr><th>Decided</th><th>Line</th><th>Change</th><th>Result</th><th>Asked by</th><th>Decided by</th></tr></thead>
                <tbody>
                @foreach ($recent as $r)
                    <tr>
                        <td>{{ $r->decided_at ? Fmt::dateTime($r->decided_at) : '–' }}</td>
                        <td><a href="{{ route('staff.customers.show', ['customer' => $r->line->customer_id, 'tab' => 'lines', 'line' => $r->line_id]) }}">{{ $r->line->numberLabel() }}</a></td>
                        <td>{{ \App\Models\LineRequest::KINDS[$r->kind] ?? $r->kind }}</td>
                        <td><x-status :value="$r->status" /><span class="sub wrap">{{ $r->outcome }}</span></td>
                        <td>{{ $r->requester?->name }}</td>
                        <td>{{ $r->decider?->name }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
        @endif
    </x-section>
@endsection
