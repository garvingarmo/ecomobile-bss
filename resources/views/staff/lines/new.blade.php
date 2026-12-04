@extends('layouts.staff')
@section('title', 'Activate a line')
@section('content')
    <x-head title="Activate a line" :back="route('staff.lines')" back-label="Lines" lead="Every line belongs to a customer account. Find the customer, or create a new one.">
        <x-slot:actions><a class="btn" href="{{ route('staff.customers.new') }}">New customer</a></x-slot:actions>
    </x-head>

    <x-section>
        <form method="get" action="{{ route('staff.lines.new') }}" class="filters">
            <input type="search" name="q" value="{{ $q }}" placeholder="Account, name, phone, email, line number or SIM" aria-label="Find a customer" autofocus>
            <button class="btn ghost" type="submit">Find</button>
        </form>
    </x-section>

    @if ($q !== '')
        <x-section title="Customers found" flush>
            @if ($customers->isEmpty())
                <p class="empty">No customer matches. <a href="{{ route('staff.customers.new') }}">Create a new customer</a>.</p>
            @else
                <div class="table-scroll"><table>
                    <thead><tr><th>Account</th><th>Name</th><th>Phone</th><th>Email</th><th></th></tr></thead>
                    <tbody>
                    @foreach ($customers as $c)
                        <tr>
                            <td class="code">{{ $c->account_number }}</td><td>{{ $c->name() }}</td><td>{{ $c->phoneDisplay() ?? '–' }}</td><td>{{ $c->email ?? '–' }}</td>
                            <td style="text-align:right"><a class="btn sm" href="{{ route('staff.customers.activate', $c) }}">Activate a line</a></td>
                        </tr>
                    @endforeach
                    </tbody>
                </table></div>
            @endif
        </x-section>
    @endif
@endsection
