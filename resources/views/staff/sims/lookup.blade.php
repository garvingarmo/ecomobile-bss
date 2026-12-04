@extends('layouts.staff')
@section('title', 'SIM lookup')
@section('content')
    <x-head title="SIM lookup" lead="Asks the SIM's carrier for its status. Changes nothing." />
    <x-section>
        <form method="post" action="{{ route('staff.sims.lookup.post') }}">
            @csrf
            <div class="form-grid">
                <div class="field"><label for="iccid">ICCID</label><input id="iccid" type="text" name="iccid" value="{{ $iccid ?? old('iccid') }}" inputmode="numeric" required autofocus></div>
                <div class="field"><label for="supplier">Carrier</label>
                    <select id="supplier" name="supplier"><option value="">From inventory</option>@foreach ($suppliers as $s)<option value="{{ $s }}" @selected(($supplier ?? '') === $s)>{{ $s }}</option>@endforeach</select>
                    <div class="hint">Only needed for a SIM that is not in inventory.</div></div>
            </div>
            <div class="form-foot"><button class="btn" type="submit">Look up</button></div>
        </form>
    </x-section>

    @isset($error)<div class="msg bad">{{ $error }}</div>@endisset

    @isset($inventory)
        <x-section title="In inventory">
            <x-facts :items="[
                'Carrier' => $inventory['supplier'].' ('.$inventory['network'].', '.$inventory['type'].')',
                'Status' => Fmt::badge($inventory['status']),
                'Activated by' => $inventory['handled_by'] === 'bss' ? 'The BSS' : 'Telgoo5 (today\'s path)',
            ]" />
        </x-section>
    @endisset

    @isset($result)
        <x-section :title="'Answer from '.$asked">
            <x-slot:actions><x-status :value="$result->outcome->value" /></x-slot:actions>
            @if ($result->errorCode)<div class="msg bad">{{ $result->errorCode }}: {{ $result->errorMessage }}</div>@endif
            @foreach ($result->warnings as $w)<div class="msg warn">{{ $w }}</div>@endforeach
            <x-facts cols="2" :items="collect($data)->mapWithKeys(fn ($v, $k) => [ucfirst(Fmt::label($k)) => is_bool($v) ? ($v ? 'Yes' : 'No') : (is_array($v) ? json_encode($v) : $v)])->put('Our transaction ID', $result->transactionId)->all()" />
            @if (auth()->user()->hasRole('csr'))
                <p class="hint" style="margin-top:14px">PIN and PUK: <a href="{{ route('staff.sims.codes') }}">SIM codes</a> (recorded).</p>
            @endif
        </x-section>
    @endisset
@endsection
