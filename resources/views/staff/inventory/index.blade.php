@extends('layouts.staff')
@section('title', 'Inventory')
@section('content')
    <x-head title="Inventory" lead="SIMs and eSIMs from every carrier.">
        <x-slot:actions>@if (auth()->user()->hasRole('inventory'))<a class="btn" href="{{ route('staff.inventory.import') }}">Import a SIM file</a>@endif</x-slot:actions>
    </x-head>

    <x-section>
        <form method="get" action="{{ route('staff.inventory') }}" class="filters">
            <input type="search" name="q" value="{{ $q }}" placeholder="Find a SIM by ICCID" inputmode="numeric">
            <button class="btn ghost" type="submit">Find</button>
        </form>
        @if ($q !== '')
            <div style="margin-top:16px">
            @if ($found)
                <x-facts :items="array_filter([
                    'ICCID' => $found->iccid,
                    'Carrier' => $found->supplier.' ('.$found->network.', '.$found->type.')',
                    'Status' => new \Illuminate\Support\HtmlString(Fmt::badge($found->status->value).e(($found->reserved_for ? ' · for '.$found->reserved_for : '').($found->used_by ? ' · on '.$found->used_by : ''))),
                    'SKU / IMSI' => ($found->sku ?? '–').' / '.($found->imsi ?? '–'),
                    'Batch' => $found->batch ? $found->batch->reference.' ('.Fmt::date($found->batch->created_at).')' : null,
                    'Note' => $found->note,
                ], fn ($v) => $v !== null)" />
            @else
                <div class="msg warn" style="margin:0">No SIM with that ICCID in inventory.</div>
            @endif
            </div>
        @endif
    </x-section>

    <x-section title="Totals" flush>
        @if ($totals->isEmpty())
            <p class="empty">No SIMs imported yet.</p>
        @else
            <div class="table-scroll"><table>
                <thead><tr><th>Carrier</th><th>Type</th><th>Status</th><th class="num">SIMs</th></tr></thead>
                <tbody>
                @foreach ($totals as $t)
                    <tr><td>{{ $t->supplier }}</td><td>{{ $t->type }}</td><td><x-status :value="$t->status->value ?? $t->status" /></td><td class="num">{{ number_format($t->n) }}</td></tr>
                @endforeach
                </tbody>
            </table></div>
        @endif
    </x-section>

    <x-section title="Latest batches" flush>
        @if ($batches->isEmpty())
            <p class="empty">No batches yet.</p>
        @else
            <div class="table-scroll"><table>
                <thead><tr><th>#</th><th>Reference</th><th>Carrier</th><th>Type</th><th class="num">Added</th><th class="num">Skipped</th><th>File</th><th>By</th><th>When</th></tr></thead>
                <tbody>
                @foreach ($batches as $b)
                    <tr><td>{{ $b->id }}</td><td>{{ $b->reference }}</td><td>{{ $b->supplier }}</td><td>{{ $b->type }}</td><td class="num">{{ number_format($b->rows_added) }}</td><td class="num">{{ number_format($b->rows_skipped) }}</td><td>{{ $b->file_name }}</td><td>{{ $b->imported_by }}</td><td>{{ Fmt::dateTime($b->created_at) }}</td></tr>
                @endforeach
                </tbody>
            </table></div>
        @endif
    </x-section>
@endsection
