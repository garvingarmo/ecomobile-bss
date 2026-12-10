@extends('layouts.staff')
@section('title', 'Customers')
@section('content')
    @php
        $admin = auth()->user()->hasRole('admin');
    @endphp
    {{-- Customers (owner, Dec 9 2026): Customer lookup and the customer list in one page. One box finds any customer, run by
         the BSS or still by Telgoo5; one match opens the profile, several give a list; with no search, the staff member's recent searches (Dec 10 2026). --}}
    <x-head title="Customers" lead="Find any customer, run by the BSS or still by Telgoo5: phone number, SIM, IMEI, account number, enrollment ID, or name, email or address.">
        <x-slot:actions>@if ($admin)<a class="btn" href="{{ route('staff.customers.new') }}">New customer</a>@endif</x-slot:actions>
    </x-head>

    <x-section>
        <form method="get" action="{{ route('staff.customers') }}" class="pf-search">
            <input type="search" name="q" value="{{ $q }}" placeholder="Number, SIM, IMEI, account, enrollment, name, email or address" aria-label="Search customers" maxlength="80" autofocus>
            <button class="btn" type="submit">Look up</button>
            @if ($q !== '')<a class="btn ghost" href="{{ route('staff.customers') }}">Recent searches</a>@endif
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
        <x-section title="Your recent searches" lead="What you looked up lately; pick one to open it again." flush>
            @if (empty($recent))
                <p class="empty">No searches yet. Look up a customer above.</p>
            @else
                <div class="table-scroll"><table>
                    <thead><tr><th>Searched for</th><th>Found</th><th>Account</th><th>When</th></tr></thead>
                    <tbody>
                    @foreach ($recent as $r)
                        <tr>
                            <td><a href="{{ route('staff.customers', ['q' => $r['q']]) }}">{{ $r['q'] }}</a><span class="sub">{{ $r['kind'] }}</span></td>
                            <td>@if ($r['customer_id'])<a href="{{ route('staff.customers.show', $r['customer_id']) }}"><b>{{ $r['name'] }}</b></a>@else{{ $r['count'] }} customers @endif</td>
                            <td class="code">{{ $r['account'] ?? '–' }}@if (! empty($r['telgoo5']))<span class="sub">run by Telgoo5</span>@endif</td>
                            <td>{{ \Illuminate\Support\Carbon::parse($r['at'])->diffForHumans() }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table></div>
            @endif
        </x-section>
    @endif
@endsection
