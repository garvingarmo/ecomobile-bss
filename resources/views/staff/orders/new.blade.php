@extends('layouts.staff')
@section('title', $mode === 'add' ? 'Add a line' : 'New activation')
@section('content')
    @php
        $old = array_values((array) old('lines', [[]]));
        $action = $mode === 'add' ? ($customer ? route('staff.orders.store-add', $customer) : null) : route('staff.orders.store');
    @endphp
    <x-head :title="$mode === 'add' ? 'Add a line' : 'New activation'"
        :lead="$mode === 'add' ? 'New lines on an active account: each line has its own number and is topped up itself.' : 'One customer, 1 to 10 lines. Each line has its own network, plan, SIM or eSIM, new number or port, and Wi-Fi Calling.'" />
    @if ($errors->has('order'))<div class="msg bad">{{ $errors->first('order') }}</div>@elseif ($errors->has('lines'))<div class="msg bad">{{ $errors->first('lines') }}</div>@elseif ($errors->any())<div class="msg bad">Please fix the highlighted fields. Nothing was activated or charged.</div>@endif

    @if ($mode === 'add')
        <x-section title="Account">
            <form method="get" action="{{ route('staff.orders.add-line') }}" class="filters">
                <input type="search" name="q" value="{{ $q ?? '' }}" placeholder="Customer's phone number or account number (EM…)" aria-label="Customer's phone number or account number" @if (! $customer) autofocus @endif>
                <button class="btn ghost" type="submit">Find</button>
            </form>
            @if ($customer)
                <x-facts cols="2" :items="['Customer' => $customer->name(), 'Account' => $customer->account_number, 'Service address' => $customer->address() ?: '–', 'Lines now' => (string) $customer->lines()->whereNotIn('status', ['failed', 'deactivated'])->count()]" />
            @elseif (($q ?? '') !== '')
                <p class="msg warn" style="margin-top:12px">No active account found for “{{ $q }}”. Only active accounts can get a new line.</p>
            @endif
        </x-section>
    @endif

    @if ($action)
        <form method="post" action="{{ $action }}" autocomplete="off" data-order data-check-url="{{ route('staff.orders.check') }}">
            @csrf
            @if ($draft ?? null)<input type="hidden" name="resume" value="{{ $draft->id }}"><p class="msg warn">Resumed saved order Q-{{ $draft->id }}. Port PINs are never saved: enter them again.</p>@endif
            @if ($mode === 'new')
                <x-section title="Customer" lead="The ZIP decides the plans offered in that state and the area code of new numbers; it is also the Wi-Fi Calling (E911) address.">
                    @include('staff.customers._fields', ['customer' => new \App\Models\Customer])
                </x-section>
            @endif

            <x-section title="Lines">
                <div data-lines>
                    @foreach ($old as $i => $l)
                        @include('staff.orders._line', ['i' => $i, 'l' => (array) $l])
                    @endforeach
                </div>
                <template data-line-template>@include('staff.orders._line', ['i' => '__I__', 'l' => [], 'errors' => new \Illuminate\Support\ViewErrorBag])</template>
                <button type="button" class="btn ghost" data-add-line style="margin-top:12px">Add another line</button>
                <div class="field wide checks" style="margin-top:16px"><label><input type="hidden" name="paid" value="0"><input type="checkbox" name="paid" value="1" @checked(old('paid', '1') === '1')> Top-up paid: start the plans right after activation</label><div class="hint">Off: the lines wait on the carrier's activation plan (hotlined) until Top up is pressed on each line.</div></div>
                <div class="form-foot"><span class="order-total" data-total></span><button class="btn ghost" type="submit" name="action" value="save" formnovalidate>Save order</button><button class="btn" type="submit" name="action" value="activate" data-submit-label="Activating… (up to a minute per line)">Activate</button></div>
            </x-section>
        </form>
    @endif
@endsection
