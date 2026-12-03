@extends('layouts.staff')
@section('title', ($plan->exists ? $plan->code : 'New plan').' · '.$carrier->name)
@section('content')
    <p class="small"><a href="{{ route('staff.carriers.plans', $carrier) }}">← {{ $carrier->name }} plans</a></p>
    <h1>{{ $plan->exists ? 'Plan '.$plan->code : 'Add a plan' }}</h1>
    <p class="lead">{{ $carrier->name }}'s own plan, as in its catalog. Not shown to dealers or customers.</p>
    <div class="card">
        <form method="post" action="{{ $plan->exists ? route('staff.carriers.plans.update', [$carrier, $plan]) : route('staff.carriers.plans.create', $carrier) }}" class="stack" style="max-width:none">
            @csrf
            <div class="grid" style="margin:0">
                <div><label>Carrier's code / ID</label><input type="text" name="code" value="{{ old('code', $plan->code) }}" required maxlength="60">@error('code')<div class="err">{{ $message }}</div>@enderror</div>
                <div><label>Carrier's name</label><input type="text" name="name" value="{{ old('name', $plan->name) }}" required maxlength="150"></div>
                <div><label>Status</label><select name="status">@foreach (\App\Models\CarrierPlan::STATUSES as $s)<option value="{{ $s }}" @selected(old('status', $plan->status) === $s)>{{ $s }}</option>@endforeach</select></div>
                <div><label>Validity (days)</label><input type="text" inputmode="numeric" name="validity_days" value="{{ old('validity_days', $plan->validity_days) }}"></div>
            </div>
            <div class="grid" style="margin:0">
                <div><label>Total data (MB)</label><input type="text" inputmode="numeric" name="data_mb" value="{{ old('data_mb', $plan->data_mb) }}"></div>
                <div><label>High-speed data (MB)</label><input type="text" inputmode="numeric" name="high_speed_mb" value="{{ old('high_speed_mb', $plan->high_speed_mb) }}"></div>
                <div><label>Hotspot (MB)</label><input type="text" inputmode="numeric" name="hotspot_mb" value="{{ old('hotspot_mb', $plan->hotspot_mb) }}"></div>
                <div><label>Talk (minutes)</label><input type="text" inputmode="numeric" name="talk_minutes" value="{{ old('talk_minutes', $plan->talk_minutes) }}"></div>
                <div><label>Texts</label><input type="text" inputmode="numeric" name="texts" value="{{ old('texts', $plan->texts) }}"></div>
            </div>
            <div class="actions">
                @foreach (['unlimited_talk' => 'Unlimited talk', 'unlimited_text' => 'Unlimited text', 'unlimited_data' => 'Unlimited data', 'international' => 'International', 'esim_allowed' => 'eSIM allowed', 'byod_allowed' => 'BYOD allowed', 'pool_capable' => 'Can pool (family)'] as $k => $l)
                    <label style="font-weight:400"><input type="checkbox" name="{{ $k }}" value="1" @checked(old($k, $plan->$k))> {{ $l }}</label>
                @endforeach
            </div>
            <div class="grid" style="margin:0">
                <div><label>Carrier ends the plan at expiry</label><select name="carrier_enforces_expiry"><option value="">Not known</option><option value="1" @selected($plan->carrier_enforces_expiry === true)>Yes</option><option value="0" @selected($plan->carrier_enforces_expiry === false)>No</option></select></div>
                <div><label>Balances at renewal</label><select name="balances_at_renewal"><option value="">Not known</option><option value="reset" @selected($plan->balances_at_renewal === 'reset')>Reset</option><option value="carry_over" @selected($plan->balances_at_renewal === 'carry_over')>Carry over</option></select></div>
                <div><label>Area limits</label><input type="text" name="area_limits" value="{{ old('area_limits', $plan->area_limits) }}" maxlength="255"></div>
            </div>
            <div><label>Notes</label><textarea name="notes" rows="3">{{ old('notes', $plan->notes) }}</textarea></div>
            <div class="actions"><button class="btn" type="submit">Save plan</button></div>
        </form>
    </div>

    @if ($plan->exists)
        <div class="card">
            <h2>Wholesale cost</h2>
            <div class="table-wrap" style="margin-bottom:14px">
                <table>
                    <thead><tr><th>From</th><th>To</th><th>Per month</th><th>Set by</th><th>Note</th></tr></thead>
                    <tbody>
                    @forelse ($plan->costs as $c)
                        <tr><td>{{ $c->effective_from->format('M j, Y') }}</td><td>{{ $c->effective_to?->format('M j, Y') ?? 'now' }}</td><td>${{ number_format($c->monthly_cents / 100, 2) }}</td><td class="small">{{ $c->set_by }}</td><td class="small">{{ $c->note }}</td></tr>
                    @empty
                        <tr><td colspan="5" class="muted">No cost yet.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
            <form method="post" action="{{ route('staff.carriers.plans.cost', [$carrier, $plan]) }}" class="actions">
                @csrf
                <input type="text" name="monthly" inputmode="decimal" placeholder="$ per month" required style="width:150px">
                <input type="date" name="effective_from" value="{{ now()->toDateString() }}" required style="width:auto;min-height:46px;border:1.5px solid var(--line);border-radius:10px;padding:0 10px">
                <input type="text" name="note" placeholder="Note (e.g. contract amendment)" style="flex:1;min-width:180px">
                <button class="btn ghost" type="submit">Set cost</button>
            </form>
        </div>
    @endif
@endsection
