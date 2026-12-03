@extends('layouts.staff')
@section('title', 'Queue')
@section('content')
    <h1>Carrier queue</h1>
    <p class="lead">Every request to a carrier is stored first. Requests wait while a carrier is paused or down and go out when it is back. A change that got no answer is "unclear": check the line, then resend or mark it done.</p>
    <div class="card">
        <form method="get" action="{{ route('staff.queue') }}" class="actions">
            <select name="carrier" style="width:auto"><option value="">All carriers</option>@foreach ($carriers as $code => $name)<option value="{{ $code }}" @selected(($f['carrier'] ?? '') === $code)>{{ $name }}</option>@endforeach</select>
            <select name="status" style="width:auto">@foreach (['open' => 'Open (waiting, sending, unclear)', 'waiting' => 'Waiting', 'unclear' => 'Unclear', 'done' => 'Done', 'refused' => 'Refused', 'expired' => 'Expired', 'cancelled' => 'Cancelled'] as $k => $l)<option value="{{ $k }}" @selected($f['status'] === $k)>{{ $l }}</option>@endforeach</select>
            <button class="btn ghost" type="submit">Show</button>
        </form>
    </div>
    <div class="table-wrap">
        <table>
            <thead><tr><th>When (UTC)</th><th>Carrier</th><th>Function</th><th>Status</th><th>Why waiting</th><th>Tries</th><th>Order / line</th><th>By</th></tr></thead>
            <tbody>
            @forelse ($requests as $r)
                <tr>
                    <td><a href="{{ route('staff.queue.show', $r) }}">{{ $r->created_at }}</a></td>
                    <td>{{ $r->carrier }}</td><td>{{ \App\Carriers\Functions::label($r->function) }}</td>
                    <td><span class="badge {{ ['done' => 'ok', 'refused' => 'bad', 'unclear' => 'unknown', 'waiting' => 'warning', 'sending' => 'warning'][$r->status] ?? '' }}">{{ $r->status }}</span></td>
                    <td class="small">{{ $r->wait_reason }}</td><td>{{ $r->attempts }}</td>
                    <td class="small mono">{{ $r->order_ref ?? $r->sequence_key }}</td><td class="small">{{ \Illuminate\Support\Str::limit($r->created_by, 30) }}</td>
                </tr>
            @empty
                <tr><td colspan="8" class="muted">Nothing here.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <div class="pager">
        @if ($requests->previousPageUrl())<a href="{{ $requests->previousPageUrl() }}">← Newer</a>@endif
        <span>Page {{ $requests->currentPage() }} of {{ $requests->lastPage() }}</span>
        @if ($requests->nextPageUrl())<a href="{{ $requests->nextPageUrl() }}">Older →</a>@endif
    </div>
@endsection
