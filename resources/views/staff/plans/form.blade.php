@extends('layouts.staff')
@section('title', $plan->exists ? 'Edit '.$plan->code : 'New plan')
@section('content')
    @php($v = fn ($k, $d = null) => old($k, $plan->$k ?? $d))
    @php($chk = fn ($k) => (bool) old($k, $plan->$k))
    @php($states = ['AL','AK','AZ','AR','CA','CO','CT','DE','DC','FL','GA','HI','ID','IL','IN','IA','KS','KY','LA','ME','MD','MA','MI','MN','MS','MO','MT','NE','NV','NH','NJ','NM','NY','NC','ND','OH','OK','OR','PA','RI','SC','SD','TN','TX','UT','VT','VA','WA','WV','WI','WY','PR'])
    <p class="small"><a href="{{ $plan->exists ? route('staff.plans.show', $plan) : route('staff.plans') }}">← {{ $plan->exists ? $plan->name : 'Plans' }}</a></p>
    <h1>{{ $plan->exists ? 'Edit '.$plan->name : 'New plan' }}</h1>
    <p class="lead">{{ $plan->exists ? 'Details only: price, carriers and status are set on the plan page.' : 'Starts as a draft. Then set its price and carrier on the plan page.' }}</p>
    @if ($errors->any())<div class="msg bad">{{ $errors->first() }}</div>@endif
    <form method="post" action="{{ $plan->exists ? route('staff.plans.update', $plan) : route('staff.plans.store') }}">
        @csrf
        <div class="card">
            <h2>Basics</h2>
            <div class="grid" style="margin:0">
                @unless ($plan->exists)<div><label>Code</label><input type="text" name="code" value="{{ old('code') }}" required maxlength="40"><div class="hint">Letters, numbers, dashes. Saved in capitals.</div></div>@endunless
                <div><label>Internal name</label><input type="text" name="internal_name" value="{{ $v('internal_name') }}" required maxlength="150"></div>
                <div><label>Name customers see</label><input type="text" name="name" value="{{ $v('name') }}" required maxlength="150"></div>
                <div><label>Badge</label><input type="text" name="badge" value="{{ $v('badge') }}" maxlength="40" placeholder="e.g. Most popular"></div>
            </div>
            <div style="margin-top:12px"><label>Description</label><textarea name="description" rows="2">{{ $v('description') }}</textarea></div>
            <div class="grid" style="margin:12px 0 0">
                <div><label>Plan type</label><select name="plan_type">@foreach (\App\Models\Plan::PLAN_TYPES as $k => $l)<option value="{{ $k }}" @selected($v('plan_type') === $k)>{{ $l }}</option>@endforeach</select></div>
                <div><label>Service type</label><select name="service_type"><option value="prepaid" @selected($v('service_type') === 'prepaid')>Prepaid</option><option value="postpaid" @selected($v('service_type') === 'postpaid')>Postpaid</option></select></div>
                <div><label>Account</label><select name="account_type">@foreach (\App\Models\Plan::ACCOUNT_TYPES as $k => $l)<option value="{{ $k }}" @selected($v('account_type') === $k)>{{ $l }}</option>@endforeach</select></div>
                <div><label>Group</label><select name="group">@foreach (\App\Models\Plan::GROUPS as $k => $l)<option value="{{ $k }}" @selected($v('group') === $k)>{{ $l }}</option>@endforeach</select><div class="hint">Websites and the portal list each group apart.</div></div>
                <div><label>Display order</label><input type="text" inputmode="numeric" name="display_order" value="{{ $v('display_order') }}" required></div>
                <div><label>Max lines per account</label><input type="text" inputmode="numeric" name="max_lines" value="{{ $v('max_lines') }}" required></div>
            </div>
            <div class="actions" style="margin-top:12px"><span class="small"><b>Networks:</b></span>@foreach (\App\Models\Plan::NETWORKS as $k => $l)<label style="font-weight:400"><input type="checkbox" name="networks[]" value="{{ $k }}" @checked(in_array($k, old('networks', $plan->networks ?? []), true))> {{ $l }}</label>@endforeach</div>
        </div>

        <div class="card">
            <h2>Allowances</h2>
            <div class="actions" style="margin-bottom:12px">@foreach (['unlimited_talk' => 'Unlimited talk', 'unlimited_text' => 'Unlimited text', 'unlimited_data' => 'Unlimited data', 'international' => 'International calling', 'roaming' => 'Roaming'] as $k => $l)<label style="font-weight:400"><input type="checkbox" name="{{ $k }}" value="1" @checked($chk($k))> {{ $l }}</label>@endforeach</div>
            <div class="grid" style="margin:0">
                <div><label>Minutes</label><input type="text" inputmode="numeric" name="talk_minutes" value="{{ $v('talk_minutes') }}"></div>
                <div><label>Texts</label><input type="text" inputmode="numeric" name="texts" value="{{ $v('texts') }}"></div>
                <div><label>Data (MB)</label><input type="text" inputmode="numeric" name="data_mb" value="{{ $v('data_mb') }}"><div class="hint">1 GB = 1024 MB</div></div>
                <div><label>High-speed data (MB)</label><input type="text" inputmode="numeric" name="high_speed_mb" value="{{ $v('high_speed_mb') }}"></div>
                <div><label>After high-speed data</label><input type="text" name="after_high_speed" value="{{ $v('after_high_speed') }}" placeholder="e.g. 128 kbps"></div>
                <div><label>Hotspot (MB)</label><input type="text" inputmode="numeric" name="hotspot_mb" value="{{ $v('hotspot_mb') }}"></div>
                <div><label>Cycle</label><select name="cycle_type"><option value="days" @selected($v('cycle_type') === 'days')>Number of days</option><option value="month" @selected($v('cycle_type') === 'month')>Calendar month</option></select></div>
                <div><label>Days per cycle</label><input type="text" inputmode="numeric" name="cycle_days" value="{{ $v('cycle_days') }}" required></div>
            </div>
        </div>

        <div class="card">
            <h2>Availability</h2>
            @php($someStates = old('states_mode', $plan->states === null ? 'all' : 'some'))
            <div class="actions"><label style="font-weight:400"><input type="radio" name="states_mode" value="all" @checked($someStates === 'all')> Sold in every state</label><label style="font-weight:400"><input type="radio" name="states_mode" value="some" @checked($someStates === 'some')> Only in these states:</label></div>
            <div class="actions" style="margin:8px 0 14px;gap:6px 12px">@foreach ($states as $s)<label style="font-weight:400;margin:0"><input type="checkbox" name="states[]" value="{{ $s }}" @checked(in_array($s, old('states', $plan->states ?? []), true))> {{ $s }}</label>@endforeach</div>
            <div class="actions"><span class="small"><b>Sales channels:</b></span>@foreach (\App\Models\Plan::CHANNELS as $k => $l)<label style="font-weight:400"><input type="checkbox" name="channels[]" value="{{ $k }}" @checked(in_array($k, old('channels', $plan->channels ?? []), true))> {{ $l }}</label>@endforeach</div>
            <div class="actions" style="margin-top:10px">@foreach (['in_activation_wizard' => 'Shown in the activation wizard', 'esim_allowed' => 'eSIM allowed', 'physical_allowed' => 'Physical SIM allowed', 'byod_only' => 'Bring your own device only'] as $k => $l)<label style="font-weight:400"><input type="checkbox" name="{{ $k }}" value="1" @checked($chk($k))> {{ $l }}</label>@endforeach</div>
            <div class="actions" style="margin-top:10px"><span class="small"><b>Only these roles may sell it</b> (none ticked = every role):</span>@foreach (\App\Models\User::ROLES as $r)<label style="font-weight:400"><input type="checkbox" name="seller_roles[]" value="{{ $r }}" @checked(in_array($r, old('seller_roles', $plan->seller_roles ?? []), true))> {{ $r }}</label>@endforeach</div>
        </div>

        <div class="card">
            <h2>Lifecycle</h2>
            <p class="hint" style="margin-top:0">Empty = the company default (Settings → Plans and lifecycle).</p>
            <div class="actions" style="margin-bottom:12px">@foreach (['auto_renew_allowed' => 'Auto-renew allowed', 'autopay_allowed' => 'AutoPay allowed', 'notifications' => 'Send customer notifications'] as $k => $l)<label style="font-weight:400"><input type="checkbox" name="{{ $k }}" value="1" @checked($chk($k))> {{ $l }}</label>@endforeach</div>
            <div class="grid" style="margin:0">
                <div><label>Grace days after expiry</label><input type="text" inputmode="numeric" name="grace_days" value="{{ $v('grace_days') }}" placeholder="default"></div>
                <div><label>Line during grace</label><select name="grace_status"><option value="">Default</option><option value="active" @selected($v('grace_status') === 'active')>Stays active</option><option value="suspended" @selected($v('grace_status') === 'suspended')>Suspended</option></select></div>
                <div><label>Line after grace</label><select name="after_grace_status"><option value="">Default</option><option value="suspended" @selected($v('after_grace_status') === 'suspended')>Suspended</option><option value="deactivated" @selected($v('after_grace_status') === 'deactivated')>Deactivated</option></select></div>
                <div><label>Fallback plan</label><select name="fallback_plan_id"><option value="">None</option>@foreach ($others as $o)<option value="{{ $o->id }}" @selected((int) $v('fallback_plan_id') === $o->id)>{{ $o->name }} ({{ $o->code }})</option>@endforeach</select><div class="hint">Where a line goes when it cannot renew on this plan.</div></div>
                <div><label>Most periods per customer</label><input type="text" inputmode="numeric" name="max_cycles_per_customer" value="{{ $v('max_cycles_per_customer') }}" placeholder="no limit"><div class="hint">E.g. 2 for a visitor plan (per phone number).</div></div>
                <div><label>Buy up to (months ahead)</label><input type="text" inputmode="numeric" name="advance_months_max" value="{{ $v('advance_months_max', 1) }}" required></div>
                <div><label>Discount when buying ahead (%)</label><input type="text" inputmode="numeric" name="advance_discount_pct" value="{{ $v('advance_discount_pct', 0) }}" required></div>
                <div><label>AutoPay discount, card ($)</label><input type="text" inputmode="decimal" name="autopay_discount_card" value="{{ old('autopay_discount_card', number_format(($plan->autopay_discount_card_cents ?? 0) / 100, 2)) }}"></div>
                <div><label>AutoPay discount, bank ($)</label><input type="text" inputmode="decimal" name="autopay_discount_bank" value="{{ old('autopay_discount_bank', number_format(($plan->autopay_discount_bank_cents ?? 0) / 100, 2)) }}"></div>
            </div>
        </div>

        <div class="card">
            <h2>Tax</h2>
            <div class="grid" style="margin:0">
                <div><label>Prices are shown</label><select name="tax_mode"><option value="">Company setting</option><option value="added" @selected($v('tax_mode') === 'added')>Plus tax</option><option value="included" @selected($v('tax_mode') === 'included')>Tax included</option></select></div>
                <div><label>Tax service product code</label><input type="text" name="tax_product_code" value="{{ $v('tax_product_code') }}" maxlength="40"></div>
                <div><label style="font-weight:400;margin-top:28px"><input type="checkbox" name="regulatory_fee" value="1" @checked($chk('regulatory_fee'))> Regulatory fee applies</label></div>
            </div>
        </div>

        <div class="card">
            <div class="stack" style="max-width:none">
                <div><label for="reason">Why</label><input id="reason" type="text" name="reason" required minlength="5" maxlength="255" value="{{ old('reason') }}"></div>
                <div class="actions"><button class="btn" type="submit">{{ $plan->exists ? 'Save changes' : 'Create plan' }}</button></div>
            </div>
        </div>
    </form>
@endsection
