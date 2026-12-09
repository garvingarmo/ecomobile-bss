@extends('layouts.staff')
@section('title', 'Customers')
@section('content')
    @php
        $admin = auth()->user()->hasRole('admin');
    @endphp
    {{-- Customers (owner, Dec 9 2026): Customer lookup and the customer list in one page. One box finds any customer, run by
         the BSS or still by Telgoo5; one match opens the profile, several give a list, no search lists every BSS account. --}}
    <x-head title="Customers" lead="Find any customer, run by the BSS or still by Telgoo5: phone number, SIM, IMEI, account number, enrollment ID, or name, email or address.">
        <x-slot:actions>@if ($admin)<a class="btn" href="{{ route('staff.customers.new') }}">New customer</a>@endif</x-slot:actions>
    </x-head>

    <x-section>
        <form method="get" action="{{ route('staff.customers') }}" class="pf-search">
            <input type="search" name="q" value="{{ $q }}" placeholder="Number, SIM, IMEI, account, enrollment, name, email or address" aria-label="Search customers" maxlength="80" autofocus>
            <button class="btn" type="submit">Look up</button>
            @if ($q !== '')<a class="btn ghost" href="{{ route('staff.customers') }}">All customers</a>@endif
        </form>
    </x-section>

    @if (! empty($error))<div class="msg bad">{{ $error }}</div>@endif
    @if ($matches !== null)
        @if ($matches->isNotEmpty())
            <x-section :title="$matches->count().' customers match'" lead="Pick one." flush>
                <div class="table-scroll"><table>
                    <thead><tr><th>Customer</th><th>Account</th><th>Lines</th><th>Address</th><th>Status</th></tr></thead>
                    <tbody>
                    @foreach ($matches as $c)
                        <tr>
                            <td><a href="{{ route('staff.customers.show', $c) }}"><b>{{ $c->name() }}</b></a><span class="sub">{{ $c->email }}</span></td>
                            <td class="code">{{ $c->accountLabel() }}@if ($c->managed_by === 'telgoo5')<span class="sub">run by Telgoo5</span>@endif</td>
                            <td>{{ $c->lines->map(fn ($l) => $l->number())->filter()->implode(', ') ?: '–' }}</td>
                            <td>{{ $c->address() ?? '–' }}</td>
                            <td><x-status :value="$c->status" /></td>
                        </tr>
                    @endforeach
                    </tbody>
                </table></div>
            </x-section>
        @else
            <x-section>
                <p class="empty" style="margin:0">Nothing found for this {{ $kind }}{{ in_array($kind, ['IMEI', 'account', 'name, email or address'], true) ? ' in the BSS. Customers not loaded from Telgoo5 yet are found by phone number, SIM or enrollment ID.' : ', in the BSS or in Telgoo5.' }}</p>
            </x-section>
        @endif
    @else
        <x-section title="All customers in the BSS" lead="Newest first, including customers run by Telgoo5 that have been loaded. Any other Telgoo5 customer: search by number, SIM or enrollment ID." flush>
            @if ($customers->isEmpty())
                <p class="empty">No customers yet.</p>
            @else
                <div class="table-scroll"><table>
                    <thead><tr><th>Customer</th><th>Account</th><th>Phone</th><th class="num">Lines</th><th>Status</th></tr></thead>
                    <tbody>
                    @foreach ($customers as $c)
                        <tr>
                            <td><a href="{{ route('staff.customers.show', $c) }}"><b>{{ $c->name() }}</b></a><span class="sub">{{ $c->email }}</span></td>
                            <td class="code">{{ $c->accountLabel() }}@if ($c->managed_by === 'telgoo5')<span class="sub">run by Telgoo5</span>@endif</td>
                            <td>{{ $c->phoneDisplay() ?? '–' }}</td>
                            <td class="num">{{ $c->lines_count }}</td>
                            <td><x-status :value="$c->status" /></td>
                        </tr>
                    @endforeach
                    </tbody>
                </table></div>
                <x-pager :items="$customers" />
            @endif
        </x-section>
    @endif
@endsection
