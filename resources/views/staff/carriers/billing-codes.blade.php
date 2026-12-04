@extends('layouts.staff')
@section('title', $carrier->name.' billing codes')
@section('content')
    @php($admin = auth()->user()->hasRole('admin'))
    <p class="small"><a href="{{ route('staff.carriers.show', $carrier) }}">← {{ $carrier->name }}</a></p>
    <h1>{{ $carrier->name }}: billing codes</h1>
    <p class="lead">The wholesale rate is tied to each line through its billing code. Each {{ $carrier->name }} plan names the code its new lines are activated on.</p>
    @if ($errors->any())<div class="msg bad">{{ $errors->first() }}</div>@endif

    <div class="table-wrap" style="margin-bottom:22px">
        <table>
            <thead><tr><th>Code</th><th>Name</th><th>Per month</th><th>Status</th><th>Plans activated on it</th><th>Rules</th></tr></thead>
            <tbody>
            @forelse ($codes as $c)
                @php($now = $c->costOn())
                <tr>
                    <td class="mono">{{ $c->code }}</td>
                    <td>{{ $c->name }}</td>
                    <td>{{ $now !== null ? '$'.number_format($now / 100, 2) : '–' }}</td>
                    <td><span class="badge {{ $c->status === 'live' ? 'ok' : 'bad' }}">{{ $c->status }}</span></td>
                    <td class="mono small">{{ $c->plans->pluck('code')->implode(', ') ?: '–' }}</td>
                    <td class="small wrap">{{ $c->rules ?: '–' }}</td>
                </tr>
            @empty
                <tr><td colspan="6" class="muted">No billing codes yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>

    @if ($admin)
        @foreach ($codes as $c)
            <details class="card" style="padding:14px 18px">
                <summary><strong class="mono">{{ $c->code }}</strong> · {{ $c->name }}: edit, rules and rate history</summary>
                <form method="post" action="{{ route('staff.carriers.billing-codes.update', [$carrier, $c]) }}" class="stack" style="max-width:none;margin-top:12px">
                    @csrf
                    <div class="grid" style="margin:0">
                        <div><label>Code</label><input type="text" name="code" value="{{ $c->code }}" maxlength="40"></div>
                        <div><label>Name</label><input type="text" name="name" value="{{ $c->name }}" maxlength="100"></div>
                        <div><label>Status</label><select name="status">@foreach (\App\Models\CarrierBillingCode::STATUSES as $s)<option value="{{ $s }}" @selected($c->status === $s)>{{ $s }}</option>@endforeach</select></div>
                    </div>
                    <div><label>Rules (as {{ $carrier->name }} states them)</label><textarea name="rules" rows="3">{{ $c->rules }}</textarea></div>
                    <div class="actions"><button class="btn" type="submit">Save</button></div>
                </form>
                <div class="table-wrap" style="margin:14px 0">
                    <table>
                        <thead><tr><th>From</th><th>To</th><th>Per month</th><th>Set by</th><th>Note</th></tr></thead>
                        <tbody>
                        @forelse ($c->costs as $k)
                            <tr><td>{{ $k->effective_from->format('M j, Y') }}</td><td>{{ $k->effective_to?->format('M j, Y') ?? 'now' }}</td><td>${{ number_format($k->monthly_cents / 100, 2) }}</td><td class="small">{{ $k->set_by }}</td><td class="small">{{ $k->note }}</td></tr>
                        @empty
                            <tr><td colspan="5" class="muted">No rate yet.</td></tr>
                        @endforelse
                        </tbody>
                    </table>
                </div>
                <form method="post" action="{{ route('staff.carriers.billing-codes.cost', [$carrier, $c]) }}" class="actions">
                    @csrf
                    <input type="text" name="monthly" inputmode="decimal" placeholder="$ per month" required style="width:150px">
                    <input type="date" name="effective_from" value="{{ now()->toDateString() }}" required style="width:auto;min-height:46px;border:1.5px solid var(--line);border-radius:10px;padding:0 10px">
                    <input type="text" name="note" placeholder="Note (e.g. new rate sheet)" style="flex:1;min-width:180px">
                    <button class="btn ghost" type="submit">Set rate</button>
                </form>
            </details>
        @endforeach

        <div class="card">
            <h2>Add a billing code</h2>
            <form method="post" action="{{ route('staff.carriers.billing-codes.create', $carrier) }}" class="stack" style="max-width:none">
                @csrf
                <div class="grid" style="margin:0">
                    <div><label>Code</label><input type="text" name="code" maxlength="40" required></div>
                    <div><label>Name</label><input type="text" name="name" maxlength="100" required></div>
                    <div><label>Per month ($)</label><input type="text" name="monthly" inputmode="decimal" required></div>
                    <div><label>Status</label><select name="status"><option value="live">live</option><option value="retired">retired</option></select></div>
                </div>
                <div><label>Rules</label><textarea name="rules" rows="2"></textarea></div>
                <div class="actions"><button class="btn" type="submit">Add code</button></div>
            </form>
        </div>
    @endif
@endsection
