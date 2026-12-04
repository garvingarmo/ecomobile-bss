@extends('layouts.staff')
@section('title', $customer->exists ? 'Edit '.$customer->account_number : 'New customer')
@section('content')
    <x-head :title="$customer->exists ? 'Edit customer' : 'New customer'" :back="$customer->exists ? route('staff.customers.show', $customer) : route('staff.customers')" :back-label="$customer->exists ? $customer->account_number : 'Customers'"
        :lead="$customer->exists ? null : 'Fields asked are set in Settings → Activation.'.(\App\Customers\CustomerForm::customerChoosesPin() ? '' : ' The account PIN is generated.')" />

    <x-section>
        <form method="post" action="{{ $customer->exists ? route('staff.customers.update', $customer) : route('staff.customers.store') }}">
            @csrf
            @include('staff.customers._fields')
            <div class="form-foot"><button class="btn" type="submit">{{ $customer->exists ? 'Save' : 'Create and activate a line' }}</button></div>
        </form>
    </x-section>
@endsection
