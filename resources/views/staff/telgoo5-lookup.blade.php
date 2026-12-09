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

        @php($topups = \App\Models\Plan::where('kind', 'addon')->where('status', 'active')->whereNotNull('t5_plan_code')->orderBy('display_order')->get()
            ->filter(fn ($a) => (\App\Models\Plan::NETWORKS[($a->networks ?? [])[0] ?? ''] ?? null) === $api['network']))
        <x-section title="Give a top-up" lead="Data or international calling on this line through Telgoo5. Paid: the money was taken. Free: payment skipped (e.g. extra data for a customer); your reason is kept on the line.">
            @if (in_array($api['status'], ['active', 'suspended'], true) && $topups->isNotEmpty())
                <form method="post" action="{{ route('staff.telgoo5.give-topup') }}" autocomplete="off" data-confirm="Give this top-up to {{ $api['number'] }}?">
                    @csrf
                    <input type="hidden" name="number" value="{{ $api['number'] }}"><input type="hidden" name="ref" value="{{ $ref }}">
                    <div class="inline-form" style="flex-wrap:wrap;gap:8px">
                        <select name="addon" aria-label="Top-up">@foreach ($topups as $a)<option value="{{ $a->code }}">{{ $a->name }} · {{ Fmt::money(app(\App\Plans\PlanPricing::class)->current($a)['price'] ?? 0) }}</option>@endforeach</select>
                        <select name="free" aria-label="Paid or free"><option value="0">Paid (money taken)</option><option value="1">Free (skip payment)</option></select>
                        <input type="text" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="7" required placeholder="Authenticator code" aria-label="Authenticator code" style="max-width:170px">
                        <input type="text" name="reason" minlength="3" maxlength="200" required placeholder="Reason (e.g. extra data, network issue)" aria-label="Reason">
                        <button class="btn" type="submit">Give top-up</button>
                    </div>
                </form>
            @else
                <p class="empty">{{ $topups->isEmpty() ? 'No top-ups for this network in the BSS.' : 'A top-up needs an active line.' }}</p>
            @endif
        </x-section>

        <x-section title="At the carrier now" lead="Telgoo5 line_inquiry (the carrier's live status).">
            @if ($live)
                <p>Status: <b>{{ $live['status'] ?: '–' }}</b> · Next renewal: {{ $live['renews'] ?? '–' }} · Carrier package balance: {{ $live['data_kb'] !== null ? number_format($live['data_kb'] / 1048576, 2).' GB' : '–' }} <span class="sub">(the carrier's data package every line sits on, not the customer's plan data)</span></p>
            @else
                <p class="empty">No answer from line_inquiry.</p>
            @endif
        </x-section>

        <x-section title="International calling (NetworkIP)" lead="Read from NetworkIP by the phone number (Telgoo5's API does not return the NETIP account ID). Nothing is changed.">
            @if ($ild === null)
                <p class="empty">NetworkIP keys are not set (Settings > Integrations > NetworkIP).</p>
            @elseif ($ild['pin'])
                <x-facts :items="['NETIP account / PIN' => $ild['pin']] + collect($ild['data'])->only(['pinStatus', 'retailPlan', 'unlimitedEnabled', 'unlimitedExpire', 'ildBalance', 'promoBalance', 'lastUseDate'])->filter(fn ($v) => $v !== '')->all()" />
            @elseif (($ild['data']['faultCode'] ?? null) !== null && ! str_starts_with((string) $ild['message'], 'HTTP'))
                <p class="empty">No NetworkIP account is registered to this number (NetworkIP: {{ $ild['message'] }}).</p>
            @else
                <p class="err">NetworkIP refused the request ({{ $ild['message'] }}){{ str_contains((string) $ild['message'], '403') ? ': usually this server\'s address is not allowed by NetworkIP, or the keys are no longer valid' : '' }}.</p>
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
