@extends('layouts.staff')
@section('title', 'Import SIMs')
@section('content')
    <x-head title="Import a SIM file" :back="route('staff.inventory')" back-label="Inventory" lead="First a dry run: nothing is added until you confirm on the next page." />
    <x-section>
        <form method="post" action="{{ route('staff.inventory.check') }}" enctype="multipart/form-data">
            @csrf
            <div class="form-grid">
                <div class="field wide"><label for="file">File from the carrier</label><input id="file" type="file" name="file" accept=".csv,.txt,.tsv,text/csv,text/plain" required>
                    <div class="hint">CSV or tab-separated, with a header row. Read: ICCID, SKU, IMSI, PIN / PUK (kept encrypted), eSIM activation code. Ki / OPc are never stored.</div>
                    @error('file')<div class="err">{{ $message }}</div>@enderror</div>
                <div class="field"><label for="supplier">Carrier</label><select id="supplier" name="supplier" required>@foreach ($suppliers as $s)<option value="{{ $s }}" @selected(old('supplier') === $s)>{{ $s }}</option>@endforeach</select></div>
                <div class="field"><label for="type">Type</label><select id="type" name="type" required><option value="physical" @selected(old('type') === 'physical')>Physical SIM</option><option value="esim" @selected(old('type') === 'esim')>eSIM</option></select></div>
            </div>
            <div class="form-foot"><button class="btn" type="submit">Check the file</button></div>
        </form>
    </x-section>
@endsection
