@extends('layouts.staff')
@section('title', 'Check the file')
@section('content')
    <x-head title="Dry run" :back="route('staff.inventory.import')" back-label="Import a SIM file" lead="Nothing has been added yet.">
        <x-slot:meta><span>File <b>{{ $import['original'] }}</b></span><span>Carrier <b>{{ $import['supplier'] }}</b></span><span>Type <b>{{ $import['type'] }}</b></span></x-slot:meta>
    </x-head>

    <div class="stats">
        <div class="stat"><div class="n">{{ number_format($report->rowsInFile) }}</div><div class="l">rows in the file</div></div>
        <div class="stat"><div class="n">{{ number_format(count($report->toAdd)) }}</div><div class="l">would be added</div></div>
        <div class="stat"><div class="n">{{ number_format(count($report->alreadyInInventory)) }}</div><div class="l">already in inventory</div></div>
        <div class="stat"><div class="n">{{ number_format(count($report->duplicateInFile) + count($report->invalid) + count($report->missingCode)) }}</div><div class="l">problems (skipped)</div></div>
    </div>

    <x-section title="Columns used">
        <x-facts :items="collect(array_filter($report->columns))->mapWithKeys(fn ($col, $field) => [ucfirst(Fmt::label($field)) => $col])->all()" />
        @php($lines = fn ($l) => implode(', ', array_slice($l, 0, 15)).(count($l) > 15 ? ' …' : ''))
        @if ($report->invalid)<div class="msg warn" style="margin:14px 0 0">Not an ICCID, file lines: {{ $lines($report->invalid) }}</div>@endif
        @if ($report->duplicateInFile)<div class="msg warn" style="margin:14px 0 0">Duplicate in the file, lines: {{ $lines($report->duplicateInFile) }}</div>@endif
        @if ($report->missingCode)<div class="msg warn" style="margin:14px 0 0">eSIM without activation code, lines: {{ $lines($report->missingCode) }}</div>@endif
    </x-section>

    <x-section title="Add to inventory">
        @if (count($report->toAdd) > 0)
            <form method="post" action="{{ route('staff.inventory.apply') }}">
                @csrf
                <div class="form-grid"><div class="field"><label for="reference">Carrier's order or batch number</label><input id="reference" type="text" name="reference" maxlength="100" required>@error('reference')<div class="err">{{ $message }}</div>@enderror</div></div>
                <div class="form-foot"><button class="btn" type="submit">Add {{ number_format(count($report->toAdd)) }} SIMs</button></div>
            </form>
        @else
            <p class="empty">Nothing to add.</p>
        @endif
        <form method="post" action="{{ route('staff.inventory.cancel') }}" style="margin-top:12px">@csrf<button class="btn ghost" type="submit">Cancel and delete the uploaded file</button></form>
    </x-section>
@endsection
