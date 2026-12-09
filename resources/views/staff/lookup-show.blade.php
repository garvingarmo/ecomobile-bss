@extends('layouts.staff')
@section('title', $customer->name())
@section('content')
    @php($admin = auth()->user()->hasRole('admin'))
    <x-head :title="$customer->name()" :lead="'Account '.$customer->account_number.' · '.($customer->managed_by === 'telgoo5' ? 'run by Telgoo5' : 'run by the BSS')">
        <x-slot:actions>
            <a class="btn ghost" href="{{ route('staff.lookup', ['q' => $q]) }}">New search</a>
            <a class="btn ghost" href="{{ route('staff.customers.show', $customer) }}">Account page</a>
            @if ($admin)<a class="btn ghost" href="{{ route('staff.customers.edit', $customer) }}">Edit details</a>@endif
        </x-slot:actions>
    </x-head>

    <div class="row2">
        <x-section title="Account">
            <x-facts :items="array_filter([
                'Status' => ucfirst($customer->status),
                'Type' => $customer->type === 'business' ? 'Business'.($customer->business_name ? ': '.$customer->business_name : '') : 'Individual',
                'Phone' => $customer->phone,
                'Email' => $customer->email,
                'Service address' => trim($customer->address1.' '.$customer->address2.', '.$customer->city.' '.$customer->state.' '.$customer->zip, ' ,') ?: null,
                'Language' => $customer->language,
                'Autopay' => $customer->autopay ? 'On' : 'Off',
                'Wallet' => Fmt::money((int) $customer->wallet_cents),
                'Telgoo5 enrollment' => $customer->t5_enrollment_id,
                'Contacts' => $customer->contacts->count() ? $customer->contacts->count().' (on the account page)' : null,
            ], fn ($v) => $v !== null && $v !== '')" />
        </x-section>

        <x-section title="Lines on the account" flush>
            <div class="table-scroll"><table>
                <tbody>
                @foreach ($customer->lines as $l)
                    <tr @if ($line && $l->id === $line->id) style="background:var(--field)" @endif>
                        <td><a href="{{ route('staff.lookup.show', ['customer' => $customer->id, 'line' => $l->id, 'q' => $q]) }}"><b>{{ $l->number() ?: 'no number yet' }}</b></a><span class="sub">{{ $l->carrier?->name }}@if ($l->byTelgoo5()) · run by Telgoo5 @endif</span></td>
                        <td><x-status :value="$l->status" /></td>
                        <td>{{ $l->plan?->name }}<span class="sub">{{ $l->paid_through ? 'paid through '.$l->paid_through->toDateString() : '' }}</span></td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
        </x-section>
    </div>

    @if ($line)
        <x-section :title="'Line '.($line->number() ?: '(no number yet)')" :lead="$line->byTelgoo5() ? 'Run by Telgoo5: its actions go through Telgoo5.' : 'Run by the BSS.'">
            <x-facts :items="array_filter([
                'Status' => ucfirst(str_replace('_', ' ', $line->status)).($line->hotlined ? ' (suspended by request)' : ''),
                'Plan' => $line->plan?->name,
                'Paid through' => $line->paid_through?->toDateString(),
                'Network' => $line->carrier?->name,
                'SIM' => $line->iccid ? '…'.substr($line->iccid, -4) : null,
                'IMEI' => $line->imei,
                'Wi-Fi Calling' => $line->wifi_calling ? ucfirst($line->wifi_calling) : null,
                'International calling' => $line->ildAccount ? ($line->ildAccount->status === 'active' ? 'PIN set, linked to '.$line->ildAccount->registered_msisdn : ucfirst($line->ildAccount->status)) : null,
                'Needs attention' => $line->attention,
                'Out of step with Telgoo5' => $line->t5_diff ? \App\Http\Controllers\Staff\Telgoo5Controller::describe($line->t5_diff) : null,
            ], fn ($v) => $v !== null && $v !== '')" />
            <div class="inline-form" style="flex-wrap:wrap;gap:8px;margin-top:12px">
                @if ($line->byTelgoo5() && $line->msisdn)
                    <a class="btn" href="{{ route('staff.telgoo5.lookup', ['q' => $line->msisdn]) }}">Telgoo5 view: usage, top-up, top-ups, Wi-Fi Calling, number, SIM</a>
                @else
                    <a class="btn" href="{{ route('staff.lines.show', $line) }}">Line page: top-up, top-ups, Wi-Fi Calling, suspend / restore, port, international calling</a>
                @endif
                <a class="btn ghost" href="{{ route('staff.customers.show', $customer) }}">Account: wallet, payments, contacts, addresses, PINs</a>
            </div>
            @if (! $line->byTelgoo5())
                <p class="sub" style="margin-top:8px">Usage for lines run by the BSS comes with the carrier usage feed (not built yet).</p>
            @endif
        </x-section>

        <x-section title="History" lead="The line's latest steps; everything is on the line page." flush>
            @if ($events->isEmpty())
                <p class="empty">Nothing yet.</p>
            @else
                <div class="table-scroll"><table>
                    <tbody>
                    @foreach ($events as $e)
                        <tr><td style="white-space:nowrap">{{ Fmt::dateTime($e->created_at) }}</td><td>{{ $e->summary }}</td><td class="sub">{{ \Illuminate\Support\Str::before($e->by, ' <') }}</td></tr>
                    @endforeach
                    </tbody>
                </table></div>
            @endif
        </x-section>
    @endif

    <x-section title="Wallet" :lead="'Balance '.Fmt::money((int) $customer->wallet_cents).'. Latest movements; all of them on the account page.'" flush>
        @if ($wallet->isEmpty())
            <p class="empty">No movements yet.</p>
        @else
            <div class="table-scroll"><table>
                <tbody>
                @foreach ($wallet as $w)
                    <tr><td style="white-space:nowrap">{{ Fmt::dateTime($w->created_at) }}</td><td>{{ ucfirst(str_replace('_', ' ', $w->type)) }}{{ $w->note ? ': '.$w->note : '' }}</td>
                        <td class="num">{{ ($w->kind === 'debit' ? '−' : '+').Fmt::money((int) $w->amount_cents) }}</td><td class="num sub">{{ Fmt::money((int) $w->balance_cents) }}</td></tr>
                @endforeach
                </tbody>
            </table></div>
        @endif
    </x-section>
@endsection
