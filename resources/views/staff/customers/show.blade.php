@extends('layouts.staff')
@section('title', $customer->name())
@section('content')
    @php
        $admin = auth()->user()->hasRole('admin');
    @endphp
    <x-head :title="$customer->name()" :status="$customer->status" :back="route('staff.customers')" back-label="Customers">
        <x-slot:meta><span>Account <b class="code">{{ $customer->accountLabel() }}</b></span><span>{{ \App\Models\Customer::TYPES[$customer->type ?? 'individual'] ?? 'Individual' }}@if ($customer->business_name) · {{ $customer->business_name }}@endif</span><span>Wallet <b>{{ Fmt::money((int) $customer->wallet_cents) }}</b></span><span>Since <b>{{ Fmt::date($customer->created_at) }}</b></span></x-slot:meta>
        <x-slot:actions>@if ($admin)<a class="btn ghost" href="{{ route('staff.customers.edit', $customer) }}">Edit</a><a class="btn" href="{{ route('staff.customers.activate', $customer) }}">Activate a line</a>@endif</x-slot:actions>
    </x-head>

    <x-section title="Account holder">
        <x-facts cols="2" :items="[
            'Name' => $customer->name(),
            'Contact phone' => $customer->phoneDisplay() ?? '–',
            'Email' => $customer->email ?? '–',
            'Service address' => $customer->address() ?? '–',
        ]" />
    </x-section>

    <x-section title="Account PIN" lead="Read it to the customer only after they have been identified. Every look is recorded with the reason.">
        @if (session('pin'))
            <div class="msg ok" style="margin:0"><b class="code" style="font-size:20px;letter-spacing:.15em">{{ session('pin') }}</b></div>
        @else
            <form method="post" action="{{ route('staff.customers.pin', $customer) }}" class="inline-form">
                @csrf
                <input type="text" name="reason" maxlength="255" placeholder="Reason, e.g. customer called, identified by email" aria-label="Reason" required>
                <button class="btn ghost" type="submit">Show PIN</button>
            </form>
            @error('reason')<div class="err">{{ $message }}</div>@enderror
        @endif
    </x-section>

    <x-section title="Lines" flush>
        @if ($customer->lines->isEmpty())
            <p class="empty">No lines yet.</p>
        @else
            <div class="table-scroll"><table>
                <thead><tr><th>Number</th><th>Status</th><th>Plan</th><th>At the carrier</th><th>Paid through</th><th>Next renewal</th></tr></thead>
                <tbody>
                @foreach ($customer->lines as $l)
                    <tr>
                        <td><a href="{{ route('staff.lines.show', $l) }}"><b>{{ $l->number() }}</b></a><span class="sub code">{{ $l->iccid }}</span></td>
                        <td><x-status :value="$l->status" />@if ($l->byTelgoo5())<span class="sub">Run by Telgoo5</span>@endif</td>
                        <td>{{ $l->plan->name }}</td>
                        <td class="code">{{ $l->carrierPlan?->code ?? '–' }}</td>
                        <td>{{ $l->paid_through ? Fmt::dateTime($l->paid_through) : '–' }}</td>
                        <td>@if (in_array($l->status, ['active', 'hotlined', 'suspended', 'pending_payment'], true))@php($q = app(\App\Billing\RenewalPrice::class)->forLine($l)){{ Fmt::money($q['total']) }}@if ($q['lines'] > 1)<span class="sub">{{ $q['lines'] }} lines on the account</span>@endif @else – @endif</td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
        @endif
        @php($t5Lines = $customer->lines->filter(fn ($l) => $l->byTelgoo5()))
        @if ($t5Lines->isNotEmpty())
            <div style="padding:12px 16px;border-top:1px solid var(--line)">
                @if ($t5Down)<p class="err">Telgoo5 did not answer, so the lines could not be compared: {{ $t5Down }}</p>@endif
                @foreach ($t5Lines as $l)
                    <div class="inline-form" style="flex-wrap:wrap;gap:8px;margin:6px 0">
                        <span><b>{{ $l->number() }}</b>:
                            @if ($l->t5_diff)
                                <span class="err" style="display:inline">out of step with Telgoo5 ({{ \App\Http\Controllers\Staff\Telgoo5Controller::describe($l->t5_diff) }})</span>
                            @elseif ($l->t5_checked_at)
                                matches Telgoo5 ({{ Fmt::dateTime($l->t5_checked_at) }})
                            @else
                                not compared with Telgoo5 yet
                            @endif
                        </span>
                        <form method="post" action="{{ route('staff.lines.telgoo5.check', $l) }}">@csrf<button class="btn ghost" type="submit">Check with Telgoo5</button></form>
                        @if ($l->t5_diff && $admin)
                            <form method="post" action="{{ route('staff.lines.telgoo5.take', $l) }}" data-confirm="Put Telgoo5's values on this BSS line? Telgoo5 is not changed.">@csrf<button class="btn" type="submit">Take Telgoo5's values</button></form>
                        @endif
                    </div>
                @endforeach
            </div>
        @endif
    </x-section>

    <x-section title="Account wallet" :lead="'Every payment goes in; renewals, activations and plan changes are taken from it. A renewal the wallet cannot pay suspends the line. Balance: '.Fmt::money((int) $customer->wallet_cents).'.'">
        @if ($admin)
            <div class="form-grid" style="grid-template-columns:1fr 1fr">
                <form method="post" action="{{ route('staff.accounts.payment', $customer) }}">
                    @csrf
                    <div class="block-label">Add a payment</div>
                    <div class="inline-form" style="flex-wrap:wrap;gap:8px">
                        <input type="number" name="amount" step="0.01" min="0.01" max="5000" placeholder="Amount $" required aria-label="Amount" style="max-width:130px">
                        <select name="method" aria-label="Paid by"><option value="cash">Cash</option><option value="card">Card at the store</option><option value="other">Other</option></select>
                        <input type="text" name="note" maxlength="200" placeholder="Note (optional)" aria-label="Note">
                        <button class="btn" type="submit">Add payment</button>
                    </div>
                </form>
                <form method="post" action="{{ route('staff.accounts.adjust', $customer) }}" data-confirm="Save this wallet adjustment?">
                    @csrf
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

    <x-section title="Account details">
        <x-facts cols="2" :items="[
            'Type' => (\App\Models\Customer::TYPES[$customer->type ?? 'individual'] ?? 'Individual').($customer->business_name ? ' · '.$customer->business_name : ''),
            'Language' => ($customer->language ?? 'en') === 'es' ? 'Spanish' : 'English',
            'Dealer / store' => trim(($customer->dealer_ref ?? '–').' / '.($customer->store_ref ?? '–')),
            'Autopay' => $customer->autopay ? 'On' : 'Off (cards and autopay come with the payment gateways)',
            'Port-out PIN' => $customer->port_out_pin ? 'Set' : 'Not set',
        ]" />
        @if (session('port_out_pin'))<div class="msg ok" style="margin-top:10px">Port-out PIN: <b class="code" style="letter-spacing:.12em">{{ session('port_out_pin') }}</b></div>@endif
        @if ($customer->port_out_pin && ! session('port_out_pin'))
            <form method="post" action="{{ route('staff.accounts.port-out-pin', $customer) }}" class="inline-form" style="margin-top:10px">@csrf
                <input type="text" name="reason" maxlength="255" placeholder="Reason, e.g. customer moving to another carrier, identified" aria-label="Reason" required>
                <button class="btn ghost" type="submit">Show port-out PIN</button></form>
        @endif
        @if ($admin)
            <details class="edit-block" style="margin-top:12px"><summary class="edit-summary">Change account details</summary>
                <form method="post" action="{{ route('staff.accounts.details', $customer) }}">@csrf
                    <div class="form-grid">
                        <div class="field"><label>Type</label><select name="type">@foreach (\App\Models\Customer::TYPES as $k => $v)<option value="{{ $k }}" @selected(($customer->type ?? 'individual') === $k)>{{ $v }}</option>@endforeach</select></div>
                        <div class="field"><label>Business name</label><input type="text" name="business_name" value="{{ old('business_name', $customer->business_name) }}" maxlength="120">@error('business_name')<div class="err">{{ $message }}</div>@enderror</div>
                        <div class="field"><label>Language</label><select name="language"><option value="en" @selected(($customer->language ?? 'en') === 'en')>English</option><option value="es" @selected($customer->language === 'es')>Spanish</option></select></div>
                        <div class="field"><label>Dealer</label><input type="text" name="dealer_ref" value="{{ $customer->dealer_ref }}" maxlength="40"></div>
                        <div class="field"><label>Store</label><input type="text" name="store_ref" value="{{ $customer->store_ref }}" maxlength="40"></div>
                        <div class="field"><label>New port-out PIN (optional)</label><input type="password" name="port_out_pin" inputmode="numeric" maxlength="10" autocomplete="new-password">@error('port_out_pin')<div class="err">{{ $message }}</div>@enderror</div>
                    </div>
                    <div class="form-foot"><button class="btn" type="submit">Save</button></div>
                </form></details>
        @endif
    </x-section>

    <x-section title="Authorized users" lead="People the account holder allows to manage the account." flush>
        @if ($customer->contacts->isEmpty())<p class="empty">None.</p>@else
            <div class="table-scroll"><table>
                <thead><tr><th>Name</th><th>Phone</th><th>Email</th><th>Notices</th><th></th></tr></thead>
                <tbody>@foreach ($customer->contacts as $ct)
                    <tr><td>{{ $ct->name() }}</td><td>{{ $ct->phone ? preg_replace('/^(\d{3})(\d{3})(\d{4})$/', '($1) $2-$3', $ct->phone) : '–' }}</td><td>{{ $ct->email ?? '–' }}</td>
                        <td>{{ implode(', ', array_filter([$ct->sms_opt_in ? 'SMS' : null, $ct->email_opt_in ? 'Email' : null])) ?: 'None' }}</td>
                        <td>@if ($admin)<form method="post" action="{{ route('staff.accounts.contacts.remove', [$customer, $ct]) }}" data-confirm="Remove {{ $ct->name() }}?">@csrf<button class="btn ghost sm" type="submit">Remove</button></form>@endif</td></tr>
                @endforeach</tbody>
            </table></div>
        @endif
        @if ($admin)
            <details class="edit-block" style="margin:12px 18px 16px"><summary class="edit-summary">Add an authorized user</summary>
                <form method="post" action="{{ route('staff.accounts.contacts.add', $customer) }}">@csrf
                    <div class="form-grid">
                        <div class="field"><label>First name</label><input type="text" name="first_name" maxlength="60" required></div>
                        <div class="field"><label>Last name</label><input type="text" name="last_name" maxlength="60" required></div>
                        <div class="field"><label>Phone</label><input type="text" name="phone" inputmode="numeric" maxlength="14"></div>
                        <div class="field"><label>Email</label><input type="email" name="email" maxlength="150"></div>
                        <div class="field wide checks"><label><input type="hidden" name="sms_opt_in" value="0"><input type="checkbox" name="sms_opt_in" value="1"> SMS notices</label><label><input type="hidden" name="email_opt_in" value="0"><input type="checkbox" name="email_opt_in" value="1"> Email notices</label></div>
                    </div>
                    <div class="form-foot"><button class="btn" type="submit">Add</button></div>
                </form></details>
        @endif
    </x-section>

    <x-section title="Addresses" :lead="'Service address (also the 911 address): '.($customer->address() ?? 'not set').'.'">
        <div class="form-grid" style="grid-template-columns:1fr 1fr">
            @foreach (\App\Models\AccountAddress::KINDS as $kind => $label)
                @php($a = $customer->addresses->firstWhere('kind', $kind))
                <div>
                    <div class="block-label">{{ $label }}</div>
                    <p>{{ $a?->text() ?? 'Not set (the service address is used).' }}</p>
                    @if ($admin)
                        <details class="edit-block"><summary class="edit-summary">{{ $a ? 'Change' : 'Add' }}</summary>
                            <form method="post" action="{{ route('staff.accounts.addresses.save', [$customer, $kind]) }}">@csrf
                                <div class="form-grid">
                                    <div class="field span2"><label>Street</label><input type="text" name="address1" value="{{ $a?->address1 }}" maxlength="100" required></div>
                                    <div class="field"><label>Apt, suite</label><input type="text" name="address2" value="{{ $a?->address2 }}" maxlength="100"></div>
                                    <div class="field"><label>City</label><input type="text" name="city" value="{{ $a?->city }}" maxlength="60" required></div>
                                    <div class="field"><label>State</label><select name="state" required><option value=""></option>@foreach (\App\Customers\CustomerForm::STATES as $st)<option value="{{ $st }}" @selected($a?->state === $st)>{{ $st }}</option>@endforeach</select></div>
                                    <div class="field"><label>ZIP</label><input type="text" name="zip" value="{{ $a?->zip }}" maxlength="5" inputmode="numeric" required></div>
                                    <div class="field wide checks"><label><input type="checkbox" name="address_as_entered" value="1"> Use the address as entered (USPS does not know it)</label></div>
                                </div>
                                <div class="form-foot"><button class="btn" type="submit">Save</button></div>
                            </form>
                            @if ($a)<form method="post" action="{{ route('staff.accounts.addresses.remove', [$customer, $kind]) }}" style="margin-top:6px">@csrf<button class="btn ghost sm" type="submit">Remove</button></form>@endif
                        </details>
                    @endif
                </div>
            @endforeach
        </div>
        @if ($errors->hasAny(['address1', 'city', 'state', 'zip']))<div class="err">{{ $errors->first() }}</div>@endif
    </x-section>
@endsection
