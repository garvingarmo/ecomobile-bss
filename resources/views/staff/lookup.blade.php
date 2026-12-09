@extends('layouts.staff')
@section('title', 'Customer lookup')
@section('content')
    <x-head title="Customer lookup" lead="Any customer, run by the BSS or still by Telgoo5: by phone number, SIM, IMEI, account (EM…), Telgoo5 enrollment, or name, email or address." />

    <x-section>
        <form method="get" action="{{ route('staff.lookup') }}" class="inline-form" style="flex-wrap:wrap;gap:8px">
            <input type="search" name="q" value="{{ $q }}" placeholder="Number, SIM, IMEI, account, enrollment, name, email or address" aria-label="Search" maxlength="80" autofocus style="min-width:320px">
            <button class="btn" type="submit">Look up</button>
        </form>
    </x-section>

    @if ($q !== '')
        @if ($customers->isNotEmpty())
            <x-section :title="$customers->count().' customer(s) match'" lead="Pick one." flush>
                <div class="table-scroll"><table>
                    <thead><tr><th>Customer</th><th>Account</th><th>Lines</th><th>Address</th><th>Status</th></tr></thead>
                    <tbody>
                    @foreach ($customers as $c)
                        <tr>
                            <td><a href="{{ route('staff.lookup.show', ['customer' => $c->id, 'q' => $q]) }}"><b>{{ $c->name() }}</b></a><span class="sub">{{ $c->email }}</span></td>
                            <td class="code">{{ $c->account_number }}@if ($c->managed_by === 'telgoo5')<span class="sub">run by Telgoo5</span>@endif</td>
                            <td>{{ $c->lines->map(fn ($l) => $l->number())->filter()->implode(', ') ?: '–' }}</td>
                            <td>{{ trim($c->address1.', '.$c->city.' '.$c->state.' '.$c->zip, ' ,') ?: '–' }}</td>
                            <td><x-status :value="$c->status" /></td>
                        </tr>
                    @endforeach
                    </tbody>
                </table></div>
            </x-section>
        @else
            <x-section>
                <p class="empty">Nothing found for this {{ $kind }}{{ in_array($kind, ['IMEI', 'account', 'name, email or address'], true) ? ' in the BSS. Customers still in Telgoo5 can be found by phone number, SIM or enrollment ID until they are loaded.' : '.' }}</p>
            </x-section>
        @endif
    @endif
@endsection
