@extends('layouts.staff')
@section('title', 'New customer')
@section('content')
    <x-head title="New customer" :back="route('staff.lines.new')" back-label="Activate a line"
        :lead="'A new account and its first line. The account is created only when the line is activated; if the carrier refuses it, nothing is kept. Fields asked: Settings → Activation.'.(\App\Customers\CustomerForm::customerChoosesPin() ? '' : ' The account PIN is generated.')" />
    @if ($errors->has('iccid'))<div class="msg bad">{{ $errors->first('iccid') }}</div>@endif

    <form method="post" action="{{ route('staff.customers.store') }}">
        @csrf
        <x-section title="Customer">
            @include('staff.customers._fields')
        </x-section>
        <x-section title="Line" lead="The SIM is checked first (BSS inventory when it is there, then the carrier must say it can be activated).">
            @include('staff.customers._line_fields', ['newAccount' => true])
            <div class="form-foot"><button class="btn" type="submit">Activate</button></div>
        </x-section>
    </form>
@endsection
