@extends('layouts.staff')
@section('title', 'Inventory')
@section('content')
    <div class="actions" style="justify-content:space-between;align-items:flex-end;margin-bottom:16px">
        <div><h1>Inventory</h1><p class="lead" style="margin:0">SIMs and eSIMs from every aggregator.</p></div>
        @if (auth()->user()->hasRole('inventory'))<a class="btn" href="{{ route('staff.inventory.import') }}">Import a SIM file</a>@endif
    </div>

    <div class="card">
        <form method="get" action="{{ route('staff.inventory') }}" class="actions">
            <input type="search" name="q" value="{{ $q }}" placeholder="Find a SIM by ICCID" inputmode="numeric" style="flex:1;min-width:220px">
            <button class="btn ghost" type="submit">Find</button>
        </form>
        @if ($q !== '')
            @if ($found)
                <dl class="kv" style="margin-top:14px">
                    <dt>ICCID</dt><dd class="mono">{{ $found->iccid }}</dd>
                    <dt>Aggregator</dt><dd>{{ $found->supplier }} ({{ $found->network }}, {{ $found->type }})</dd>
                    <dt>Status</dt><dd><span class="badge {{ $found->status->value }}">{{ str_replace('_', ' ', $found->status->value) }}</span>
                        @if ($found->reserved_for) · for {{ $found->reserved_for }}@endif
                        @if ($found->used_by) · on {{ $found->used_by }}@endif</dd>
                    <dt>SKU / IMSI</dt><dd>{{ $found->sku ?? '-' }} / {{ $found->imsi ?? '-' }}</dd>
                    <dt>Batch</dt><dd>{{ $found->batch?->reference }} ({{ $found->batch?->created_at?->format('M j, Y') }})</dd>
                    @if ($found->note)<dt>Note</dt><dd>{{ $found->note }}</dd>@endif
                </dl>
            @else
                <div class="msg warn" style="margin:14px 0 0">No SIM with that ICCID in inventory.</div>
            @endif
        @endif
    </div>

    <h2>Totals</h2>
    <div class="table-wrap" style="margin-bottom:18px">
        <table>
            <thead><tr><th>Aggregator</th><th>Type</th><th>Status</th><th style="text-align:right">SIMs</th></tr></thead>
            <tbody>
            @forelse ($totals as $t)
                <tr><td>{{ $t->supplier }}</td><td>{{ $t->type }}</td><td><span class="badge {{ $t->status->value ?? $t->status }}">{{ str_replace('_', ' ', $t->status->value ?? $t->status) }}</span></td><td style="text-align:right">{{ number_format($t->n) }}</td></tr>
            @empty
                <tr><td colspan="4" class="muted">No SIMs imported yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>

    <h2>Latest batches</h2>
    <div class="table-wrap">
        <table>
            <thead><tr><th>#</th><th>Reference</th><th>Aggregator</th><th>Type</th><th>Added</th><th>Skipped</th><th>File</th><th>By</th><th>When</th></tr></thead>
            <tbody>
            @forelse ($batches as $b)
                <tr><td>{{ $b->id }}</td><td>{{ $b->reference }}</td><td>{{ $b->supplier }}</td><td>{{ $b->type }}</td><td>{{ number_format($b->rows_added) }}</td><td>{{ number_format($b->rows_skipped) }}</td><td>{{ $b->file_name }}</td><td>{{ $b->imported_by }}</td><td>{{ $b->created_at->format('M j, Y H:i') }}</td></tr>
            @empty
                <tr><td colspan="9" class="muted">No batches yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
@endsection
