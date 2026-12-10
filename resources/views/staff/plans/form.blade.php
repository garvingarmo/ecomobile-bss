@extends('layouts.staff')
@section('title', $plan->exists ? 'Edit '.$plan->code : 'New plan')
@section('content')
    @php
        $v = fn ($k, $d = null) => old($k, $plan->$k ?? $d);
        $chk = fn ($k) => (bool) old($k, $plan->$k);
        $states = ['AL','AK','AZ','AR','CA','CO','CT','DE','DC','FL','GA','HI','ID','IL','IN','IA','KS','KY','LA','ME','MD','MA','MI','MN','MS','MO','MT','NE','NV','NH','NJ','NM','NY','NC','ND','OH','OK','OR','PA','RI','SC','SD','TN','TX','UT','VT','VA','WA','WV','WI','WY','PR'];
        // Data as amount + unit: GB when the value is whole GB, otherwise MB.
        $amount = function (string $f, ?int $mb) {
            $unit = old($f.'_unit', $mb === null || $mb % 1024 === 0 ? 'GB' : 'MB');
            $val = old($f.'_amount', $mb === null ? '' : ($unit === 'GB' ? rtrim(rtrim(number_format($mb / 1024, 3, '.', ''), '0'), '.') : (string) $mb));
            return [$val, $unit];
        };
        // Defaults for this plan's service type (prepaid / postpaid).
        $pfx = ($plan->service_type ?? 'prepaid') === 'postpaid' ? 'plans.postpaid.' : 'plans.';
        $defaults = collect(['grace_days', 'number_retention_days', 'reactivation_fee_cents'])->mapWithKeys(fn ($k) => [$k => \App\Support\Settings::get($pfx.$k)])->all();
        // "More settings" opens when something in it differs from the defaults or has an error.
        $moreOpen = $errors->hasAny(['grace_days', 'number_retention_days', 'reactivation_fee', 'fallback_plan_id', 'max_cycles_per_customer', 'advance_months_max', 'advance_discount_pct', 'autopay_discount_card', 'autopay_discount_bank', 'tax_mode', 'tax_product_code'])
            || $plan->grace_days !== null || $plan->number_retention_days !== null || $plan->reactivation_fee_cents !== null || $plan->fallback_plan_id || $plan->max_cycles_per_customer
            || ($plan->advance_months_max ?? 1) > 1 || $plan->advance_discount_pct || $plan->autopay_discount_card_cents || $plan->autopay_discount_bank_cents || $plan->tax_mode || $plan->tax_product_code;
    @endphp
    <x-head :title="$plan->exists ? 'Edit '.$plan->name : 'New plan'" :back="$plan->exists ? route('staff.plans.show', $plan) : route('staff.plans')" :back-label="$plan->exists ? $plan->name : 'Plans'"
        :lead="$plan->exists ? 'Details only: price, carriers and status are set on the plan page.' : 'Starts as a draft. Then set its price and carrier on the plan page.'" />
    @if ($errors->any())<div class="msg bad">{{ $errors->first() }}</div>@endif

    <form method="post" action="{{ $plan->exists ? route('staff.plans.update', $plan) : route('staff.plans.store') }}">
        @csrf
        <x-section title="Basics" lead="What dealers and customers see, and how staff find it.">
            <div class="form-grid">
                <div class="field span2"><label>Name customers see</label><input type="text" name="name" value="{{ $v('name') }}" required maxlength="150" placeholder="e.g. $10 Unlimited Talk & Text + 1GB"></div>
                <div class="field"><label>Badge</label><input type="text" name="badge" value="{{ $v('badge') }}" maxlength="40" placeholder="e.g. Most popular"></div>
                <div class="field"><label>Internal name</label><input type="text" name="internal_name" value="{{ $v('internal_name') }}" required maxlength="150"><div class="hint">Staff only.</div></div>
                <div class="field"><label>Dealer portal plan ID (optional)</label><input type="text" name="portal_plan_id" value="{{ $v('portal_plan_id') }}" maxlength="20" placeholder="e.g. 100103">@error('portal_plan_id')<div class="err">{{ $message }}</div>@enderror<div class="hint">The portal's own ID for this plan; the portal may send it instead of the code.</div></div>
                <div class="field"><label>Telgoo5 plan code (optional)</label><input type="text" name="t5_plan_code" value="{{ $v('t5_plan_code') }}" maxlength="40" placeholder="PLAN_CODE in Telgoo5">@error('t5_plan_code')<div class="err">{{ $message }}</div>@enderror<div class="hint">Needed to activate this plan through Telgoo5: the PLAN_CODE of plan_list (the dealer portal's t5_plan_code). Its plan ID per state is read from Telgoo5.</div></div>
                @if (($plan->kind ?? 'plan') !== 'addon')
                    <div class="field"><label>Activate through</label><select name="activate_via">@foreach (\App\Models\Plan::ACTIVATE_VIA as $k => $l)<option value="{{ $k }}" @selected(old('activate_via', $plan->exists ? $plan->activatesVia() : 'telgoo5') === $k)>{{ $l }}</option>@endforeach</select>@error('activate_via')<div class="err">{{ $message }}</div>@enderror<div class="hint">How new lines on this plan are made. Through Telgoo5: needs the Telgoo5 plan code. Directly with the carrier: needs a carrier plan linked. Which screens offer the plan is set under Sold in (CSR = the BSS activation screens).</div></div>
                @endif
                @unless ($plan->exists)<div class="field"><label>Code</label><input type="text" name="code" value="{{ old('code') }}" required maxlength="40">@error('code')<div class="err">{{ $message }}</div>@enderror<div class="hint">Letters, numbers, dashes; saved in capitals. Cannot be changed later.</div></div>@endunless
                <div class="field wide"><label>Description</label><textarea name="description" rows="2" placeholder="One or two sentences for the portal and the customer sites.">{{ $v('description') }}</textarea></div>
            </div>
        </x-section>

        <x-section title="Allowance" lead="What the customer gets each cycle.">
            <div class="form-grid">
                <div class="field"><label>Talk</label>
                    <div class="checks" style="margin-bottom:8px"><label><input class="unl" type="checkbox" name="unlimited_talk" value="1" @checked($chk('unlimited_talk'))> Unlimited</label></div>
                    <input class="if-limited" type="text" inputmode="numeric" name="talk_minutes" value="{{ $v('talk_minutes') }}" placeholder="Minutes"></div>
                <div class="field"><label>Text</label>
                    <div class="checks" style="margin-bottom:8px"><label><input class="unl" type="checkbox" name="unlimited_text" value="1" @checked($chk('unlimited_text'))> Unlimited</label></div>
                    <input class="if-limited" type="text" inputmode="numeric" name="texts" value="{{ $v('texts') }}" placeholder="Texts"></div>
                <div class="field"><label>Data</label>
                    <div class="checks" style="margin-bottom:8px"><label><input class="unl" type="checkbox" name="unlimited_data" value="1" @checked($chk('unlimited_data'))> Unlimited</label></div>
                    @php
                        [$hv, $hu] = $amount('high_speed', $plan->high_speed_mb);
                    @endphp
                    <div class="amount if-limited"><input type="text" inputmode="decimal" name="high_speed_amount" value="{{ $hv }}" placeholder="High speed"><select name="high_speed_unit"><option @selected($hu === 'GB')>GB</option><option @selected($hu === 'MB')>MB</option></select></div></div>
                <div class="field"><label>After high speed</label><input type="text" name="after_high_speed" value="{{ $v('after_high_speed') }}" placeholder="e.g. 128 kbps"><div class="hint">Empty: data stops.</div></div>
                <div class="field"><label>Total data, slow included</label>
                    @php
                        [$dv, $du] = $amount('data', $plan->data_mb);
                    @endphp
                    <div class="amount"><input type="text" inputmode="decimal" name="data_amount" value="{{ $dv }}"><select name="data_unit"><option @selected($du === 'GB')>GB</option><option @selected($du === 'MB')>MB</option></select></div><div class="hint">Empty: same as high speed.</div></div>
                <div class="field"><label>Hotspot</label>
                    @php
                        [$sv, $su] = $amount('hotspot', $plan->hotspot_mb);
                    @endphp
                    <div class="amount"><input type="text" inputmode="decimal" name="hotspot_amount" value="{{ $sv }}"><select name="hotspot_unit"><option @selected($su === 'GB')>GB</option><option @selected($su === 'MB')>MB</option></select></div><div class="hint">Empty: not limited. 0: no hotspot.</div></div>
                <div class="field"><label>Cycle</label><select name="cycle_type"><option value="days" @selected($v('cycle_type') === 'days')>Number of days</option><option value="month" @selected($v('cycle_type') === 'month')>Calendar month</option></select></div>
                <div class="field"><label>Days per cycle</label><input type="text" inputmode="numeric" name="cycle_days" value="{{ $v('cycle_days') }}" required></div>
                <div class="field wide checks">@foreach (['international' => 'International calling', 'roaming' => 'Roaming'] as $k => $l)<label><input type="checkbox" name="{{ $k }}" value="1" @checked($chk($k))> {{ $l }}</label>@endforeach</div>
            </div>
        </x-section>

        <x-section title="Where it is sold">
            @php
                $someStates = old('states_mode', $plan->states === null ? 'all' : 'some');
            @endphp
            <div class="field-block">
                <div class="block-label">Networks</div>
                <div class="checks">@foreach (\App\Models\Plan::NETWORKS as $k => $l)<label><input type="checkbox" name="networks[]" value="{{ $k }}" @checked(in_array($k, old('networks', $plan->networks ?? []), true))> {{ $l }}</label>@endforeach</div>
            </div>
            <div class="field-block">
                <div class="block-label">Sold in</div>
                <div class="checks grid-checks">@foreach (\App\Models\Plan::CHANNELS as $k => $l)<label><input type="checkbox" name="channels[]" value="{{ $k }}" @checked(in_array($k, old('channels', $plan->channels ?? []), true))> {{ $l }}</label>@endforeach</div>
            </div>
            <div class="field-block">
                <div class="block-label">SIM</div>
                <div class="checks grid-checks">@foreach (['esim_allowed' => 'eSIM allowed', 'physical_allowed' => 'Physical SIM allowed', 'byod_only' => 'Bring your own device only', 'in_activation_wizard' => 'Shown in the activation wizard'] as $k => $l)<label><input type="checkbox" name="{{ $k }}" value="1" @checked($chk($k))> {{ $l }}</label>@endforeach
                    @foreach (['allow_new' => 'Sold for new numbers', 'allow_port_in' => 'Sold for port-ins'] as $k => $l)<label><input type="hidden" name="{{ $k }}" value="0"><input type="checkbox" name="{{ $k }}" value="1" @checked($plan->exists ? $chk($k) : old($k, true))> {{ $l }}</label>@endforeach</div>
            </div>
            <div class="field-block">
                <div class="block-label">States</div>
                <div class="checks"><label><input type="radio" name="states_mode" value="all" @checked($someStates === 'all')> Every state</label><label><input type="radio" name="states_mode" value="some" @checked($someStates === 'some')> Only the states ticked below</label></div>
                <div class="checks states-grid">@foreach ($states as $s)<label><input type="checkbox" name="states[]" value="{{ $s }}" @checked(in_array($s, old('states', $plan->states ?? []), true))> {{ $s }}</label>@endforeach</div>
            </div>
            <div class="field-block">
                <div class="block-label">Who may sell it</div>
                <div class="checks">@foreach (\App\Models\User::ROLES as $r)<label><input type="checkbox" name="seller_roles[]" value="{{ $r }}" @checked(in_array($r, old('seller_roles', $plan->seller_roles ?? []), true))> {{ ucfirst($r) }}</label>@endforeach</div>
                <div class="hint">None ticked: every role.</div>
            </div>
        </x-section>

        <x-section title="Listing" lead="How the portal and the customer sites list it.">
            <div class="form-grid">
                <div class="field"><label>Group</label><select name="group">@foreach (\App\Models\Plan::GROUPS as $k => $l)<option value="{{ $k }}" @selected($v('group') === $k)>{{ $l }}</option>@endforeach</select><div class="hint">Each group is listed apart.</div></div>
                <div class="field"><label>Display order</label><input type="text" inputmode="numeric" name="display_order" value="{{ $v('display_order') }}" required><div class="hint">Lower comes first.</div></div>
                <div class="field"><label>Kind</label><select name="kind">@foreach (\App\Models\Plan::KINDS as $k => $l)<option value="{{ $k }}" @selected(($v('kind') ?: (request('kind') === 'addon' ? 'addon' : 'plan')) === $k)>{{ $l }}</option>@endforeach</select><div class="hint">A data top-up is bought on top of a line's plan; it never starts a line.</div></div>
                <div class="field"><label>Top-up lasts (add-ons)</label><select name="addon_validity">@foreach (\App\Models\Plan::ADDON_VALIDITY as $k => $l)<option value="{{ $k }}" @selected(($v('addon_validity') ?: 'period') === $k)>{{ $l }}</option>@endforeach</select><div class="hint">Days: the cycle length below.</div></div>
                <div class="field"><label>Top-up type</label><select name="addon_type">@foreach (\App\Models\Plan::ADDON_TYPES as $k => $l)<option value="{{ $k }}" @selected(($v('addon_type') ?: 'data') === $k)>{{ $l }}</option>@endforeach</select></div>
                <div class="field"><label>International calling kind</label><select name="ild_kind"><option value="">–</option>@foreach (\App\Models\Plan::ILD_KINDS as $k => $l)<option value="{{ $k }}" @selected($v('ild_kind') === $k)>{{ $l }}</option>@endforeach</select><div class="hint">For an international calling top-up: what NetworkIP loads on the line's PIN.</div></div>
                <div class="field"><label>Plan type</label><select name="plan_type">@foreach (\App\Models\Plan::PLAN_TYPES as $k => $l)<option value="{{ $k }}" @selected($v('plan_type') === $k)>{{ $l }}</option>@endforeach</select></div>
                <div class="field"><label>Account</label><select name="account_type">@foreach (\App\Models\Plan::ACCOUNT_TYPES as $k => $l)<option value="{{ $k }}" @selected($v('account_type') === $k)>{{ $l }}</option>@endforeach</select></div>
                <div class="field"><label>Max lines per account</label><input type="text" inputmode="numeric" name="max_lines" value="{{ $v('max_lines') }}" required></div>
                <div class="field"><label>Service</label><select name="service_type"><option value="prepaid" @selected($v('service_type') === 'prepaid')>Prepaid</option><option value="postpaid" @selected($v('service_type') === 'postpaid')>Postpaid</option></select></div>
            </div>
        </x-section>

        <details class="section more" @if ($moreOpen) open @endif>
            <summary class="section-head"><div><h2>More settings</h2><p class="section-lead">This plan's own lifecycle, discounts and tax. Empty or "Default": the company setting (Settings → Plans and lifecycle).</p></div></summary>
            <div class="section-body">
                <div class="block-label">Lifecycle</div>
                <div class="checks grid-checks" style="margin-bottom:14px">@foreach (['auto_renew_allowed' => 'Auto-renew allowed', 'autopay_allowed' => 'AutoPay allowed', 'notifications' => 'Send customer notifications'] as $k => $l)<label><input type="checkbox" name="{{ $k }}" value="1" @checked($chk($k))> {{ $l }}</label>@endforeach</div>
                <div class="form-grid">
                    <div class="field"><label>Grace period after expiry (days)</label><input type="text" inputmode="numeric" name="grace_days" value="{{ $v('grace_days') }}" placeholder="Default ({{ $defaults['grace_days'] }})"><div class="hint">Line suspended during it, then deactivated.</div></div>
                    <div class="field"><label>Reactivate within (days after deactivation)</label><input type="text" inputmode="numeric" name="number_retention_days" value="{{ $v('number_retention_days') }}" placeholder="Default ({{ $defaults['number_retention_days'] }})"></div>
                    <div class="field"><label>Reactivation fee ($)</label><input type="text" inputmode="decimal" name="reactivation_fee" value="{{ old('reactivation_fee', $plan->reactivation_fee_cents === null ? '' : number_format($plan->reactivation_fee_cents / 100, 2, '.', '')) }}" placeholder="Default ({{ Fmt::money($defaults['reactivation_fee_cents']) }})"></div>
                    <div class="field"><label>Fallback plan</label><select name="fallback_plan_id"><option value="">None</option>@foreach ($others as $o)<option value="{{ $o->id }}" @selected((int) $v('fallback_plan_id') === $o->id)>{{ $o->name }} ({{ $o->code }})</option>@endforeach</select><div class="hint">Where a line goes when it cannot renew on this plan.</div></div>
                    <div class="field"><label>Most periods per customer</label><input type="text" inputmode="numeric" name="max_cycles_per_customer" value="{{ $v('max_cycles_per_customer') }}" placeholder="No limit"><div class="hint">E.g. 2 for a visitor plan.</div></div>
                </div>
                <div class="block-label" style="margin-top:18px">Discounts</div>
                <div class="form-grid">
                    <div class="field"><label>Buy up to (months ahead)</label><input type="text" inputmode="numeric" name="advance_months_max" value="{{ $v('advance_months_max', 1) }}" required></div>
                    <div class="field"><label>Discount when buying ahead (%)</label><input type="text" inputmode="numeric" name="advance_discount_pct" value="{{ $v('advance_discount_pct', 0) }}" required></div>
                    <div class="field"><label>AutoPay discount, card ($)</label><input type="text" inputmode="decimal" name="autopay_discount_card" value="{{ old('autopay_discount_card', number_format(($plan->autopay_discount_card_cents ?? 0) / 100, 2)) }}"></div>
                    <div class="field"><label>AutoPay discount, bank ($)</label><input type="text" inputmode="decimal" name="autopay_discount_bank" value="{{ old('autopay_discount_bank', number_format(($plan->autopay_discount_bank_cents ?? 0) / 100, 2)) }}"></div>
                </div>
                <div class="block-label" style="margin-top:18px">Tax</div>
                <div class="form-grid">
                    <div class="field"><label>Prices are shown</label><select name="tax_mode"><option value="">Default</option><option value="added" @selected($v('tax_mode') === 'added')>Plus tax</option><option value="included" @selected($v('tax_mode') === 'included')>Tax included</option></select></div>
                    <div class="field"><label>Tax service product code</label><input type="text" name="tax_product_code" value="{{ $v('tax_product_code') }}" maxlength="40"></div>
                    <div class="field checks" style="align-self:end;padding-bottom:12px"><label><input type="checkbox" name="regulatory_fee" value="1" @checked($chk('regulatory_fee'))> Regulatory fee applies</label></div>
                </div>
            </div>
        </details>

        <x-section>
            <div class="form-foot" style="margin:0;padding:0;border:0"><x-reason /><button class="btn" type="submit">{{ $plan->exists ? 'Save changes' : 'Create plan' }}</button></div>
        </x-section>
    </form>
@endsection
