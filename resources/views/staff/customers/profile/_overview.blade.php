{{-- Customer profile > Overview: customer information, account and IDs, notification settings, PINs, people, addresses --}}
@php
    $pinned = $notes->where('pinned', true)->whereNull('voided_at');
    $netipIds = $lines->map(fn ($l) => $l->ildAccount?->netip_account_id ?? ($l->t5_data['netip_account'] ?? null))->filter()->unique();
@endphp
@if ($pinned->isNotEmpty())
    <div class="pf-stack">
        @foreach ($pinned as $n)
            <div class="note pinned"><div class="note-top"><b>📌 {{ \App\Models\CustomerNote::TYPES[$n->type] ?? $n->type }}</b><span>{{ Fmt::dateTime($n->created_at) }} · {{ \Illuminate\Support\Str::before($n->by, ' <') }}</span></div><div class="note-body">{{ $n->body }}</div></div>
        @endforeach
    </div>
@endif
<div class="pf-grid">
    {{-- the customer and every address together, at the top (owner, Dec 14 2026) --}}
    <x-section title="Customer information" class="full">
        <x-slot:actions>@if ($admin)<a class="btn ghost sm" href="{{ route('staff.customers.edit', $c) }}">Edit</a>@endif</x-slot:actions>
        <x-facts :cols="2" :items="[
            'Name' => $c->name(),
            'Date of birth' => $c->dob ? Fmt::date($c->dob) : null,
            'Email' => $c->email,
            'Phone number' => $c->phoneDisplay(),
            'Language' => ($c->language ?? 'en') === 'es' ? 'Spanish' : 'English',
        ]" />
        <div class="block-label" style="margin:18px 0 4px">Addresses</div>
        <p class="hint" style="margin:0 0 10px">The physical address is also the 911 address: lines without their own E911 address use it for Wi-Fi Calling.</p>
        <div class="pf-grid" style="grid-template-columns:repeat(auto-fit, minmax(220px, 1fr))">
            <div class="addr-col">
                <div class="block-label">Physical address (911)</div>
                <p style="margin:0 0 6px">{{ $c->address() ?? 'Not set.' }}</p>
                @if ($admin)
                    <details class="edit-block" @if ($errors->hasAny(['address1', 'city', 'state', 'zip']) && old('_physical')) open @endif><summary class="edit-summary">Change</summary>
                        <form method="post" action="{{ route('staff.accounts.physical', $c) }}" data-confirm="Change the physical (911) address?">@csrf
                            <input type="hidden" name="_physical" value="1">
                            <div class="form-grid">
                                <div class="field span2"><label>Street</label><input type="text" name="address1" value="{{ old('_physical') ? old('address1') : $c->address1 }}" maxlength="100" required placeholder="Start typing the address"></div>
                                <div class="field"><label>Apt, suite</label><input type="text" name="address2" value="{{ old('_physical') ? old('address2') : $c->address2 }}" maxlength="100"></div>
                                <div class="field"><label>City</label><input type="text" name="city" value="{{ old('_physical') ? old('city') : $c->city }}" maxlength="60" required></div>
                                <div class="field"><label>State</label><select name="state" required><option value=""></option>@foreach (\App\Customers\CustomerForm::STATES as $st)<option value="{{ $st }}" @selected((old('_physical') ? old('state') : $c->state) === $st)>{{ $st }}</option>@endforeach</select></div>
                                <div class="field"><label>ZIP</label><input type="text" name="zip" value="{{ old('_physical') ? old('zip') : $c->zip }}" maxlength="5" inputmode="numeric" required></div>
                                <div class="field wide checks"><label><input type="checkbox" name="address_as_entered" value="1"> Use the address as entered (USPS does not know it)</label></div>
                            </div>
                            <div class="form-foot"><button class="btn" type="submit">Save</button></div>
                        </form>
                    </details>
                @endif
            </div>
            @foreach (\App\Models\AccountAddress::KINDS as $kind => $label)
                @php
                    $a = $c->addresses->firstWhere('kind', $kind);
                @endphp
                <div class="addr-col">
                    <div class="block-label">{{ $label }}</div>
                    <p style="margin:0 0 6px">{{ $a?->text() ?? 'Not set (the physical address is used).' }}</p>
                    @if ($admin)
                        <details class="edit-block"><summary class="edit-summary">{{ $a ? 'Change' : 'Add' }}</summary>
                            <form method="post" action="{{ route('staff.accounts.addresses.save', [$c, $kind]) }}">@csrf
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
                            @if ($a)<form method="post" action="{{ route('staff.accounts.addresses.remove', [$c, $kind]) }}" style="margin-top:6px">@csrf<button class="btn ghost sm" type="submit">Remove</button></form>@endif
                        </details>
                        @if ($a && $a->text() !== $c->address())
                            <form method="post" action="{{ route('staff.accounts.physical', $c) }}" data-confirm="Make {{ $a->text() }} the physical (911) address too?" style="margin-top:6px">@csrf
                                @foreach (['address1', 'address2', 'city', 'state', 'zip'] as $f)<input type="hidden" name="{{ $f }}" value="{{ $a->$f }}">@endforeach
                                <input type="hidden" name="address_as_entered" value="1">
                                <button class="btn ghost sm" type="submit">Use as the physical address</button>
                            </form>
                        @endif
                    @endif
                </div>
            @endforeach
        </div>
        @if ($errors->hasAny(['address1', 'city', 'state', 'zip']))<div class="err">{{ $errors->first() }}</div>@endif
    </x-section>

    <x-section title="Account and IDs">
        <x-facts :items="[
            'EcoMobile account number' => $c->accountLabel(),
            'EcoMobile enrollment ID' => $lines->pluck('enrollment_id')->filter()->implode(', ') ?: null,
            'NetIP account ID' => $netipIds->implode(', ') ?: null,
            'Run by Telgoo5' => $c->managed_by === 'telgoo5' ? 'Yes' : 'No',
            'Telgoo5 account number' => $c->t5_account_number,
            'Telgoo5 enrollment ID' => $c->t5_enrollment_id,
            'Account activation date' => $activated ? Fmt::date($activated) : null,
            'Dealer / store' => trim(($c->dealer_ref ?? '–').' / '.($c->store_ref ?? '–')),
        ]" />
        @if ($admin)
            <details class="edit-block" style="margin-top:12px"><summary class="edit-summary">Change date of birth and Telgoo5 IDs</summary>
                <form method="post" action="{{ route('staff.profile.identity', $c) }}">@csrf
                    <div class="form-grid">
                        <div class="field"><label for="dob">Date of birth</label><input type="date" id="dob" name="dob" value="{{ old('dob', $c->dob?->format('Y-m-d')) }}">@error('dob')<div class="err">{{ $message }}</div>@enderror</div>
                        <div class="field"><label for="t5a">Telgoo5 account number</label><input type="text" id="t5a" name="t5_account_number" value="{{ $c->t5_account_number }}" maxlength="30"></div>
                        <div class="field"><label for="t5e">Telgoo5 enrollment ID</label><input type="text" id="t5e" name="t5_enrollment_id" value="{{ $c->t5_enrollment_id }}" maxlength="20"></div>
                        <div class="field"><label for="t5c">Telgoo5 customer ID</label><input type="text" id="t5c" name="t5_customer_id" value="{{ $c->t5_customer_id }}" maxlength="30"></div>
                        <div class="field wide checks"><label><input type="checkbox" name="telgoo5" value="1" @checked($c->managed_by === 'telgoo5')> Run by Telgoo5 (until Telgoo5 is retired)</label><div class="hint">The account's lines follow: unticked, they are run by the BSS (straight to the carrier). One line can also be moved on its own (Lines → Edit line details).</div></div>
                    </div>
                    <div class="form-foot"><button class="btn" type="submit">Save</button></div>
                </form>
            </details>
            <details class="edit-block" style="margin-top:8px"><summary class="edit-summary">Change account details</summary>
                <form method="post" action="{{ route('staff.accounts.details', $c) }}">@csrf
                    <div class="form-grid">
                        <div class="field"><label>Type</label><select name="type">@foreach (\App\Models\Customer::TYPES as $k => $label)<option value="{{ $k }}" @selected(($c->type ?? 'individual') === $k)>{{ $label }}</option>@endforeach</select></div>
                        <div class="field"><label>Business name</label><input type="text" name="business_name" value="{{ old('business_name', $c->business_name) }}" maxlength="120">@error('business_name')<div class="err">{{ $message }}</div>@enderror</div>
                        <div class="field"><label>Language</label><select name="language"><option value="en" @selected(($c->language ?? 'en') === 'en')>English</option><option value="es" @selected($c->language === 'es')>Spanish</option></select></div>
                        <div class="field"><label>Dealer</label><input type="text" name="dealer_ref" value="{{ $c->dealer_ref }}" maxlength="40"></div>
                        <div class="field"><label>Store</label><input type="text" name="store_ref" value="{{ $c->store_ref }}" maxlength="40"></div>
                        <div class="field"><label>New port-out PIN (optional)</label><input type="password" name="port_out_pin" inputmode="numeric" maxlength="10" autocomplete="new-password">@error('port_out_pin')<div class="err">{{ $message }}</div>@enderror</div>
                    </div>
                    <div class="form-foot"><button class="btn" type="submit">Save</button></div>
                </form>
            </details>
        @endif
    </x-section>

    <x-section title="Notification settings" lead="What the customer agreed to receive. Transactional: payments, renewals, line changes. Marketing: offers.">
        <form method="post" action="{{ route('staff.profile.notifications', $c) }}">@csrf
            <div class="pf-switches">
                @foreach (\App\Models\Customer::NOTIFY as $k => $label)
                    <label class="pf-switch"><span>{{ $label }}</span><input type="checkbox" name="{{ $k }}" value="1" @checked($c->$k) role="switch"></label>
                @endforeach
            </div>
            <div class="form-foot" style="margin-top:10px"><button class="btn sm" type="submit">Save settings</button></div>
        </form>
    </x-section>

    <x-section title="PINs" lead="Read a PIN to the customer only once they are identified. Every look is recorded with the reason.">
        <div class="block-label">Account PIN</div>
        @if (session('pin'))
            <div class="msg ok" style="margin:0 0 12px"><b class="code" style="font-size:20px;letter-spacing:.15em">{{ session('pin') }}</b></div>
        @else
            <form method="post" action="{{ route('staff.customers.pin', $c) }}" class="inline-form" style="margin-bottom:12px">@csrf
                <input type="text" name="reason" maxlength="255" placeholder="Reason, e.g. customer forgot it, identified" aria-label="Reason for showing the account PIN" required>
                <button class="btn ghost sm" type="submit">Show PIN</button>
            </form>
        @endif
        <div class="block-label">Port-out PIN</div>
        @if (session('port_out_pin'))
            <div class="msg ok" style="margin:0"><b class="code" style="letter-spacing:.12em">{{ session('port_out_pin') }}</b></div>
        @elseif ($c->port_out_pin)
            <form method="post" action="{{ route('staff.accounts.port-out-pin', $c) }}" class="inline-form">@csrf
                <input type="text" name="reason" maxlength="255" placeholder="Reason, e.g. moving to another carrier" aria-label="Reason for showing the port-out PIN" required>
                <button class="btn ghost sm" type="submit">Show port-out PIN</button>
            </form>
        @else
            <p class="muted" style="margin:0">Not set.</p>
        @endif
    </x-section>

    <x-section title="Authorized users" lead="People the account holder allows to manage the account." flush class="full">
        @if ($c->contacts->isEmpty())<p class="empty">None.</p>@else
            <div class="table-scroll"><table>
                <thead><tr><th>Name</th><th>Phone</th><th>Email</th><th>Notices</th><th></th></tr></thead>
                <tbody>@foreach ($c->contacts as $ct)
                    <tr><td>{{ $ct->name() }}</td><td>{{ $ct->phone ? preg_replace('/^(\d{3})(\d{3})(\d{4})$/', '($1) $2-$3', $ct->phone) : '–' }}</td><td>{{ $ct->email ?? '–' }}</td>
                        <td>{{ implode(', ', array_filter([$ct->sms_opt_in ? 'SMS' : null, $ct->email_opt_in ? 'Email' : null])) ?: 'None' }}</td>
                        <td>@if ($admin)<form method="post" action="{{ route('staff.accounts.contacts.remove', [$c, $ct]) }}" data-confirm="Remove {{ $ct->name() }}?">@csrf<button class="btn ghost sm" type="submit">Remove</button></form>@endif</td></tr>
                @endforeach</tbody>
            </table></div>
        @endif
        @if ($admin)
            <details class="edit-block" style="margin:12px 18px 16px"><summary class="edit-summary">Add an authorized user</summary>
                <form method="post" action="{{ route('staff.accounts.contacts.add', $c) }}">@csrf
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

</div>
