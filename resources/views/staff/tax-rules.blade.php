@extends('layouts.staff')
@section('title', 'Tax rules')
@section('content')
    @php($admin = auth()->user()->hasRole('admin'))
    @include('staff.plans._tabs')
    <h1>Tax rules (fallback)</h1>
    <p class="lead">Used only when the tax service cannot answer. Each rule is entered once and used by every plan it covers.</p>
    <div class="table-wrap" style="margin-bottom:16px">
        <table>
            <thead><tr><th>Name</th><th>Rate / amount</th><th>Level</th><th>Where</th><th>Charged on</th><th>From</th><th>On</th>@if ($admin)<th></th>@endif</tr></thead>
            <tbody>
            @forelse ($rules as $r)
                <tr>
                    <td><b>{{ $r->name }}</b></td>
                    <td>{{ $r->rate_ppm !== null ? rtrim(rtrim(number_format($r->rate_ppm / 10000, 4), '0'), '.').' %' : '$'.number_format($r->amount_cents / 100, 2) }}</td>
                    <td>{{ $r->level }}</td><td>{{ $r->states ? implode(', ', $r->states) : 'All states' }}</td>
                    <td>{{ \App\Models\TaxRule::CHARGED_ON[$r->charged_on] }}</td><td>{{ $r->effective_from->format('M j, Y') }}</td>
                    <td><span class="badge {{ $r->active ? 'ok' : '' }}">{{ $r->active ? 'on' : 'off' }}</span></td>
                    @if ($admin)<td><form method="post" action="{{ route('staff.tax-rules.toggle', $r) }}" class="actions">@csrf<input type="text" name="reason" placeholder="Why" required minlength="5" style="width:130px;min-height:34px"><button class="btn ghost" style="min-height:34px;padding:0 10px">{{ $r->active ? 'Switch off' : 'Switch on' }}</button></form></td>@endif
                </tr>
            @empty
                <tr><td colspan="8" class="muted">No tax rules yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    @if ($admin)
        <div class="card">
            <h2>Add a tax rule</h2>
            @if ($errors->any())<div class="msg bad">{{ $errors->first() }}</div>@endif
            <form method="post" action="{{ route('staff.tax-rules.create') }}" class="stack" style="max-width:none">
                @csrf
                <div class="grid" style="margin:0">
                    <div><label>Name</label><input type="text" name="name" required maxlength="100" placeholder="e.g. NY 911 surcharge"></div>
                    <div><label>Level</label><select name="level">@foreach (\App\Models\TaxRule::LEVELS as $l)<option value="{{ $l }}">{{ $l }}</option>@endforeach</select></div>
                    <div><label>States</label><input type="text" name="states" placeholder="Empty = all; e.g. NY, NJ"></div>
                    <div><label>Kind</label><select name="kind"><option value="rate">Rate (%)</option><option value="amount">Fixed amount ($)</option></select></div>
                    <div><label>Value</label><input type="text" inputmode="decimal" name="value" required placeholder="6.625 or 0.90"></div>
                    <div><label>Charged on</label><select name="charged_on">@foreach (\App\Models\TaxRule::CHARGED_ON as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select></div>
                </div>
                <div class="actions"><input type="text" name="reason" placeholder="Why" required minlength="5" style="flex:1;min-width:200px"><button class="btn ghost" type="submit">Add rule</button></div>
            </form>
        </div>
    @endif
@endsection
