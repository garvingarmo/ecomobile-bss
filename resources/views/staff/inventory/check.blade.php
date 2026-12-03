@extends('layouts.staff')
@section('title', 'Check the file')
@section('content')
    <h1>Dry run</h1>
    <p class="lead">{{ $import['original'] }} · {{ $import['supplier'] }} · {{ $import['type'] }}. Nothing has been added yet.</p>

    <div class="grid">
        <div class="stat"><div class="n">{{ number_format($report->rowsInFile) }}</div><div class="l">rows in the file</div></div>
        <div class="stat"><div class="n">{{ number_format(count($report->toAdd)) }}</div><div class="l">would be added</div></div>
        <div class="stat"><div class="n">{{ number_format(count($report->alreadyInInventory)) }}</div><div class="l">already in inventory</div></div>
        <div class="stat"><div class="n">{{ number_format(count($report->duplicateInFile) + count($report->invalid) + count($report->missingCode)) }}</div><div class="l">problems (skipped)</div></div>
    </div>

    <div class="card">
        <h2>Columns used</h2>
        <dl class="kv">
            @foreach (array_filter($report->columns) as $field => $column)<dt>{{ $field }}</dt><dd>{{ $column }}</dd>@endforeach
        </dl>
        @php($lines = fn ($l) => implode(', ', array_slice($l, 0, 15)).(count($l) > 15 ? ' …' : ''))
        @if ($report->invalid)<div class="msg warn" style="margin:14px 0 0">Not an ICCID, file lines: {{ $lines($report->invalid) }}</div>@endif
        @if ($report->duplicateInFile)<div class="msg warn" style="margin:14px 0 0">Duplicate in the file, lines: {{ $lines($report->duplicateInFile) }}</div>@endif
        @if ($report->missingCode)<div class="msg warn" style="margin:14px 0 0">eSIM without activation code, lines: {{ $lines($report->missingCode) }}</div>@endif
    </div>

    <div class="card">
        @if (count($report->toAdd) > 0)
            <form method="post" action="{{ route('staff.inventory.apply') }}" class="stack">
                @csrf
                <div>
                    <label for="reference">Aggregator's order or batch number</label>
                    <input id="reference" type="text" name="reference" maxlength="100" required>
                    @error('reference')<div class="err">{{ $message }}</div>@enderror
                </div>
                <div class="actions">
                    <button class="btn" type="submit">Add {{ number_format(count($report->toAdd)) }} SIMs</button>
                </div>
            </form>
        @else
            <p class="muted" style="margin-top:0">Nothing to add.</p>
        @endif
        <form method="post" action="{{ route('staff.inventory.cancel') }}" style="margin-top:10px">@csrf<button class="btn ghost" type="submit">Cancel and delete the uploaded file</button></form>
    </div>
@endsection
