@extends('layouts.staff')
@section('title', 'Order '.$order->label())
@section('content')
    @php
        $c = (array) $order->customer;
        $tone = ['done' => 'ok', 'waiting' => 'warn', 'partial' => 'warn', 'failed' => 'bad', 'processing' => 'warn'];
    @endphp
    <x-head :title="'Order '.$order->label()" :lead="$order->message">
        <x-slot:meta>{!! Fmt::badge($tone[$order->status] ?? 'neutral', \App\Models\Order::STATUSES[$order->status] ?? $order->status) !!}<span>{{ $order->kind === 'add' ? 'Add a line' : 'New activation' }}</span><span>Customer @if ($order->customerRecord)<a href="{{ route('staff.customers.show', $order->customerRecord) }}"><b>{{ $order->customerRecord->name() }}</b></a> <span class="code">{{ $order->customerRecord->accountLabel() }}</span>@else <b>{{ trim(($c['first_name'] ?? '').' '.($c['last_name'] ?? '')) }}</b> (not kept)@endif</span><span>{{ Fmt::dateTime($order->created_at) }} by {{ \Illuminate\Support\Str::before($order->created_by, ' <') }}</span></x-slot:meta>
        <x-slot:actions><a class="btn ghost" href="{{ route('staff.orders.queue') }}">Order queue</a><a class="btn ghost" href="{{ route('staff.orders.new') }}">New activation</a>@if ($order->customerRecord?->status === 'active')<a class="btn ghost" href="{{ route('staff.orders.add-line', ['customer' => $order->customer_id]) }}">Add a line</a>@endif</x-slot:actions>
    </x-head>

    @if ($errors->any())<div class="msg bad" data-flash>{{ $errors->first() }}</div>@endif
    <x-section flush>
        <div class="table-scroll"><table>
            <thead><tr><th>#</th><th>Network</th><th>Plan</th><th>Retail</th><th>Status</th><th>Number</th><th>SIM</th><th>Wi-Fi Calling</th><th>Message</th></tr></thead>
            <tbody>
            @foreach ($order->lines as $ol)
                <tr>
                    <td>{{ $ol->line_no }}</td>
                    <td>{{ $ol->carrier->name }}</td>
                    <td>{{ $ol->plan->name }}</td>
                    <td>{{ Fmt::money($ol->retail_cents) }}</td>
                    <td>{!! Fmt::badge(match ($ol->status) { 'active' => 'ok', 'failed', 'cancelled' => 'bad', default => 'warn' }, \App\Models\OrderLine::LABELS[$ol->status] ?? $ol->status) !!}</td>
                    <td>@if ($ol->line && $ol->msisdn)<a href="{{ route('staff.lines.show', $ol->line) }}"><b>{{ $ol->line->number() }}</b></a>@elseif ($ol->line)<a href="{{ route('staff.lines.show', $ol->line) }}">Open line</a>@else – @endif @if ($ol->is_port)<span class="sub">Port {{ \App\Lines\LineService::formatNumber((string) $ol->port_number) }}</span>@endif</td>
                    <td><span class="code">{{ $ol->iccid ?? '–' }}</span><span class="sub">{{ $ol->is_esim ? 'eSIM' : 'Physical SIM' }}</span>@if ($ol->is_esim && $ol->line && in_array($ol->status, ['active', 'waiting', 'port_pending'], true))<form method="post" action="{{ route('staff.lines.esim', $ol->line) }}" target="_blank" style="margin-top:6px">@csrf<input type="hidden" name="reason" value="Activation order {{ $order->label() }}"><button class="btn sm" type="submit">eSIM QR</button></form>@endif</td>
                    <td>{{ $ol->wifi_calling ? ($ol->line?->wifi_calling === 'on' ? 'On' : 'On (asked)') : 'Off' }}</td>
                    <td class="wrap">{{ $ol->message }}@if (in_array($ol->status, ['checking', 'waiting'], true))<div class="inline-form" style="margin-top:6px;gap:6px;flex-wrap:wrap"><form method="post" action="{{ route('staff.orders.line.check', [$order, $ol]) }}">@csrf<button class="btn ghost sm" type="submit">Check now</button></form>@if ($ol->status === 'checking')<form method="post" action="{{ route('staff.orders.line.release', [$order, $ol]) }}" data-confirm="Last check at the carrier; if the SIM is not in use, the line is not activated and the SIM is freed. Continue?">@csrf<button class="btn ghost sm" type="submit">Release SIM hold</button></form>@endif</div>@if ($ol->next_check_at)<span class="sub">next automatic check {{ $ol->next_check_at->diffForHumans() }}</span>@endif @endif</td>
                </tr>
            @endforeach
            </tbody>
            <tfoot><tr><td colspan="3"><b>{{ $order->line_count }} line{{ $order->line_count === 1 ? '' : 's' }}</b></td><td><b>{{ Fmt::money($order->retail_cents) }}</b></td><td colspan="5">{{ $order->paid ? 'Top-up paid' : 'Waiting for payment (Top up on each line)' }}</td></tr></tfoot>
        </table></div>
    </x-section>
@endsection
