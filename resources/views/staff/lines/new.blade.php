@extends('layouts.staff')
@section('title', 'Activate a line')
@section('content')
    <x-head title="Activate a line" :back="route('staff.lines')" back-label="Lines"
        lead="A new line on a SIM, activated straight at the carrier on the plan's carrier plan and billing code. The carrier's Activate function must be switched on." />
    @if ($errors->any())<div class="msg bad">{{ $errors->first() }}</div>@endif

    <x-section>
        <form method="post" action="{{ route('staff.lines.store') }}">
            @csrf
            <div class="form-grid">
                <div class="field"><label for="carrier">Carrier</label><select id="carrier" name="carrier" required>@foreach ($carriers as $c)<option value="{{ $c->code }}" @selected(old('carrier') === $c->code)>{{ $c->name }}</option>@endforeach</select></div>
                <div class="field"><label for="plan">Plan</label><select id="plan" name="plan" required>@foreach ($plans as $p)<option value="{{ $p->id }}" @selected((int) old('plan') === $p->id)>{{ $p->name }} ({{ $p->code }})</option>@endforeach</select></div>
                <div class="field"><label for="iccid">SIM number (ICCID)</label><input id="iccid" type="text" inputmode="numeric" name="iccid" value="{{ old('iccid') }}" maxlength="30" required autocomplete="off"></div>
                <div class="field"><label for="zip">ZIP code</label><input id="zip" type="text" inputmode="numeric" name="zip" value="{{ old('zip') }}" maxlength="5" required></div>
                <div class="field wide"><label for="label">Label</label><input id="label" type="text" name="label" value="{{ old('label', 'Test line') }}" maxlength="100"><div class="hint">For staff only, e.g. who holds the test phone.</div></div>
            </div>
            <div class="form-foot"><button class="btn" type="submit">Activate</button></div>
        </form>
    </x-section>
@endsection
