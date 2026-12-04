@extends('layouts.staff')
@section('title', 'SIM codes')
@section('content')
    <x-head title="SIM codes" lead="PIN and PUK of a SIM, for helping a customer. Who looked, when and why is recorded." />
    <x-section>
        <form method="post" action="{{ route('staff.sims.codes.post') }}">
            @csrf
            <div class="form-grid">
                <div class="field"><label for="iccid">ICCID</label><input id="iccid" type="text" name="iccid" value="{{ $iccid ?? old('iccid') }}" inputmode="numeric" required autofocus>@error('iccid')<div class="err">{{ $message }}</div>@enderror</div>
                <div class="field"><label for="supplier">Carrier</label>
                    <select id="supplier" name="supplier"><option value="">From inventory</option>@foreach ($suppliers as $s)<option value="{{ $s }}" @selected(($supplier ?? '') === $s)>{{ $s }} (ask live)</option>@endforeach</select>
                    <div class="hint">Only for a SIM that is not in inventory.</div></div>
            </div>
            <div class="form-foot">
                <div class="field reason"><label for="reason">Reason</label><input id="reason" type="text" name="reason" value="{{ $reason ?? old('reason') }}" maxlength="255" required placeholder="e.g. customer locked SIM, ticket 123">@error('reason')<div class="err">{{ $message }}</div>@enderror</div>
                <button class="btn" type="submit">Show codes</button>
            </div>
        </form>
    </x-section>

    @isset($error)<div class="msg bad">{{ $error }}</div>@endisset

    @isset($result)
        @if ($result['found'])
            <x-section :title="'SIM '.$result['iccid']" lead="This look was recorded. Give codes only to the verified account holder.">
                <x-slot:actions><x-status value="info" :label="'from '.$result['source']" /></x-slot:actions>
                <div class="codes">
                    @foreach ($result['codes'] as $name => $value)
                        <div class="stat"><div class="l">{{ strtoupper($name) }}</div><div class="secret">{{ $value ?? '–' }}</div></div>
                    @endforeach
                </div>
            </x-section>
        @else
            <div class="msg warn">{{ $result['message'] }}</div>
        @endif
    @endisset
@endsection
