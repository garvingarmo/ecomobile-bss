@extends('layouts.staff')
@section('title', 'Queue')
@section('content')
    <x-head title="Queue" lead="Every request to a carrier is stored first. Requests wait while a carrier is paused or down and go out when it is back. A change that got no answer is unclear: check the line, then resend or mark it done." />
    <x-section>
        <form method="get" action="{{ route('staff.queue') }}" class="filters">
            <select name="carrier"><option value="">All carriers</option>@foreach ($carriers as $code => $name)<option value="{{ $code }}" @selected(($f['carrier'] ?? '') === $code)>{{ $name }}</option>@endforeach</select>
            <select name="status">@foreach (['open' => 'Open (waiting, sending, unclear)', 'waiting' => 'Waiting', 'unclear' => 'Unclear', 'done' => 'Done', 'refused' => 'Refused', 'expired' => 'Expired', 'cancelled' => 'Cancelled'] as $k => $l)<option value="{{ $k }}" @selected($f['status'] === $k)>{{ $l }}</option>@endforeach</select>
            <button class="btn ghost" type="submit">Show</button>
        </form>
    </x-section>
    <x-section flush>
        @if ($requests->isEmpty())
            <p class="empty">Nothing here.</p>
        @else
            <div class="table-scroll"><table>
                <thead><tr><th>When (UTC)</th><th>Carrier</th><th>Function</th><th>Status</th><th>Why waiting</th><th class="num">Tries</th><th>Order / line</th><th>By</th></tr></thead>
                <tbody>
                @foreach ($requests as $r)
                    <tr>
                        <td><a href="{{ route('staff.queue.show', $r) }}">{{ Fmt::dateTime($r->created_at) }}</a></td>
                        <td>{{ $r->carrier }}</td><td>{{ \App\Carriers\Functions::label($r->function) }}</td>
                        <td><x-status :value="$r->status" /></td>
                        <td>{{ $r->wait_reason }}</td><td class="num">{{ $r->attempts }}</td>
                        <td class="code">{{ $r->order_ref ?? $r->sequence_key }}</td><td>{{ \Illuminate\Support\Str::limit($r->created_by, 30) }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
        @endif
    </x-section>
    <x-pager :items="$requests" />
@endsection
