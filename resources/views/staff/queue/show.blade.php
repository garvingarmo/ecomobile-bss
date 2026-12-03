@extends('layouts.staff')
@section('title', 'Request')
@section('content')
    <p class="small"><a href="{{ route('staff.queue') }}">← Queue</a></p>
    <h1>{{ $label }} <span class="badge {{ ['done' => 'ok', 'refused' => 'bad', 'unclear' => 'unknown'][$r->status] ?? 'warning' }}">{{ $r->status }}</span></h1>
    <p class="lead">{{ $r->carrier }} · created {{ $r->created_at }} UTC by {{ $r->created_by }}</p>
    <div class="card">
        <dl class="kv">
            <dt>Request ID</dt><dd class="mono">{{ $r->uuid }}</dd>
            <dt>Order / line</dt><dd class="mono">{{ $r->order_ref ?? '-' }} / {{ $r->sequence_key ?? '-' }}</dd>
            <dt>Tries</dt><dd>{{ $r->attempts }}</dd>
            @if ($r->wait_reason)<dt>Waiting because</dt><dd>{{ $r->wait_reason }}</dd>@endif
            @if ($r->expires_at)<dt>Too late after</dt><dd>{{ $r->expires_at }} UTC</dd>@endif
            @if ($r->transaction_id)<dt>Last call</dt><dd class="mono">{{ $r->transaction_id }}</dd>@endif
            @if ($r->resolved_by)<dt>Resolved by</dt><dd>{{ $r->resolved_by }}</dd>@endif
            @if ($r->done_at)<dt>Finished</dt><dd>{{ $r->done_at }} UTC</dd>@endif
        </dl>
    </div>
    @if ($r->result)
        <div class="card"><h2>Result</h2><pre class="json">{{ json_encode($r->result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre></div>
    @endif
    @if (auth()->user()->hasRole('admin') && in_array($r->status, ['waiting', 'unclear', 'refused', 'expired']))
        <div class="card">
            <h2>Act</h2>
            @if ($r->status === 'unclear')<div class="msg warn">The carrier gave no answer to this change. Check the line at the carrier first (SIM / line lookup): did it happen?</div>@endif
            <form method="post" action="{{ route('staff.queue.act', $r) }}" class="stack">
                @csrf
                <div><label for="reason">Why</label><input id="reason" type="text" name="reason" required minlength="5" maxlength="200">@error('reason')<div class="err">{{ $message }}</div>@enderror</div>
                <div class="actions">
                    @if (in_array($r->status, ['unclear', 'refused', 'expired']))<button class="btn ghost" name="action" value="resend">It did not happen: send again</button>@endif
                    @if ($r->status === 'unclear')<button class="btn ghost" name="action" value="done">It happened: mark done</button>@endif
                    @if (in_array($r->status, ['waiting', 'unclear']))<button class="btn ghost" name="action" value="cancel">Cancel</button>@endif
                </div>
            </form>
        </div>
    @endif
@endsection
