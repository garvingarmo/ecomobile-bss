@extends('layouts.staff')
@section('title', 'Activate a line')
@section('content')
    <x-head title="Activate a line" :back="route('staff.customers.show', $customer)" :back-label="$customer->accountLabel()"
        lead="The SIM is checked first (BSS inventory when it is there, then the carrier must say it can be activated); nothing is sent if it fails. Then the line is activated on the plan's carrier plan and billing code.">
        <x-slot:meta><span>Customer <b>{{ $customer->name() }}</b></span><span>Account <b class="code">{{ $customer->accountLabel() }}</b></span></x-slot:meta>
    </x-head>
    @if ($errors->any())<div class="msg bad" data-flash>{{ $errors->first() }}</div>@endif

    <x-section>
        <form method="post" action="{{ route('staff.customers.lines.store', $customer) }}">
            @csrf
            @include('staff.customers._line_fields')
            <div class="form-foot"><button class="btn" type="submit">Activate</button></div>
        </form>
    </x-section>
@endsection
