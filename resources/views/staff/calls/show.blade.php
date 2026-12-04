@extends('layouts.staff')
@section('title', 'Call '.$call->id)
@section('content')
    <x-head :title="'Call '.$call->id" :status="$call->outcome" :back="route('staff.calls')" back-label="Call log">
        <x-slot:meta><span>Carrier <b>{{ $call->supplier }}</b></span><span>Operation <b>{{ $call->operation }}</b></span><span>When <b>{{ Fmt::dateTime($call->created_at) }} UTC</b></span></x-slot:meta>
    </x-head>
    <x-section title="Details">
        <x-facts :items="array_filter([
            'Transaction ID' => $call->transaction_id,
            'Changes something' => $call->state_changing ? 'Yes' : 'No (lookup)',
            'HTTP' => $call->http_status ?? 'No answer',
            'Time' => number_format($call->duration_ms).' ms',
            'Error' => $call->error_code ? $call->error_code.': '.$call->error_message : null,
        ], fn ($v) => $v !== null)" />
    </x-section>
    <x-section title="Request (masked)"><pre class="json">{{ json_encode($call->request, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre></x-section>
    <x-section title="Answer (masked)"><pre class="json">{{ json_encode($call->response, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre></x-section>

    @isset($full)
        <x-section title="Full answer">
            <x-slot:actions><x-status value="warn" :label="'recorded: '.$reason" /></x-slot:actions>
            <pre class="json">{{ json_encode($full, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>
        </x-section>
    @else
        @if (auth()->user()->hasRole('admin') && $call->getRawOriginal('response_full') !== null)
            <x-section title="Full answer" lead="Unmasked, including SIM codes. Opening it is recorded with your reason.">
                <form method="post" action="{{ route('staff.calls.full', $call) }}">
                    @csrf
                    <div class="form-foot" style="margin:0;padding:0;border:0"><div class="field reason"><label for="reason">Reason</label><input id="reason" type="text" name="reason" maxlength="255" required>@error('reason')<div class="err">{{ $message }}</div>@enderror</div>
                        <button class="btn" type="submit">Show the full answer</button></div>
                </form>
            </x-section>
        @endif
    @endisset
@endsection
