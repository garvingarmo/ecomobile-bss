@extends('layouts.staff')
@section('title', 'Telgoo5 lookup')
@section('content')
    <x-head title="Telgoo5 lookup" lead="Read-only: finds a customer in Telgoo5 and shows what the BSS API answers for it (what the dealer portal gets), next to Telgoo5's own fields. Nothing is changed in Telgoo5 or in the BSS line." />

    <x-section>
        <form method="get" action="{{ route('staff.telgoo5.lookup') }}" class="inline-form" style="flex-wrap:wrap;gap:8px">
            <input type="text" name="q" value="{{ $q }}" placeholder="Phone number, SIM or enrollment ID" aria-label="Phone number, SIM or enrollment ID" required maxlength="30" style="min-width:280px">
            <button class="btn" type="submit">Look up</button>
        </form>
        @if (! $on)<p class="err" style="margin-top:8px">The bridge is off: Settings &gt; Integrations &gt; Telgoo5.</p>@endif
        @if ($error)<p class="err" style="margin-top:8px">{{ $error }}</p>@endif
        @error('line')<p class="err" style="margin-top:8px">{{ $message }}</p>@enderror
    </x-section>

    @if ($api)
        <x-section title="What the BSS API answers" lead="GET /api/v1/lines/{number}: the dealer portal receives exactly this.">
            <pre class="code" style="white-space:pre-wrap;word-break:break-all;margin:0">{{ json_encode(['line' => $api], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>
        </x-section>

        <x-section title="Top up through Telgoo5" lead="Cash already taken: the amount goes onto the line in Telgoo5 (a family member's renewal goes to the main line). Only a line that is Dispatched, Active or Suspend. Recorded in the call log with your name and reason.">
            @if (in_array($api['status'], ['pending_payment', 'active', 'suspended'], true))
                <form method="post" action="{{ route('staff.telgoo5.top-up') }}" autocomplete="off" data-confirm="Add this amount to {{ $api['number'] }} in Telgoo5?">
                    @csrf
                    <input type="hidden" name="number" value="{{ $api['number'] }}"><input type="hidden" name="ref" value="{{ $ref }}">
                    <div class="inline-form" style="flex-wrap:wrap;gap:8px">
                        <input type="number" name="amount" step="0.01" min="1" max="200" required placeholder="Amount $" aria-label="Amount" style="max-width:130px">
                        <input type="text" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="7" required placeholder="Authenticator code" aria-label="Authenticator code" style="max-width:170px">
                        <input type="text" name="reason" minlength="3" maxlength="200" required placeholder="Reason (e.g. test top-up)" aria-label="Reason">
                        <button class="btn" type="submit">Top up</button>
                    </div>
                    @error('code')<div class="err">{{ $message }}</div>@enderror
                </form>
            @else
                <p class="empty">This line cannot be topped up now ({{ str_replace('_', ' ', $api['status']) }}).</p>
            @endif
        </x-section>

        <x-section title="At the carrier now" lead="Telgoo5 line_inquiry (the carrier's live status).">
            @if ($live)
                <p>Status: <b>{{ $live['status'] ?: '–' }}</b> · Next renewal: {{ $live['renews'] ?? '–' }} · Data left: {{ $live['data_kb'] !== null ? number_format($live['data_kb'] / 1048576, 2).' GB' : '–' }}</p>
            @else
                <p class="empty">No answer from line_inquiry.</p>
            @endif
        </x-section>

        <x-section title="In the BSS">
            @if ($line)
                <p><a href="{{ route('staff.lines.show', $line) }}">Line {{ $line->number() }}</a> · {{ $line->byTelgoo5() ? 'run by Telgoo5' : 'run by the BSS' }}
                    @if ($line->t5_diff) · <span class="err" style="display:inline">out of step: {{ \App\Http\Controllers\Staff\Telgoo5Controller::describe($line->t5_diff) }}</span>@else · matches Telgoo5 @endif</p>
            @else
                <p class="empty">Not in the BSS yet (loaded with the Telgoo5 upload).</p>
            @endif
        </x-section>

        <x-section title="Telgoo5's fields" lead="As Telgoo5 returned them; PINs, passwords, SSN, date of birth and the eSIM code are left out." flush>
            <div class="table-scroll"><table>
                <tbody>
                @foreach ($raw as $k => $v)
                    <tr><td class="code">{{ $k }}</td><td style="word-break:break-all">{{ $v }}</td></tr>
                @endforeach
                </tbody>
            </table></div>
        </x-section>
    @endif
@endsection
