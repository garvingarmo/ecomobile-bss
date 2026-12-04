@extends('layouts.staff')
@section('title', $plan->name)
@section('content')
    @php($admin = auth()->user()->hasRole('admin'))
    @php($money = fn ($c) => $c === null ? '–' : '$'.number_format($c / 100, 2))
    @include('staff.plans._tabs')
    <p class="small"><a href="{{ route('staff.plans') }}">← Plans</a></p>
    <div class="actions" style="justify-content:space-between;align-items:flex-start">
        <div>
            <h1>{{ $plan->name }} <span class="badge {{ ['active' => 'ok', 'retired' => 'bad', 'draft' => 'warning'][$plan->status] ?? '' }}">{{ $plan->status }}</span></h1>
            <p class="lead" style="margin:0"><span class="mono">{{ $plan->code }}</span> · {{ $plan->internal_name }} · {{ \App\Models\Plan::GROUPS[$plan->group] }} · {{ \App\Models\Plan::ACCOUNT_TYPES[$plan->account_type] }}</p>
        </div>
        @if ($admin)<a class="btn ghost" href="{{ route('staff.plans.edit', $plan) }}">Edit details</a>@endif
    </div>

    @if ($problems && $plan->status !== 'retired')
        <div class="msg warn" style="margin-top:14px"><b>Not ready to sell:</b> {{ implode(' ', $problems) }}</div>
    @endif

    <div class="grid" style="margin-top:14px">
        <div class="stat"><div class="n">{{ $price ? $money($price['price']) : '–' }}</div><div class="l">per {{ $plan->cycle_type === 'month' ? 'calendar month' : $plan->cycle_days.' days' }} · {{ ($plan->tax_mode ?? \App\Support\Settings::get('plans.tax_display')) === 'included' ? 'tax included' : 'plus tax' }}</div></div>
        <div class="stat"><div class="n" style="font-size:18px">{{ $price ? $money($price['activation_fee']).' / '.$money($price['sim_fee']) : '–' }}</div><div class="l">activation fee / SIM fee</div></div>
        <div class="stat"><div class="n" style="font-size:18px">{{ $plan->unlimited_talk ? '∞' : ($plan->talk_minutes ?? 0) }} · {{ $plan->unlimited_text ? '∞' : ($plan->texts ?? 0) }} · {{ $plan->unlimited_data ? '∞' : number_format(($plan->data_mb ?? 0) / 1024, 1).' GB' }}</div><div class="l">talk · text · data{{ $plan->high_speed_mb ? ' · '.number_format($plan->high_speed_mb / 1024, 1).' GB fast' : '' }}{{ $plan->after_high_speed ? ', then '.$plan->after_high_speed : '' }}</div></div>
        <div class="stat"><div class="n" style="font-size:18px">{{ $plan->max_lines }}</div><div class="l">max lines per account</div></div>
    </div>

    <div class="card">
        <h2>Where and how it is sold</h2>
        <dl class="kv">
            <dt>Networks</dt><dd>{{ implode(', ', array_map(fn ($n) => \App\Models\Plan::NETWORKS[$n] ?? $n, $plan->networks ?? [])) }}</dd>
            <dt>States</dt><dd>{{ $plan->states === null ? 'All states' : implode(', ', $plan->states) }}</dd>
            <dt>Channels</dt><dd>{{ implode(', ', array_map(fn ($c) => \App\Models\Plan::CHANNELS[$c] ?? $c, $plan->channels ?? [])) ?: 'none' }}</dd>
            <dt>SIM</dt><dd>{{ $plan->byod_only ? 'Bring your own device only' : collect(['eSIM' => $plan->esim_allowed, 'physical SIM' => $plan->physical_allowed])->filter()->keys()->implode(', ') }} · {{ $plan->in_activation_wizard ? 'in the activation wizard' : 'not in the activation wizard' }}</dd>
            <dt>Who may sell</dt><dd>{{ $plan->seller_roles ? implode(', ', $plan->seller_roles) : 'every role' }}</dd>
            <dt>Extras</dt><dd>{{ collect(['International' => $plan->international, 'Roaming' => $plan->roaming])->filter()->keys()->implode(', ') ?: 'none' }}{{ $plan->hotspot_mb ? ' · hotspot '.number_format($plan->hotspot_mb / 1024, 1).' GB' : '' }}</dd>
            <dt>Lifecycle</dt><dd>
                Auto-renew {{ $plan->auto_renew_allowed ? 'allowed' : 'not allowed' }} · AutoPay {{ $plan->autopay_allowed ? 'allowed' : 'not allowed' }}
                · grace {{ $plan->grace_days ?? \App\Support\Settings::get('plans.grace_days') }} days ({{ $plan->grace_status ?? \App\Support\Settings::get('plans.grace_status') }}), then {{ $plan->after_grace_status ?? \App\Support\Settings::get('plans.after_grace_status') }}
                @if ($plan->fallback) · falls back to <a href="{{ route('staff.plans.show', $plan->fallback) }}">{{ $plan->fallback->name }}</a>@endif
                @if ($plan->max_cycles_per_customer) · at most {{ $plan->max_cycles_per_customer }} periods per phone number @endif
                · notifications {{ $plan->notifications ? 'on' : 'off' }}</dd>
            <dt>Discounts</dt><dd>AutoPay {{ $money($plan->autopay_discount_card_cents) }} card / {{ $money($plan->autopay_discount_bank_cents) }} bank · up to {{ $plan->advance_months_max }} months ahead{{ $plan->advance_discount_pct ? ', '.$plan->advance_discount_pct.' % off' : '' }}</dd>
            <dt>Tax</dt><dd>{{ ($plan->tax_mode ?? 'company setting') }} · tax code {{ $plan->tax_product_code ?? '–' }} · regulatory fee {{ $plan->regulatory_fee ? 'yes' : 'no' }}</dd>
        </dl>
    </div>

    <h2>Carriers</h2>
    <div class="table-wrap" style="margin-bottom:12px">
        <table>
            <thead><tr><th>Carrier</th><th>Carrier plan</th><th>Billing code</th><th>Features</th><th>eSIM route</th><th>Cost</th><th>From</th><th>Until</th><th>Published</th>@if ($admin)<th></th>@endif</tr></thead>
            <tbody>
            @forelse ($mappings as $m)
                @php($live = $m->effective_from->isPast() && ($m->effective_to === null || $m->effective_to->isFuture()))
                <tr @if (! $live) style="opacity:.55" @endif>
                    <td>{{ $m->carrier->name }}</td>
                    <td class="mono">{{ $m->carrierPlan->code }} <span class="small muted">{{ $m->carrierPlan->name }}</span></td>
                    <td class="mono">{{ $m->billing_code }}</td><td class="small">{{ implode(', ', $m->features ?? []) }}</td>
                    <td>{{ $m->esim_route ? 'yes' : '' }}</td><td>{{ $money($m->carrierPlan->costOn()) }}</td>
                    <td>{{ $m->effective_from->format('M j, Y') }}</td><td>{{ $m->effective_to?->format('M j, Y') ?? '–' }}</td>
                    <td><span class="badge {{ ['published' => 'ok', 'failed' => 'bad'][$m->publish_status] ?? '' }}">{{ str_replace('_', ' ', $m->publish_status) }}</span></td>
                    @if ($admin)<td>@if ($live)<form method="post" action="{{ route('staff.plans.mapping.end', [$plan, $m]) }}" class="actions">@csrf<input type="text" name="reason" placeholder="Why" required minlength="5" style="width:140px;min-height:34px"><button class="btn ghost" style="min-height:34px;padding:0 10px">End</button></form>@endif</td>@endif
                </tr>
            @empty
                <tr><td colspan="10" class="muted">No carrier yet. At least one carrier is needed before the plan can be sold.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    @if ($admin)
        <div class="card">
            <h2>Add a carrier</h2>
            <form method="post" action="{{ route('staff.plans.mapping', $plan) }}" class="stack" style="max-width:none">
                @csrf
                <div class="grid" style="margin:0">
                    <div><label>Carrier plan</label><select name="carrier_plan_id" required>@foreach ($carrierPlans as $cp)<option value="{{ $cp->id }}">{{ $cp->carrier->name }} · {{ $cp->code }} · {{ $cp->name }} ({{ $cp->status }})</option>@endforeach</select>
                        @if ($carrierPlans->isEmpty())<div class="hint">No carrier plans yet: add them under Carriers → Plans.</div>@endif
                        @error('carrier_plan_id')<div class="err">{{ $message }}</div>@enderror</div>
                    <div><label>Billing code</label><input type="text" name="billing_code" maxlength="40"></div>
                    <div><label>Features (codes, comma separated)</label><input type="text" name="features" placeholder="e.g. WFC"></div>
                    <div><label>Published at the carrier</label><select name="publish_status">@foreach (\App\Models\PlanCarrierMapping::PUBLISH as $s)<option value="{{ $s }}">{{ str_replace('_', ' ', $s) }}</option>@endforeach</select></div>
                </div>
                <div class="actions">
                    <label style="font-weight:400"><input type="checkbox" name="esim_route" value="1"> eSIM orders of this plan go to this carrier</label>
                    <input type="text" name="notes" placeholder="Notes" style="flex:1;min-width:160px">
                    <input type="text" name="reason" placeholder="Why" required minlength="5" style="flex:1;min-width:160px">
                    <button class="btn ghost" type="submit">Add carrier</button>
                </div>
                <div class="hint">A new mapping for the same carrier replaces the current one from now.</div>
            </form>
        </div>
    @endif

    <h2>Price</h2>
    <div class="table-wrap" style="margin-bottom:12px">
        <table>
            <thead><tr><th>From</th><th>Until</th><th>Price</th><th>Activation</th><th>SIM</th><th>1st line</th><th>Extra lines</th><th>Existing lines</th><th>By / why</th></tr></thead>
            <tbody>
            @forelse ($plan->prices as $p)
                <tr><td>{{ $p->effective_from->format('M j, Y H:i') }}</td><td>{{ $p->effective_to?->format('M j, Y H:i') ?? '–' }}</td>
                    <td><b>{{ $money($p->price_cents) }}</b></td><td>{{ $money($p->activation_fee_cents) }}</td><td>{{ $money($p->sim_fee_cents) }}</td>
                    <td>{{ $money($p->first_line_cents) }}</td><td>{{ $money($p->extra_line_cents) }}</td>
                    <td>{{ $p->existing_lines === 'immediate' ? 'at once' : 'at next renewal' }}</td><td class="small">{{ \Illuminate\Support\Str::limit($p->set_by, 25) }} · {{ $p->reason }}</td></tr>
            @empty
                <tr><td colspan="9" class="muted">No price yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    @if ($admin)
        <div class="card">
            <h2>Set a new price</h2>
            <p class="small muted" style="margin-top:0">A price that has started is never edited: the current one ends and the new one starts (now, or from a date).</p>
            <form method="post" action="{{ route('staff.plans.price', $plan) }}" class="stack" style="max-width:none">
                @csrf
                <div class="grid" style="margin:0">
                    <div><label>Plan price ($)</label><input type="text" inputmode="decimal" name="price" required></div>
                    <div><label>Activation fee ($)</label><input type="text" inputmode="decimal" name="activation_fee"></div>
                    <div><label>SIM / kit fee ($)</label><input type="text" inputmode="decimal" name="sim_fee"></div>
                    <div><label>First line ($)</label><input type="text" inputmode="decimal" name="first_line" placeholder="= plan price"></div>
                    <div><label>Each extra line ($)</label><input type="text" inputmode="decimal" name="extra_line" placeholder="= first line"></div>
                    <div><label>From</label><input type="datetime-local" name="effective_from"><div class="hint">Empty = now.</div>@error('effective_from')<div class="err">{{ $message }}</div>@enderror</div>
                    <div><label>Existing lines</label><select name="existing_lines"><option value="next_renewal">At their next renewal</option><option value="immediate">At once</option></select></div>
                </div>
                <div class="actions"><input type="text" name="reason" placeholder="Why" required minlength="5" style="flex:1;min-width:200px"><button class="btn ghost" type="submit">Set price</button></div>
            </form>
        </div>
    @endif

    <div class="row2">
        <div class="card">
            <h2>State prices</h2>
            @php($states = $plan->statePrices->filter(fn ($s) => $s->effective_to === null || $s->effective_to->isFuture()))
            @forelse ($states as $s)
                <div class="small">{{ $s->state }}: <b>{{ $money($s->price_cents) }}</b> from {{ $s->effective_from->format('M j, Y') }}{{ $s->effective_to ? ' until '.$s->effective_to->format('M j, Y') : '' }}</div>
            @empty
                <p class="muted small" style="margin-top:0">Same price in every state.</p>
            @endforelse
            @if ($admin)
                <form method="post" action="{{ route('staff.plans.state-price', $plan) }}" class="stack" style="margin-top:12px">
                    @csrf
                    <div class="actions"><input type="text" name="state" placeholder="State (e.g. NY)" maxlength="2" required style="width:120px"><input type="text" inputmode="decimal" name="price" placeholder="Price $" style="width:110px"><input type="text" inputmode="decimal" name="activation_fee" placeholder="Activation $" style="width:120px"><input type="text" inputmode="decimal" name="sim_fee" placeholder="SIM $" style="width:100px"></div>
                    @error('state')<div class="err">{{ $message }}</div>@enderror
                    <div class="actions"><input type="text" name="reason" placeholder="Why" required minlength="5" style="flex:1"><button class="btn ghost" type="submit">Set</button><button class="btn ghost" type="submit" name="end" value="1">End for this state</button></div>
                </form>
            @endif
        </div>
        <div class="card">
            <h2>Multi-line discounts</h2>
            <p class="muted small" style="margin-top:0">Per line, once the account has this many lines or more.</p>
            @if ($admin)
                <form method="post" action="{{ route('staff.plans.discounts', $plan) }}" class="stack">
                    @csrf
                    @php($d = $plan->lineDiscounts->pluck('discount_cents', 'line_count'))
                    <div class="actions">@foreach ([2, 3, 4, 5] as $n)<label style="font-weight:400">{{ $n }}{{ $n === 5 ? '+' : '' }} lines<input type="text" inputmode="decimal" name="discount[{{ $n }}]" value="{{ isset($d[$n]) ? number_format($d[$n] / 100, 2) : '' }}" placeholder="$ off" style="width:90px"></label>@endforeach</div>
                    <div class="actions"><input type="text" name="reason" placeholder="Why" required minlength="5" style="flex:1"><button class="btn ghost" type="submit">Save</button></div>
                </form>
            @else
                @forelse ($plan->lineDiscounts as $d)<div class="small">{{ $d->line_count }}+ lines: {{ $money($d->discount_cents) }} off per line</div>@empty<p class="small muted">None.</p>@endforelse
            @endif
        </div>
    </div>

    @if ($admin)
        <div class="row2">
            <div class="card">
                <h2>Status</h2>
                <form method="post" action="{{ route('staff.plans.status', $plan) }}" class="actions">
                    @csrf
                    <select name="status" style="width:auto">@foreach (\App\Models\Plan::STATUSES as $s)<option value="{{ $s }}" @selected($plan->status === $s)>{{ $s }}</option>@endforeach</select>
                    <input type="text" name="reason" placeholder="Why" required minlength="5" style="flex:1;min-width:140px">
                    <button class="btn ghost" type="submit">Change</button>
                </form>
                @error('status')<div class="err">{{ $message }}</div>@enderror
                <p class="hint">Active: sold. Hidden: not sold, still renews. Retired: not sold; move its customers.</p>
            </div>
            <div class="card">
                <h2>Copy this plan</h2>
                <form method="post" action="{{ route('staff.plans.clone', $plan) }}" class="actions">
                    @csrf
                    <input type="text" name="new_code" placeholder="New code" required style="width:150px">
                    <input type="text" name="reason" placeholder="Why" required minlength="5" style="flex:1;min-width:140px">
                    <button class="btn ghost" type="submit">Copy</button>
                </form>
                @error('new_code')<div class="err">{{ $message }}</div>@enderror
            </div>
        </div>
    @endif

    <h2>History</h2>
    <div class="table-wrap">
        <table>
            <thead><tr><th>When (UTC)</th><th>What</th><th>Changes</th><th>By</th><th>Why</th></tr></thead>
            <tbody>
            @foreach ($plan->changes()->limit(100)->get() as $c)
                <tr><td>{{ $c->created_at }}</td><td>{{ str_replace('_', ' ', $c->what) }}</td>
                    <td class="small wrap">@foreach ($c->changes ?? [] as $field => [$old, $new]){{ str_replace('_', ' ', $field) }}: {{ is_array($old) ? json_encode($old) : var_export($old, true) }} → <b>{{ is_array($new) ? json_encode($new) : var_export($new, true) }}</b>@if (! $loop->last); @endif @endforeach</td>
                    <td class="small">{{ \Illuminate\Support\Str::limit($c->by, 25) }}</td><td class="small">{{ $c->reason }}</td></tr>
            @endforeach
            </tbody>
        </table>
    </div>
@endsection
