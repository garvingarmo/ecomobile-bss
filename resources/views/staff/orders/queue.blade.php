@extends('layouts.staff')
@section('title', 'Order queue')
@section('content')
    @php
        $tone = ['done' => 'ok', 'waiting' => 'warn', 'partial' => 'warn', 'failed' => 'bad', 'processing' => 'warn', 'saved' => 'neutral', 'cancelled' => 'neutral'];
        $chips = ['all' => 'All', 'saved' => 'Saved', 'done' => 'Completed', 'partial' => 'Partly done', 'failed' => 'Failed', 'processing' => 'Processing', 'waiting' => 'Waiting for carrier', 'cancelled' => 'Cancelled'];
        $keep = fn (array $over) => route('staff.orders.queue', array_filter(array_merge(['status' => $status, 'days' => $days, 'q' => $q], $over), fn ($v) => $v !== '' && $v !== null));
    @endphp
    <x-head title="Order queue" lead="Activation orders: saved, in progress, done and cancelled.">
        <x-slot:actions><a class="btn" href="{{ route('staff.orders.new') }}">New activation</a></x-slot:actions>
    </x-head>

    <x-section>
        <div class="inline-form" style="flex-wrap:wrap;gap:8px">
            @foreach ($chips as $k => $label)
                <a class="btn {{ $status === $k ? '' : 'ghost' }} sm" href="{{ $keep(['status' => $k]) }}">{{ $label }} ({{ $k === 'all' ? $counts->sum() : ($counts[$k] ?? 0) }})</a>
            @endforeach
        </div>
        <form method="get" action="{{ route('staff.orders.queue') }}" class="filters" style="margin-top:12px">
            <input type="hidden" name="status" value="{{ $status }}">
            <input type="search" name="q" value="{{ $q }}" placeholder="Search order, SIM, number, customer…" aria-label="Search">
            <select name="days" aria-label="Range">@foreach ([7, 30, 90, 365] as $d)<option value="{{ $d }}" @selected($days === $d)>Last {{ $d }} days</option>@endforeach</select>
            <button class="btn ghost" type="submit">Show</button>
            <a class="btn ghost" href="{{ $keep([]) }}">Refresh</a>
            <label style="display:flex;align-items:center;gap:6px;font-weight:400;white-space:nowrap"><input type="checkbox" data-auto-refresh="30"> Auto refresh (30 s)</label>
        </form>
    </x-section>

    <x-section flush>
        @if ($orders->isEmpty())
            <p class="empty">No orders {{ $q !== '' || $status !== 'all' ? 'match these filters' : 'in this period' }}.</p>
        @else
            <div class="table-scroll"><table>
                <thead><tr><th>Order</th><th>Status</th><th>Customer</th><th>Lines</th><th>SIM</th><th>Retail</th><th>By</th><th>Date</th><th></th></tr></thead>
                <tbody>
                @foreach ($orders as $o)
                    @php
                        $c = (array) $o->customer;
                        $firstSim = $o->lines->first()?->iccid;
                    @endphp
                    <tr>
                        <td><b>{{ $o->label() }}</b><span class="sub">{{ $o->kind === 'add' ? 'Add a line' : 'New activation' }}</span></td>
                        <td>{!! Fmt::badge($tone[$o->status] ?? 'neutral', \App\Models\Order::STATUSES[$o->status] ?? $o->status) !!}</td>
                        <td>@if ($o->customerRecord)<a href="{{ route('staff.customers.show', $o->customerRecord) }}">{{ $o->customerRecord->name() }}</a><span class="sub code">{{ $o->customerRecord->accountLabel() }}</span>@else {{ trim(($c['first_name'] ?? '').' '.($c['last_name'] ?? '')) ?: '–' }} @endif</td>
                        <td>{{ $o->line_count }}<span class="sub">{{ $o->summary() }}</span></td>
                        <td class="code">{{ $firstSim ?? '–' }}@if ($o->lines->count() > 1)<span class="sub">+{{ $o->lines->count() - 1 }} more</span>@endif</td>
                        <td>{{ Fmt::money($o->retail_cents) }}</td>
                        <td>{{ \Illuminate\Support\Str::before($o->created_by, ' <') }}</td>
                        <td>{{ Fmt::dateTime($o->created_at) }}</td>
                        <td>
                            @if ($o->status === 'saved')
                                <div class="inline-form" style="gap:6px">
                                    <a class="btn sm" href="{{ $o->kind === 'add' ? route('staff.orders.add-line', ['resume' => $o->id]) : route('staff.orders.new', ['resume' => $o->id]) }}">Resume</a>
                                    <form method="post" action="{{ route('staff.orders.cancel', $o) }}" data-confirm="Cancel saved order Q-{{ $o->id }}? Nothing is activated or charged.">@csrf<button class="btn ghost sm" type="submit">Cancel</button></form>
                                </div>
                            @elseif ($o->status !== 'cancelled')
                                <a class="btn ghost sm" href="{{ route('staff.orders.show', $o) }}">View</a>
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
            <x-pager :items="$orders" />
        @endif
    </x-section>
@endsection
