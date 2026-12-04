@extends('layouts.staff')
@section('title', $customer->name())
@section('content')
    @php
        $admin = auth()->user()->hasRole('admin');
    @endphp
    <x-head :title="$customer->name()" :status="$customer->status" :back="route('staff.customers')" back-label="Customers">
        <x-slot:meta><span>Account <b class="code">{{ $customer->accountLabel() }}</b></span><span>Since <b>{{ Fmt::date($customer->created_at) }}</b></span></x-slot:meta>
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
                <thead><tr><th>Number</th><th>Status</th><th>Plan</th><th>At the carrier</th><th>Paid through</th></tr></thead>
                <tbody>
                @foreach ($customer->lines as $l)
                    <tr>
                        <td><a href="{{ route('staff.lines.show', $l) }}"><b>{{ $l->number() }}</b></a><span class="sub code">{{ $l->iccid }}</span></td>
                        <td><x-status :value="$l->status" /></td>
                        <td>{{ $l->plan->name }}</td>
                        <td class="code">{{ $l->carrierPlan?->code ?? '–' }}</td>
                        <td>{{ $l->paid_through ? Fmt::dateTime($l->paid_through) : '–' }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
        @endif
    </x-section>
@endsection
