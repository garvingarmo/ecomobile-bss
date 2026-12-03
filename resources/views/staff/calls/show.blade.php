@extends('layouts.staff')
@section('title', 'Call '.$call->id)
@section('content')
    <p class="small"><a href="{{ route('staff.calls') }}">← Call log</a></p>
    <h1>Call {{ $call->id }} <span class="badge {{ $call->outcome }}">{{ $call->outcome }}</span></h1>
    <p class="lead">{{ $call->supplier }} · {{ $call->operation }} · {{ $call->created_at }} UTC</p>
    <div class="card">
        <dl class="kv">
            <dt>Transaction ID</dt><dd class="mono">{{ $call->transaction_id }}</dd>
            <dt>Changes something</dt><dd>{{ $call->state_changing ? 'yes' : 'no (lookup)' }}</dd>
            <dt>HTTP</dt><dd>{{ $call->http_status ?? 'no answer' }}</dd>
            <dt>Time</dt><dd>{{ number_format($call->duration_ms) }} ms</dd>
            @if ($call->error_code)<dt>Error</dt><dd>{{ $call->error_code }}: {{ $call->error_message }}</dd>@endif
        </dl>
    </div>
    <div class="card"><h2>Request (masked)</h2><pre class="json">{{ json_encode($call->request, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre></div>
    <div class="card"><h2>Answer (masked)</h2><pre class="json">{{ json_encode($call->response, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre></div>

    @isset($full)
        <div class="card">
            <h2>Full answer <span class="badge warning">recorded: {{ $reason }}</span></h2>
            <pre class="json">{{ json_encode($full, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>
        </div>
    @else
        @if (auth()->user()->hasRole('admin') && $call->getRawOriginal('response_full') !== null)
            <div class="card">
                <h2>Full answer</h2>
                <p class="muted small" style="margin-top:0">Unmasked, including SIM codes. Opening it is recorded with your reason.</p>
                <form method="post" action="{{ route('staff.calls.full', $call) }}" class="stack">
                    @csrf
                    <div><label for="reason">Why</label><input id="reason" type="text" name="reason" maxlength="255" required>
                        @error('reason')<div class="err">{{ $message }}</div>@enderror</div>
                    <div class="actions"><button class="btn ghost" type="submit">Show the full answer</button></div>
                </form>
            </div>
        @endif
    @endisset
@endsection
