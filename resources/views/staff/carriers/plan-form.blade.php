@extends('layouts.staff')
@section('title', ($plan->exists ? $plan->code : 'New plan').' · '.$carrier->name)
@section('content')
    <x-head :title="$plan->exists ? 'Plan '.$plan->code : 'Add a plan'" :status="$plan->exists ? $plan->status : null"
        :back="route('staff.carriers.plans', $carrier)" :back-label="$carrier->name.' plans'"
        :lead="$carrier->name.'\'s own plan, as in its catalog. Not shown to dealers or customers.'" />
    <form method="post" action="{{ $plan->exists ? route('staff.carriers.plans.update', [$carrier, $plan]) : route('staff.carriers.plans.create', $carrier) }}">
        @csrf
        <x-section title="Plan">
            <div class="form-grid">
                <div class="field"><label>Carrier's code / ID</label><input type="text" name="code" value="{{ old('code', $plan->code) }}" required maxlength="60">@error('code')<div class="err">{{ $message }}</div>@enderror</div>
                <div class="field"><label>Carrier's name</label><input type="text" name="name" value="{{ old('name', $plan->name) }}" required maxlength="150"></div>
                <div class="field"><label>Status</label><select name="status">@foreach (\App\Models\CarrierPlan::STATUSES as $s)<option value="{{ $s }}" @selected(old('status', $plan->status) === $s)>{{ ucfirst($s) }}</option>@endforeach</select></div>
                <div class="field"><label>Validity (days)</label><input type="text" inputmode="numeric" name="validity_days" value="{{ old('validity_days', $plan->validity_days) }}"></div>
            </div>
        </x-section>
        <x-section title="Allowances">
            <div class="form-grid">
                <div class="field"><label>Total data (MB)</label><input type="text" inputmode="numeric" name="data_mb" value="{{ old('data_mb', $plan->data_mb) }}"></div>
                <div class="field"><label>High-speed data (MB)</label><input type="text" inputmode="numeric" name="high_speed_mb" value="{{ old('high_speed_mb', $plan->high_speed_mb) }}"></div>
                <div class="field"><label>Hotspot (MB)</label><input type="text" inputmode="numeric" name="hotspot_mb" value="{{ old('hotspot_mb', $plan->hotspot_mb) }}"></div>
                <div class="field"><label>Talk (minutes)</label><input type="text" inputmode="numeric" name="talk_minutes" value="{{ old('talk_minutes', $plan->talk_minutes) }}"></div>
                <div class="field"><label>Texts</label><input type="text" inputmode="numeric" name="texts" value="{{ old('texts', $plan->texts) }}"></div>
            </div>
            <div class="checks grid-checks" style="margin-top:16px">
                @foreach (['unlimited_talk' => 'Unlimited talk', 'unlimited_text' => 'Unlimited text', 'unlimited_data' => 'Unlimited data', 'international' => 'International', 'esim_allowed' => 'eSIM allowed', 'byod_allowed' => 'BYOD allowed', 'pool_capable' => 'Can pool (family)'] as $k => $l)
                    <label><input type="checkbox" name="{{ $k }}" value="1" @checked(old($k, $plan->$k))> {{ $l }}</label>
                @endforeach
            </div>
        </x-section>
        <x-section title="Rules">
            <div class="form-grid">
                <div class="field"><label>Carrier ends the plan at expiry</label><select name="carrier_enforces_expiry"><option value="">Not known</option><option value="1" @selected($plan->carrier_enforces_expiry === true)>Yes</option><option value="0" @selected($plan->carrier_enforces_expiry === false)>No</option></select></div>
                <div class="field"><label>Balances at renewal</label><select name="balances_at_renewal"><option value="">Not known</option><option value="reset" @selected($plan->balances_at_renewal === 'reset')>Reset</option><option value="carry_over" @selected($plan->balances_at_renewal === 'carry_over')>Carry over</option></select></div>
                <div class="field"><label>Area limits</label><input type="text" name="area_limits" value="{{ old('area_limits', $plan->area_limits) }}" maxlength="255"></div>
                <div class="field wide"><label>Notes</label><textarea name="notes" rows="3">{{ old('notes', $plan->notes) }}</textarea></div>
            </div>
            <div class="form-foot"><button class="btn" type="submit">Save plan</button></div>
        </x-section>
    </form>
    @include('staff.carriers._cost')
@endsection
