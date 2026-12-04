@extends('layouts.staff')
@section('title', 'Activate a line')
@section('content')
    <x-head title="Activate a line" :back="route('staff.customers.show', $customer)" :back-label="$customer->account_number"
        lead="Activated straight at the carrier on the plan's carrier plan and billing code. The carrier's Activate function must be on.">
        <x-slot:meta><span>Customer <b>{{ $customer->name() }}</b></span><span>Account <b class="code">{{ $customer->account_number }}</b></span></x-slot:meta>
    </x-head>
    @if ($errors->any())<div class="msg bad">{{ $errors->first() }}</div>@endif

    <x-section>
        <form method="post" action="{{ route('staff.customers.lines.store', $customer) }}">
            @csrf
            <div class="form-grid">
                <div class="field"><label for="carrier">Carrier</label><select id="carrier" name="carrier" required>@foreach ($carriers as $c)<option value="{{ $c->code }}" @selected(old('carrier') === $c->code)>{{ $c->name }}</option>@endforeach</select></div>
                <div class="field"><label for="plan">Plan</label><select id="plan" name="plan" required>@foreach ($plans as $p)<option value="{{ $p->id }}" @selected((int) old('plan') === $p->id)>{{ $p->name }} ({{ $p->code }})</option>@endforeach</select></div>
                <div class="field"><label for="iccid">SIM number (ICCID)</label><input id="iccid" type="text" inputmode="numeric" name="iccid" value="{{ old('iccid') }}" maxlength="30" required autocomplete="off"></div>
                <div class="field"><label for="zip">Service ZIP code</label><input id="zip" type="text" inputmode="numeric" name="zip" value="{{ old('zip', $customer->zip) }}" maxlength="5" required></div>
                <div class="field wide"><label for="label">Label (optional)</label><input id="label" type="text" name="label" value="{{ old('label') }}" maxlength="100" placeholder="e.g. Test line"><div class="hint">For staff only.</div></div>
            </div>
            <div class="form-foot"><button class="btn" type="submit">Activate</button></div>
        </form>
    </x-section>
@endsection
