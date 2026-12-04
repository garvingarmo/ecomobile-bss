@extends('layouts.staff')
@section('title', 'Customers')
@section('content')
    @php
        $admin = auth()->user()->hasRole('admin');
    @endphp
    <x-head title="Customers" lead="Customer accounts in the BSS and their lines.">
        <x-slot:actions>@if ($admin)<a class="btn" href="{{ route('staff.customers.new') }}">New customer</a>@endif</x-slot:actions>
    </x-head>

    <x-section>
        <form method="get" action="{{ route('staff.customers') }}" class="filters">
            <input type="search" name="q" value="{{ $q }}" placeholder="Account, name, phone, email, line number or SIM" aria-label="Search customers">
            <button class="btn ghost" type="submit">Search</button>
        </form>
    </x-section>

    <x-section title="Accounts" flush>
        @if ($customers->isEmpty())
            <p class="empty">{{ $q !== '' ? 'No customer matches.' : 'No customers yet.' }}</p>
        @else
            <div class="table-scroll"><table>
                <thead><tr><th>Account</th><th>Name</th><th>Phone</th><th>Email</th><th class="num">Lines</th><th>Status</th></tr></thead>
                <tbody>
                @foreach ($customers as $c)
                    <tr>
                        <td class="code"><a href="{{ route('staff.customers.show', $c) }}">{{ $c->account_number }}</a></td>
                        <td>{{ $c->name() }}</td>
                        <td>{{ $c->phoneDisplay() ?? '–' }}</td>
                        <td>{{ $c->email ?? '–' }}</td>
                        <td class="num">{{ $c->lines_count }}</td>
                        <td><x-status :value="$c->status" /></td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
            <x-pager :items="$customers" />
        @endif
    </x-section>
@endsection
