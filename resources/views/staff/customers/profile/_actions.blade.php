{{--
    Line actions (admin), the same cards for every line (owner, Dec 9 2026): a line flagged as run by Telgoo5 sends them to
    Telgoo5, any other line to the BSS. Expects $l (the line), $t5Line, $c, $esim.
--}}
@php
    $n = (string) $l->msisdn;
    $canTopUp = in_array($l->status, ['pending_payment', 'active', 'hotlined', 'suspended'], true);
    $ref = session('t5_topup_ref');
    $addons = $t5Line ? \App\Models\Plan::where('kind', 'addon')->where('status', 'active')->whereNotNull('t5_plan_code')->orderBy('display_order')->get()
        ->filter(fn ($a) => ($a->networks ?? []) === [] || array_intersect((array) $a->networks, (array) $l->carrier->networks)) : collect();
    $plans = $t5Line ? collect() : \App\Http\Controllers\Staff\LineController::plans($l->carrier_id);
@endphp
<div class="full">
    <div class="sub-title" style="margin:4px 0 10px">Line actions{{ $t5Line ? ' · sent to Telgoo5' : '' }}</div>
    <div class="pf-grid">
        <x-section title="Top up / renew" :lead="$t5Line ? 'Cash already taken: the amount goes onto the line (a family member\'s renewal goes to the main line). Only Dispatched, Active or Suspend.' : 'Takes the plan price from the account wallet (a payment is added first for what the wallet is short of).'">
            @if (! $canTopUp || ($t5Line && ! $n))
                <p class="empty" style="margin:0">This line cannot be topped up now ({{ Fmt::label($l->status) }}).</p>
            @elseif ($t5Line)
                <form method="post" action="{{ route('staff.telgoo5.top-up') }}" autocomplete="off" data-confirm="Add this amount to {{ $l->number() }}?" class="pf-form">@csrf
                    <input type="hidden" name="number" value="{{ $n }}"><input type="hidden" name="ref" value="{{ $ref }}">
                    <input type="number" name="amount" step="0.01" min="1" max="200" required placeholder="Amount $" aria-label="Amount">
                    <input type="text" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="7" required placeholder="Authenticator code" aria-label="Authenticator code">
                    <input type="text" name="reason" minlength="3" maxlength="200" required placeholder="Reason" aria-label="Reason">
                    <button class="btn" type="submit">Top up</button>
                    @error('code')<div class="err">{{ $message }}</div>@enderror
                </form>
            @else
                <form method="post" action="{{ route('staff.lines.top-up', $l) }}" data-confirm="Renew {{ $l->number() }} with this plan?" class="pf-form">@csrf
                    <select name="plan" aria-label="Plan">@foreach ($plans as $p)<option value="{{ $p->id }}" @selected($p->id === $l->plan_id)>{{ $p->name }}</option>@endforeach</select>
                    <select name="method" aria-label="Paid by"><option value="cash">Cash</option><option value="card">Card at the store</option><option value="other">Other</option></select>
                    <button class="btn" type="submit">Top up</button>
                </form>
            @endif
        </x-section>

        <x-section title="Give a top-up" lead="Data or international calling. Paid: the money was taken. Free: payment skipped; your reason is kept.">
            @if ($t5Line)
                @if (in_array($l->status, ['active', 'suspended'], true) && $addons->isNotEmpty() && $n)
                    <form method="post" action="{{ route('staff.telgoo5.give-topup') }}" autocomplete="off" data-confirm="Give this top-up to {{ $l->number() }}?" class="pf-form">@csrf
                        <input type="hidden" name="number" value="{{ $n }}"><input type="hidden" name="ref" value="{{ $ref }}">
                        <select name="addon" aria-label="Top-up">@foreach ($addons as $a)<option value="{{ $a->code }}">{{ $a->name }} · {{ Fmt::money(app(\App\Plans\PlanPricing::class)->current($a)['price'] ?? 0) }}</option>@endforeach</select>
                        <select name="free" aria-label="Paid or free"><option value="0">Paid (money taken)</option><option value="1">Free (skip payment)</option></select>
                        <input type="text" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="7" required placeholder="Authenticator code" aria-label="Authenticator code">
                        <input type="text" name="reason" minlength="3" maxlength="200" required placeholder="Reason" aria-label="Reason">
                        <button class="btn" type="submit">Give top-up</button>
                    </form>
                @else
                    <p class="empty" style="margin:0">{{ $addons->isEmpty() ? 'No top-ups for this network in the BSS.' : 'A top-up needs an active line.' }}</p>
                @endif
            @elseif ($l->ildAccount)
                <p style="margin:0">International calling top-ups are on the <a href="{{ route('staff.lines.show', $l) }}">line page</a>. Data top-ups for BSS lines come with step 2.</p>
            @else
                <p class="empty" style="margin:0">Top-ups for lines the BSS runs come with step 2.</p>
            @endif
        </x-section>

        <x-section title="Wi-Fi Calling" :lead="$t5Line ? 'ON is sent OFF then ON, with the service address as the 911 address.' : 'At the carrier, with the 911 address.'">
            @if ($t5Line)
                <form method="post" action="{{ route('staff.telgoo5.line-change') }}" data-confirm="Change Wi-Fi Calling on {{ $l->number() }}?" class="pf-form">@csrf
                    <input type="hidden" name="number" value="{{ $n }}">
                    <select name="change" aria-label="Wi-Fi Calling"><option value="wifi_on">Turn on</option><option value="wifi_off">Turn off</option></select>
                    <input type="text" name="reason" minlength="3" maxlength="200" required placeholder="Reason" aria-label="Reason">
                    <button class="btn ghost" type="submit">Save</button>
                </form>
            @else
                <form method="post" action="{{ route('staff.lines.wifi-calling', $l) }}" data-confirm="Change Wi-Fi Calling on {{ $l->number() }}?" class="pf-form">@csrf
                    <select name="action" aria-label="Wi-Fi Calling"><option value="add">Turn on</option><option value="remove">Turn off</option><option value="check">Check at the carrier</option></select>
                    <button class="btn ghost" type="submit">Save</button>
                </form>
            @endif
        </x-section>

        <x-section title="Suspend / restore" lead="Lost or stolen phone, or the customer asks: a hotline is added; the plan and renewals continue.">
            @if ($t5Line)
                <p class="empty" style="margin:0">Through Telgoo5's own screens for now; comes with step 2.</p>
            @elseif ($l->hotlined)
                <form method="post" action="{{ route('staff.lines.unsuspend', $l) }}" data-confirm="Lift the suspension on {{ $l->number() }}?" class="pf-form">@csrf<button class="btn ghost" type="submit">Restore</button></form>
            @elseif ($l->status === 'active')
                <form method="post" action="{{ route('staff.lines.suspend', $l) }}" data-confirm="Suspend {{ $l->number() }}?" class="pf-form">@csrf
                    <select name="reason" aria-label="Why">@foreach (\App\Lines\LineService::HOTLINE_REASONS as $k => $label)<option value="{{ $k }}">{{ $label }}</option>@endforeach</select>
                    <button class="btn ghost" type="submit">Suspend</button>
                </form>
            @else
                <p class="empty" style="margin:0">Only an active line can be suspended.</p>
            @endif
        </x-section>

        <x-section title="MDN change" lead="A new phone number; the current one is lost.">
            @if ($t5Line && $n)
                <form method="post" action="{{ route('staff.telgoo5.line-change') }}" data-confirm="Give {{ $l->number() }} a NEW phone number? The current number is lost." class="pf-form">@csrf
                    <input type="hidden" name="number" value="{{ $n }}"><input type="hidden" name="change" value="number">
                    <input type="text" name="zip" inputmode="numeric" maxlength="5" placeholder="ZIP for the new number (optional)" aria-label="ZIP">
                    <input type="text" name="reason" minlength="3" maxlength="200" required placeholder="Reason" aria-label="Reason">
                    <button class="btn ghost" type="submit">Change number</button>
                </form>
            @else
                <p class="empty" style="margin:0">For lines the BSS runs: comes with step 2.</p>
            @endif
        </x-section>

        <x-section title="SIM / eSIM swap" lead="The number stays; the old SIM stops working.">
            @if ($t5Line && $n)
                <form method="post" action="{{ route('staff.telgoo5.line-change') }}" data-confirm="Change the SIM of {{ $l->number() }}? The old SIM stops working." class="pf-form">@csrf
                    <input type="hidden" name="number" value="{{ $n }}">
                    <select name="change" aria-label="SIM or eSIM"><option value="sim">New physical SIM</option><option value="esim">New eSIM</option></select>
                    <input type="text" name="new_sim" inputmode="numeric" maxlength="22" placeholder="New SIM number (physical)" aria-label="New SIM number">
                    <select name="sim_reason" aria-label="Why">@foreach (\App\Telgoo5\Bridge::SIM_REASONS as $k => [$label])<option value="{{ $k }}">{{ $label }}</option>@endforeach</select>
                    <input type="text" name="reason" minlength="3" maxlength="200" required placeholder="Reason" aria-label="Reason">
                    <button class="btn ghost" type="submit">Change SIM</button>
                </form>
            @else
                <p class="empty" style="margin:0">For lines the BSS runs: comes with step 2 (with a second person approving).</p>
            @endif
        </x-section>
    </div>
</div>
