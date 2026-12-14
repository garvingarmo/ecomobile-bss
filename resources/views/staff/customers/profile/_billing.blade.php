{{-- Customer profile > Billing: the account wallet (payments in; renewals, activations and plan changes out) --}}
<div class="pf-grid">
    <x-section title="Wallet" :lead="'Every payment goes in; renewals, activations and plan changes are taken from it. A renewal the wallet cannot pay suspends the line.'" class="full">
        <x-slot:actions><span class="pf-chip light" style="font-size:15px">{{ Fmt::money((int) $c->wallet_cents) }}</span></x-slot:actions>
        @if ($admin)
            <div class="pf-grid">
                <form method="post" action="{{ route('staff.accounts.payment', $c) }}">@csrf
                    <div class="block-label">Add a payment</div>
                    <div class="inline-form" style="flex-wrap:wrap;gap:8px">
                        <input type="number" name="amount" step="0.01" min="0.01" max="5000" placeholder="Amount $" required aria-label="Amount" style="max-width:130px">
                        <select name="method" aria-label="Paid by"><option value="cash">Cash</option><option value="card">Card at the store</option><option value="other">Other</option></select>
                        <input type="text" name="note" maxlength="200" placeholder="Note (optional)" aria-label="Note">
                        <button class="btn" type="submit">Add payment</button>
                    </div>
                </form>
                <form method="post" action="{{ route('staff.accounts.adjust', $c) }}" data-confirm="Save this wallet adjustment?">@csrf
                    <div class="block-label">Adjustment</div>
                    <div class="inline-form" style="flex-wrap:wrap;gap:8px">
                        <select name="direction" aria-label="Credit or debit"><option value="credit">Credit</option><option value="debit">Debit</option></select>
                        <input type="number" name="amount" step="0.01" min="0.01" max="5000" placeholder="Amount $" required aria-label="Amount" style="max-width:130px">
                        <input type="text" name="reason" minlength="5" maxlength="200" placeholder="Reason" required aria-label="Reason">
                        <button class="btn ghost" type="submit">Save</button>
                    </div>
                    @error('amount')<div class="err">{{ $message }}</div>@enderror
                </form>
            </div>
        @endif
        @if ($entries->isEmpty())
            <p class="empty" style="margin-top:12px">No wallet movements yet.</p>
        @else
            <div class="table-scroll" style="margin-top:14px;border:1px solid var(--line);border-radius:10px"><table>
                <thead><tr><th>When</th><th>What</th><th>Line</th><th style="text-align:right">Amount</th><th style="text-align:right">Balance</th><th>By</th><th>Note</th></tr></thead>
                <tbody>
                @foreach ($entries as $e)
                    <tr>
                        <td>{{ Fmt::dateTime($e->created_at) }}</td>
                        <td>{{ \App\Models\WalletEntry::TYPES[$e->type] ?? $e->type }}@if ($e->method)<span class="sub">{{ $e->method }}</span>@endif<span class="sub">{{ $e->channel }}</span></td>
                        <td>{{ $e->line?->msisdn ? $e->line->number() : '–' }}</td>
                        <td style="text-align:right" class="{{ $e->kind === 'credit' ? 'check-ok' : '' }}">{{ $e->kind === 'credit' ? '+' : '−' }}{{ Fmt::money($e->amount_cents) }}</td>
                        <td style="text-align:right">{{ Fmt::money($e->balance_cents) }}</td>
                        <td>{{ \Illuminate\Support\Str::before($e->by, ' <') }}</td>
                        <td class="wrap">{{ $e->note ?? '' }}{{ $e->reference ? ' ('.$e->reference.')' : '' }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
        @endif
    </x-section>
    @php
        $bssCards = \App\Models\CustomerCard::where('customer_id', $c->id)->where('status', 'active')->orderByDesc('is_primary')->orderByDesc('id')->get();
        $canRemove = auth()->user()->hasRole('csr_manager');
        $viaT5 = \App\Payments\Telgoo5Cards::applies($c);
    @endphp
    <x-section title="Cards on file" :lead="$viaT5 ? 'This account is run by Telgoo5: its cards are Telgoo5\'s saved cards (read when this tab opens), added, made main and removed through Telgoo5.' : 'Kept by the card processor; the BSS keeps only brand, last 4, expiry and a reference to charge them.'" flush class="full">
        <x-slot:actions>@if ($viaT5 || app(\App\Payments\Payflow::class)->configured())<a class="btn sm" href="{{ route('staff.cards.new', $c) }}">Add a card</a>@endif</x-slot:actions>
        @error('card')<p class="err" style="margin:12px 18px 0">{{ $message }}</p>@enderror
        @if ($bssCards->isEmpty())
            <p class="empty">No card on file.@if (! $viaT5 && ! app(\App\Payments\Payflow::class)->configured()) Adding cards needs Payflow Pro (Settings > Integrations).@endif</p>
        @else
            <div class="table-scroll"><table>
                <thead><tr><th>Card</th><th>Expires</th><th>Name / billing ZIP</th><th>Processor</th><th>Added</th><th></th></tr></thead>
                <tbody>@foreach ($bssCards as $card)
                    <tr><td><b>{{ $card->label() }}</b>@if ($card->is_primary) <span class="pf-chip light">Main</span>@endif @if ($card->gateway === 'telgoo5' && \App\Payments\Telgoo5Cards::autopayUses($c, $card)) <span class="pf-chip light">Autopay</span>@endif</td>
                        <td>{{ $card->expires() ?? '–' }}@if ($card->expired()) <x-status value="expired" />@endif</td>
                        <td>{{ $card->name ?? '–' }}<span class="sub">{{ $card->billing_zip }}</span></td>
                        <td>{{ \App\Models\CustomerCard::GATEWAYS[$card->gateway] ?? $card->gateway }}@if ($card->checks)<span class="sub">{{ $card->checks }}</span>@endif</td>
                        <td>{{ Fmt::date($card->created_at) }}<span class="sub">{{ \Illuminate\Support\Str::before($card->added_by, ' <') }}</span></td>
                        <td style="white-space:nowrap">
                            @if (! $card->is_primary)<form method="post" action="{{ route('staff.cards.primary', [$c, $card]) }}" class="inline-form">@csrf<button class="btn ghost sm">Make main</button></form>@endif
                            @if ($canRemove)<form method="post" action="{{ route('staff.cards.remove', [$c, $card]) }}" class="inline-form" data-confirm="Remove {{ $card->label() }}?">@csrf<input class="sm" type="text" name="reason" placeholder="Reason" required minlength="3" style="max-width:120px"><button class="btn ghost sm">Remove</button></form>@endif
                        </td></tr>
                @endforeach</tbody>
            </table></div>
        @endif
    </x-section>
    @unless ($viaT5)
        @php
            $chargeable = $bssCards->filter(fn ($k) => in_array($k->gateway, ['stripe', 'payflow'], true) && \App\Payments\CardCharges::enabledFor($k->gateway));
            $charges = \App\Models\CardCharge::with('card')->where('customer_id', $c->id)->latest('id')->limit(20)->get();
        @endphp
        @if ($bssCards->isNotEmpty())
            <x-section title="Charge a card" lead="Charged now and added to the account wallet; renewals and plan changes are then paid from the wallet.">
                @if ($chargeable->isEmpty())
                    <p class="empty" style="margin:0">Card payments are off for these cards' processor (Settings > Integrations > Stripe / Payflow Pro: "Card payments through …").</p>
                @else
                    <form method="post" action="{{ route('staff.cards.charge', $c) }}" class="pf-form" data-confirm="Charge this card now?">@csrf
                        <input type="hidden" name="ref" value="{{ session('card_charge_ref') ?? \Illuminate\Support\Str::uuid() }}">
                        <select name="card" aria-label="Card">@foreach ($chargeable as $k)<option value="{{ $k->id }}" @selected($k->is_primary)>{{ $k->label() }}{{ $k->expires() ? ' · '.$k->expires() : '' }}{{ $k->is_primary ? ' · main' : '' }}</option>@endforeach</select>
                        <input type="number" name="amount" step="0.01" min="1" max="500" required placeholder="Amount $" aria-label="Amount" style="max-width:130px">
                        <input type="text" name="note" maxlength="200" placeholder="Note (optional)" aria-label="Note">
                        <button class="btn" type="submit">Charge card</button>
                    </form>
                @endif
            </x-section>
        @endif
        @if ($charges->isNotEmpty())
            <x-section title="Card charges" flush>
                <div class="table-scroll"><table>
                    <thead><tr><th>When</th><th>Card</th><th style="text-align:right">Amount</th><th>Result</th><th>Reference</th><th></th></tr></thead>
                    <tbody>@foreach ($charges as $ch)
                        <tr><td>{{ Fmt::dateTime($ch->created_at) }}<span class="sub">{{ \Illuminate\Support\Str::before($ch->by, ' <') }}</span></td>
                            <td>{{ $ch->card?->label() }}<span class="sub">{{ \App\Models\CustomerCard::GATEWAYS[$ch->gateway] ?? $ch->gateway }}</span></td>
                            <td style="text-align:right">{{ Fmt::money($ch->amount_cents) }}@if ($ch->refunded_cents)<span class="sub">refunded {{ Fmt::money($ch->refunded_cents) }}</span>@endif</td>
                            <td><x-status :value="$ch->status" />@if ($ch->status !== 'succeeded')<span class="sub">{{ $ch->message }}</span>@endif</td>
                            <td class="code">{{ $ch->gateway_ref ?? '–' }}</td>
                            <td>@if ($canRemove && $ch->refundable() > 0)<form method="post" action="{{ route('staff.cards.refund', [$c, $ch]) }}" class="inline-form" data-confirm="Refund this amount to the card? It is taken from the wallet.">@csrf<input class="sm" type="number" name="amount" step="0.01" min="0.01" max="{{ $ch->refundable() / 100 }}" value="{{ number_format($ch->refundable() / 100, 2, '.', '') }}" style="max-width:90px" aria-label="Refund amount"><input class="sm" type="text" name="reason" required minlength="3" placeholder="Reason" style="max-width:120px"><button class="btn ghost sm">Refund</button></form>@endif</td></tr>
                    @endforeach</tbody>
                </table></div>
            </x-section>
        @endif
    @endunless
    @php
        $t5Lines = $lines->filter(fn ($l) => $l->byTelgoo5());
        $cardLine = $t5Lines->first(fn ($l) => isset($l->t5_data['cards']));
    @endphp
    @if ($t5Lines->isNotEmpty())
        <x-section title="Autopay (Telgoo5)" lead="As Telgoo5 has it: Telgoo5 charges the card. Checked when the profile opens, at most every 10 minutes; turned on, changed or cancelled below." flush>
            <div class="table-scroll"><table>
                <thead><tr><th>Line</th><th>Autopay</th><th>Card</th><th>Next charge</th><th style="text-align:right">Amount</th><th>Checked</th></tr></thead>
                <tbody>@foreach ($t5Lines as $l)
                    @php
                        $a = $l->t5_data['autopay'] ?? null;
                    @endphp
                    <tr><td>{{ $l->numberLabel() }}</td>
                        <td>@if ($a === null)<span class="muted">Not read yet</span>@elseif ($a['on'])<x-status value="on" />@if (! empty($a['plan']))<span class="sub">{{ $a['plan'] }}</span>@endif @else<x-status value="off" />@endif</td>
                        <td>{{ $a && $a['on'] ? trim(($a['payment'] === 'CREDIT_CARD' ? 'Card' : ($a['payment'] ?? '')).' '.(! empty($a['card']) ? '•'.$a['card'] : '')) : '–' }}</td>
                        <td>{{ $a && ! empty($a['next']) ? Fmt::dateTime(\Illuminate\Support\Carbon::parse($a['next'])) : '–' }}</td>
                        <td style="text-align:right">{{ $a && $a['amount_cents'] !== null ? Fmt::money($a['amount_cents']) : '–' }}</td>
                        <td>{{ $a ? \Illuminate\Support\Carbon::parse($a['checked'])->diffForHumans() : '–' }}</td></tr>
                @endforeach</tbody>
            </table></div>
        </x-section>
        @if (auth()->user()->hasRole('csr_manager'))
            @php
                $t5Cards = $bssCards->where('gateway', 'telgoo5')->values();
                $autoOn = $t5Lines->contains(fn ($l) => ! empty($l->t5_data['autopay']['on']));
                $payLines = $t5Lines->filter(fn ($l) => $l->msisdn && in_array($l->status, ['active', 'suspended', 'hotlined'], true));
                $addonList = \App\Models\Plan::where('kind', 'addon')->where('status', 'active')->whereNotNull('t5_plan_code')->orderBy('display_order')->get();
                $apHolder = \App\Payments\Telgoo5Cards::holderLine($c);
            @endphp
            @error('payment')<div class="msg bad full">{{ $message }}</div>@enderror
            <x-section :title="$autoOn ? 'Change or cancel autopay' : 'Turn autopay on'" :lead="'Telgoo5 renews the plan of '.($apHolder?->numberLabel() ?? 'the main line').' from this card. Telgoo5 checks the card first.'">
                <form method="post" action="{{ route('staff.t5pay.autopay-on', $c) }}" autocomplete="off" data-confirm="Turn autopay on with this card?">@csrf
                    @include('staff.customers.profile._card-pick', ['savedAllowed' => true, 'idp' => 'ap-'])
                    <div class="form-foot"><button class="btn" type="submit">{{ $autoOn ? 'Change autopay card' : 'Turn autopay on' }}</button></div>
                </form>
                @if ($autoOn)
                    <form method="post" action="{{ route('staff.t5pay.autopay-off', $c) }}" class="inline-form" style="margin-top:12px" data-confirm="Cancel autopay in Telgoo5?">@csrf
                        <input type="text" name="reason" minlength="3" maxlength="200" required placeholder="Reason" aria-label="Reason"><button class="btn ghost" type="submit">Cancel autopay</button>
                    </form>
                @endif
            </x-section>
            <x-section title="Pay by card" lead="Charged now through Telgoo5: money into the line's wallet (and renew the plan from it), or a top-up add-on.">
                @if ($payLines->isEmpty())
                    <p class="empty" style="margin:0">No line in service to pay for.</p>
                @else
                    <form method="post" action="{{ route('staff.t5pay.pay', $c) }}" autocomplete="off" data-confirm="Charge this card now?">@csrf
                        <input type="hidden" name="ref" value="{{ session('t5_topup_ref') ?? \Illuminate\Support\Str::uuid() }}">
                        <div class="form-grid">
                            <div class="field"><label for="pay-line">Line</label><select id="pay-line" name="line">@foreach ($payLines as $pl)<option value="{{ $pl->id }}" @selected(old('line') == $pl->id)>{{ $pl->numberLabel() }}</option>@endforeach</select></div>
                            <div class="field"><label for="pay-what">For</label><select id="pay-what" name="what"><option value="wallet" @selected(old('what') !== 'addon')>Money into the wallet</option><option value="addon" @selected(old('what') === 'addon')>A top-up add-on</option></select></div>
                            <div class="field"><label for="pay-amt">Amount (wallet)</label><input type="number" id="pay-amt" name="amount" value="{{ old('amount') }}" step="0.01" min="1" max="200" placeholder="$"></div>
                            <div class="field"><label for="pay-addon">Add-on</label><select id="pay-addon" name="addon"><option value="">–</option>@foreach ($addonList as $ad)<option value="{{ $ad->code }}" @selected(old('addon') === $ad->code)>{{ $ad->name }} · {{ Fmt::money(app(\App\Plans\PlanPricing::class)->current($ad)['price'] ?? 0) }}</option>@endforeach</select></div>
                            <div class="field wide checks"><label><input type="checkbox" name="renew" value="1"> Then renew the plan from the wallet</label></div>
                        </div>
                        @include('staff.customers.profile._card-pick', ['savedAllowed' => true, 'idp' => 'pay-'])
                        <div class="form-foot"><button class="btn" type="submit">Charge card</button></div>
                        <p class="hint">Money into the wallet needs a typed card (Telgoo5's API has no saved-card option there); add-ons can use a saved card.</p>
                    </form>
                @endif
            </x-section>
        @endif

    @else
        @php
            $apCard = \App\Billing\Autopay::card($c);
            $apHours = (int) \App\Support\Settings::get('plans.autopay_hours_before');
            $apNext = $c->lines->filter(fn ($l) => in_array($l->status, ['active', 'hotlined'], true) && $l->paid_through)->sortBy('paid_through')->first();
            $apLast = \App\Models\CardCharge::where('customer_id', $c->id)->where('reference', 'like', 'autopay-%')->latest('id')->first();
            try {
                $apPrice = $apNext && $apNext->plan->autopay_allowed !== false ? app(\App\Billing\RenewalPrice::class)->forLine($apNext, null, true) : null;
            } catch (\Throwable) {
                $apPrice = null;
            }
        @endphp
        <x-section title="Autopay" :lead="'Before a plan expires ('.$apHours.' h), the main card is charged for what the wallet is short of; the line then renews from the wallet. A declined card is tried again daily until expiry.'">
            <x-slot:actions><span class="pf-chip {{ $c->autopay ? '' : 'grey' }}">{{ $c->autopay ? 'On' : 'Off' }}</span></x-slot:actions>
            @error('autopay')<p class="err" style="margin:0 0 10px">{{ $message }}</p>@enderror
            <x-facts cols="2" :items="[
                'Card it charges' => $apCard ? $apCard->label().($apCard->expires() ? ' · expires '.$apCard->expires() : '') : 'None yet (add a card; its processor\'s card payments must be on)',
                'Next renewal' => $apNext ? $apNext->numberLabel().' on '.Fmt::dateTime($apNext->paid_through).($c->autopay ? ' · charged from '.Fmt::dateTime($apNext->paid_through->copy()->subHours($apHours)) : '') : '–',
                'Renewal with autopay' => $apPrice ? Fmt::money($apPrice['total']).($apPrice['discount'] ? ' (autopay discount '.Fmt::money($apPrice['discount']).' off the plan price)' : ' (this plan has no autopay discount)') : ($apNext ? 'This plan does not allow autopay' : '–'),
                'Last autopay charge' => $apLast ? Fmt::money($apLast->amount_cents).' · '.Fmt::label($apLast->status).' · '.Fmt::dateTime($apLast->created_at).($apLast->status !== 'succeeded' ? ' ('.$apLast->message.')' : '') : 'None yet',
            ]" />
            @if (auth()->user()->hasRole('csr_manager'))
                <form method="post" action="{{ route('staff.accounts.autopay', $c) }}" class="inline-form" style="margin-top:12px" data-confirm="{{ $c->autopay ? 'Turn autopay off?' : 'Turn autopay on with this card?' }}">@csrf
                    <input type="hidden" name="on" value="{{ $c->autopay ? 0 : 1 }}">
                    <input type="text" name="reason" minlength="3" maxlength="200" required placeholder="Reason" aria-label="Reason">
                    <button class="btn {{ $c->autopay ? 'ghost' : '' }}" type="submit" @disabled(! $c->autopay && ! $apCard)>{{ $c->autopay ? 'Turn autopay off' : 'Turn autopay on' }}</button>
                </form>
            @endif
        </x-section>
    @endif
</div>
