@extends('layouts.staff')
@section('title', 'Request')
@section('content')
    <x-head :title="$label" :status="$r->status" :back="route('staff.queue')" back-label="Queue">
        <x-slot:meta><span>Carrier <b>{{ $r->carrier }}</b></span><span>Created <b>{{ Fmt::dateTime($r->created_at) }} UTC</b></span><span>By <b>{{ $r->created_by }}</b></span></x-slot:meta>
    </x-head>
    <x-section title="Details">
        <x-facts :items="array_filter([
            'Request ID' => $r->uuid,
            'Order / line' => ($r->order_ref ?? '–').' / '.($r->sequence_key ?? '–'),
            'Tries' => (string) $r->attempts,
            'Waiting because' => $r->wait_reason,
            'Too late after' => $r->expires_at ? Fmt::dateTime($r->expires_at).' UTC' : null,
            'Last call' => $r->transaction_id,
            'Resolved by' => $r->resolved_by,
            'Finished' => $r->done_at ? Fmt::dateTime($r->done_at).' UTC' : null,
        ], fn ($v) => $v !== null)" />
    </x-section>
    @if ($r->result)
        <x-section title="Result"><pre class="json">{{ json_encode($r->result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre></x-section>
    @endif
    @if (auth()->user()->hasRole('admin') && in_array($r->status, ['waiting', 'unclear', 'refused', 'expired']))
        <x-section title="Act">
            @if ($r->status === 'unclear')<div class="msg warn">The carrier gave no answer to this change. Check the line at the carrier first (SIM or line lookup): did it happen?</div>@endif
            <form method="post" action="{{ route('staff.queue.act', $r) }}">
                @csrf
                <div class="form-grid"><div class="field wide"><label for="reason">Reason</label><input id="reason" type="text" name="reason" required minlength="5" maxlength="200">@error('reason')<div class="err">{{ $message }}</div>@enderror</div></div>
                <div class="form-foot">
                    @if (in_array($r->status, ['unclear', 'refused', 'expired']))<button class="btn" name="action" value="resend">It did not happen: send again</button>@endif
                    @if ($r->status === 'unclear')<button class="btn ghost" name="action" value="done">It happened: mark done</button>@endif
                    @if (in_array($r->status, ['waiting', 'unclear']))<button class="btn ghost" name="action" value="cancel">Cancel</button>@endif
                </div>
            </form>
        </x-section>
    @endif
@endsection
