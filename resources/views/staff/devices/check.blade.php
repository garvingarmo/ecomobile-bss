@extends('layouts.staff')
@section('title', 'Device check')
@section('content')
    <x-head title="Device check" lead="Checks a phone by its IMEI with a carrier: does it work on the network, VoLTE and 911, Wi-Fi Calling, eSIM, 5G, bands. Changes nothing." />
    <x-section>
        @if ($carriers->isEmpty())
            <p class="empty" style="margin:0">No carrier has a device check yet.</p>
        @else
            <form method="post" action="{{ route('staff.devices.check.post') }}" data-busy="Checking…">
                @csrf
                <div class="form-grid">
                    <div class="field"><label for="imei">IMEI</label><input id="imei" type="text" name="imei" value="{{ $imei ?? old('imei') }}" inputmode="numeric" maxlength="20" required autofocus placeholder="15 digits (dial *#06# on the phone)">@error('imei')<div class="err">{{ $message }}</div>@enderror</div>
                    <div class="field"><label for="carrier">Carrier</label>
                        <select id="carrier" name="carrier">@foreach ($carriers as $c)<option value="{{ $c->code }}" @selected(($chosen ?? old('carrier')) === $c->code)>{{ $c->name }}</option>@endforeach</select>@error('carrier')<div class="err">{{ $message }}</div>@enderror</div>
                </div>
                <div class="form-foot"><button class="btn" type="submit">Check device</button></div>
            </form>
        @endif
    </x-section>

    @isset($error)<div class="msg bad">{{ $error }}</div>@endisset

    @isset($device)
        @php
            $name = trim(($device['make'] ?? '').' '.($device['model'] ?? '')) ?: 'This phone';
        @endphp
        <x-section :title="$name.' · IMEI '.$imei">
            <x-slot:actions>{!! Fmt::badge(($device['supported'] ?? false) ? 'ok' : 'bad', ($device['supported'] ?? false) ? 'Works on the network' : 'Not supported') !!}</x-slot:actions>
            @if (! ($device['supported'] ?? false) && ! empty($device['reason']))<div class="msg bad" style="margin:0 0 12px">{{ $device['reason'] }}</div>@endif
            @include('staff.lines._device-facts', ['dv' => $device])
        </x-section>
    @endisset
@endsection
