@extends('layouts.staff')
@section('title', $plan->name)
@section('content')
    @php
        $admin = auth()->user()->hasRole('admin');
        $S = \App\Support\Settings::class;
        $taxShown = $plan->taxDisplay() === 'included' ? 'tax included' : 'plus tax';
        $cycle = $plan->cycle_type === 'month' ? 'calendar month' : $plan->cycle_days.' days';
        $names = fn ($list, $map) => implode(', ', array_map(fn ($k) => $map[$k] ?? $k, $list ?? []));
    @endphp
    <x-head :title="$plan->name" :status="$plan->status" :back="route('staff.plans')" back-label="Plans">
        <x-slot:meta>
            <span>Code <b>{{ $plan->code }}</b></span>
            <span>Internal name <b>{{ $plan->internal_name }}</b></span>
            <span>Telgoo5 code <b class="code">{{ $plan->t5_plan_code ?: 'none' }}</b></span>
            <span>Group <b>{{ \App\Models\Plan::GROUPS[$plan->group] }}</b></span>
            <span>Account <b>{{ \App\Models\Plan::ACCOUNT_TYPES[$plan->account_type] }}</b></span>
        </x-slot:meta>
        <x-slot:actions>@if ($admin)<a class="btn ghost" href="{{ route('staff.plans.edit', $plan) }}">Edit details</a>@endif</x-slot:actions>
    </x-head>

    @if ($problems && $plan->status !== 'retired')
        <div class="msg bad"><b>Not ready to sell:</b> {{ implode(' ', $problems) }}</div>
    @endif
    @if ($warnings)
        <div class="msg warn"><b>Check against the carrier:</b><ul class="msg-list">@foreach ($warnings as $w)<li>{{ $w }}</li>@endforeach</ul></div>
    @endif

    <div class="stats">
        <div class="stat"><div class="n">{{ $price ? Fmt::money($price['price']) : '–' }}</div><div class="l">per {{ $cycle }} · {{ $taxShown }}</div></div>
        <div class="stat"><div class="n text">{{ Fmt::allowance($plan) }}</div><div class="l">allowance</div></div>
        <div class="stat"><div class="n text">{{ $price ? Fmt::money($price['activation_fee']) : '–' }} activation · {{ $price ? Fmt::money($price['sim_fee']) : '–' }} SIM</div><div class="l">one-time fees</div></div>
        <div class="stat"><div class="n text">{{ $wholesale !== null ? Fmt::money($wholesale).' wholesale' : 'No wholesale cost' }}</div><div class="l">{{ $margin !== null ? Fmt::money($margin).' a month before tax and fees' : 'a month, per line' }}</div></div>
    </div>

    <x-section title="How dealers and customers see it" lead="The plan as the dealer portal and My Account show it. No carrier or internal name is ever shown.">
        <div class="preview-wrap">
            @include('staff.plans._preview')
            <div class="preview-notes">
                <x-facts :items="[
                    'Shown in' => $names($plan->channels, \App\Models\Plan::CHANNELS) ?: 'Nowhere yet',
                    'Listed' => (\App\Models\Plan::GROUPS[$plan->group] ?? $plan->group).' plans, position '.$plan->display_order,
                    'Sold now' => $plan->status === 'active' && ! $problems ? 'Yes' : 'No ('.$plan->status.($problems ? ', not ready' : '').')',
                ]" />
            </div>
        </div>
    </x-section>

    <x-section title="Plan details">
        <x-facts cols="2" :items="[
            'Networks' => $names($plan->networks, \App\Models\Plan::NETWORKS),
            'Telgoo5 plan code' => $plan->t5_plan_code ?: 'None: cannot be activated or renewed through Telgoo5',
            'Activate through' => $plan->kind === 'plan' ? (\App\Models\Plan::ACTIVATE_VIA[$plan->activatesVia()] ?? null) : null,
            'States' => $plan->states === null ? 'All states' : implode(', ', $plan->states),
            'Sold in' => $names($plan->channels, \App\Models\Plan::CHANNELS) ?: 'nowhere yet',
            'SIM' => $plan->byod_only ? 'Bring your own device only' : collect(['eSIM' => $plan->esim_allowed, 'Physical SIM' => $plan->physical_allowed])->filter()->keys()->implode(', '),
            'Activation wizard' => $plan->in_activation_wizard ? 'Shown' : 'Not shown',
            'Who may sell' => $plan->seller_roles ? implode(', ', $plan->seller_roles) : 'Every role',
            'Talk' => $plan->unlimited_talk ? 'Unlimited' : Fmt::number($plan->talk_minutes).' minutes',
            'Text' => $plan->unlimited_text ? 'Unlimited' : Fmt::number($plan->texts).' texts',
            'High-speed data' => $plan->unlimited_data ? 'Unlimited' : Fmt::data($plan->high_speed_mb ?? $plan->data_mb),
            'After high speed' => $plan->after_high_speed ? $plan->after_high_speed.', up to '.Fmt::data($plan->data_mb) : '–',
            'Hotspot' => $plan->hotspot_mb !== null ? Fmt::data($plan->hotspot_mb) : 'Not limited',
            'International / roaming' => collect(['International' => $plan->international, 'Roaming' => $plan->roaming])->filter()->keys()->implode(', ') ?: 'No',
            'Auto-renew / AutoPay' => ($plan->auto_renew_allowed ? 'Auto-renew allowed' : 'No auto-renew').' · '.($plan->autopay_allowed ? 'AutoPay allowed' : 'No AutoPay'),
            'Discounts' => 'AutoPay '.Fmt::money($plan->autopay_discount_card_cents).' card, '.Fmt::money($plan->autopay_discount_bank_cents).' bank · up to '.$plan->advance_months_max.' '.($plan->advance_months_max === 1 ? 'month' : 'months').' ahead'.($plan->advance_discount_pct ? ', '.$plan->advance_discount_pct.' % off' : ''),
            'Tax' => ($plan->tax_mode ? ucfirst($plan->tax_mode) : 'Company setting').' · regulatory fee '.($plan->regulatory_fee ? 'yes' : 'no').($plan->tax_product_code ? ' · tax code '.$plan->tax_product_code : ''),
            'Lines per account' => $plan->max_lines,
            'Customer notifications' => $plan->notifications ? 'On' : 'Off',
            'Fallback plan' => $plan->fallback?->name ?? 'None',
        ]" />
    </x-section>

    @php
        $life = $plan->lifecycle();
    @endphp
    <x-section :title="$plan->service_type === 'postpaid' ? 'When the bill is not paid' : 'When it is not renewed'" :lead="collect($life)->contains('own', true) ? 'This plan has its own values (marked), the rest are the company defaults.' : 'Company defaults for '.$plan->service_type.' plans (Settings → Plans and lifecycle). This plan can set its own under Edit details → More settings.'">
        @include('staff.plans._timeline', ['life' => $life, 'showOwn' => true])
    </x-section>

    <x-section title="Carriers" lead="The carrier plan each order of this plan goes to. A new carrier plan for the same carrier replaces the current one." flush>
        @if ($mappings->isEmpty())
            <p class="empty">No carrier yet. At least one carrier is needed before the plan can be sold.</p>
        @else
            <div class="table-scroll"><table>
                <thead><tr><th>Carrier</th><th>Carrier plan</th><th>Billing code</th><th>Features</th><th>eSIM route</th><th>From</th><th>Until</th><th>At the carrier</th>@if ($admin)<th></th>@endif</tr></thead>
                <tbody>
                @foreach ($mappings as $m)
                    @php
                        $live = $m->effective_from->isPast() && ($m->effective_to === null || $m->effective_to->isFuture());
                    @endphp
                    @php
                        $bc = $m->carrierPlan->billingCode;
                    @endphp
                    <tr @if (! $live) style="opacity:.55" @endif>
                        <td>{{ $m->carrier->name }}</td>
                        <td><span class="code">{{ $m->carrierPlan->code }}</span><span class="sub">{{ $m->carrierPlan->name }}</span></td>
                        <td>@if ($bc)<span class="code">{{ $bc->code }}</span><span class="sub">{{ Fmt::money($bc->costOn()) }} a month</span>@else{{ $m->billing_code ?: '–' }}@endif</td>
                        <td>{{ implode(', ', $m->features ?? []) ?: '–' }}</td>
                        <td>{{ $m->esim_route ? 'Yes' : '–' }}</td>
                        <td>{{ Fmt::date($m->effective_from) }}</td><td>{{ Fmt::date($m->effective_to) }}</td>
                        <td><x-status :value="$m->publish_status" /></td>
                        @if ($admin)<td>@if ($live)<form method="post" action="{{ route('staff.plans.mapping.end', [$plan, $m]) }}" class="inline-form">@csrf<input class="sm" type="text" name="reason" placeholder="Reason" required minlength="5"><button class="btn ghost sm">End</button></form>@endif</td>@endif
                    </tr>
                @endforeach
                </tbody>
            </table></div>
        @endif
    </x-section>

    @if ($admin)
        <x-section title="Add a carrier">
            <form method="post" action="{{ route('staff.plans.mapping', $plan) }}">
                @csrf
                <div class="form-grid">
                    <div class="field wide"><label>Carrier plan</label><select name="carrier_plan_id" required>@foreach ($carrierPlans as $cp)<option value="{{ $cp->id }}">{{ $cp->carrier->name }} · {{ $cp->code }} · {{ $cp->name }}{{ $cp->billingCode ? ' · '.$cp->billingCode->code : '' }} ({{ $cp->status }})</option>@endforeach</select>
                        @if ($carrierPlans->isEmpty())<div class="hint">No carrier plans yet: add them under Carriers.</div>@endif
                        @error('carrier_plan_id')<div class="err">{{ $message }}</div>@enderror</div>
                    <div class="field"><label>Features (codes, comma separated)</label><input type="text" name="features" placeholder="e.g. WFC"></div>
                    <div class="field"><label>At the carrier</label><select name="publish_status">@foreach (\App\Models\PlanCarrierMapping::PUBLISH as $s)<option value="{{ $s }}">{{ Fmt::label($s) }}</option>@endforeach</select></div>
                    <div class="field"><label>Notes</label><input type="text" name="notes"></div>
                    <div class="field wide checks"><label><input type="checkbox" name="esim_route" value="1"> eSIM orders of this plan go to this carrier</label></div>
                </div>
                <div class="form-foot"><x-reason /><button class="btn" type="submit">Add carrier</button></div>
            </form>
        </x-section>
    @endif

    <x-section title="Price" lead="A price that has started is never edited: the current one ends and the new one starts." flush>
        @if ($plan->prices->isEmpty())
            <p class="empty">No price yet.</p>
        @else
            <div class="table-scroll"><table>
                <thead><tr><th>From</th><th>Until</th><th class="num">Price</th><th class="num">Activation</th><th class="num">SIM</th><th class="num">First line</th><th class="num">Extra lines</th><th>Existing lines</th><th>By</th><th>Reason</th></tr></thead>
                <tbody>
                @foreach ($plan->prices as $p)
                    <tr><td>{{ Fmt::dateTime($p->effective_from) }}</td><td>{{ Fmt::dateTime($p->effective_to) }}</td>
                        <td class="num"><b>{{ Fmt::money($p->price_cents) }}</b></td><td class="num">{{ Fmt::money($p->activation_fee_cents) }}</td><td class="num">{{ Fmt::money($p->sim_fee_cents) }}</td>
                        <td class="num">{{ Fmt::money($p->first_line_cents) }}</td><td class="num">{{ Fmt::money($p->extra_line_cents) }}</td>
                        <td>{{ $p->existing_lines === 'immediate' ? 'At once' : 'At next renewal' }}</td><td>{{ \Illuminate\Support\Str::limit($p->set_by, 28) }}</td><td class="wrap">{{ $p->reason }}</td></tr>
                @endforeach
                </tbody>
            </table></div>
        @endif
    </x-section>

    @if ($admin)
        <x-section title="Set a new price">
            <form method="post" action="{{ route('staff.plans.price', $plan) }}">
                @csrf
                <div class="form-grid">
                    <div class="field"><label>Plan price ($)</label><input type="text" inputmode="decimal" name="price" required></div>
                    <div class="field"><label>Activation fee ($)</label><input type="text" inputmode="decimal" name="activation_fee"></div>
                    <div class="field"><label>SIM / kit fee ($)</label><input type="text" inputmode="decimal" name="sim_fee"></div>
                    <div class="field"><label>First line ($)</label><input type="text" inputmode="decimal" name="first_line" placeholder="Same as plan price"></div>
                    <div class="field"><label>Each extra line ($)</label><input type="text" inputmode="decimal" name="extra_line" placeholder="Same as first line"></div>
                    <div class="field"><label>From</label><input type="datetime-local" name="effective_from"><div class="hint">Empty: now.</div>@error('effective_from')<div class="err">{{ $message }}</div>@enderror</div>
                    <div class="field"><label>Existing lines</label><select name="existing_lines"><option value="next_renewal">At their next renewal</option><option value="immediate">At once</option></select></div>
                </div>
                <div class="form-foot"><x-reason /><button class="btn" type="submit">Set price</button></div>
            </form>
        </x-section>
    @endif

    <div class="row2">
        <x-section title="State prices" lead="A different price in one state.">
            @php
                $states = $plan->statePrices->filter(fn ($s) => $s->effective_to === null || $s->effective_to->isFuture());
            @endphp
            @if ($states->isEmpty())
                <p class="empty">Same price in every state.</p>
            @else
                <x-facts :items="$states->mapWithKeys(fn ($s) => [$s->state => Fmt::money($s->price_cents).' from '.Fmt::date($s->effective_from).($s->effective_to ? ' until '.Fmt::date($s->effective_to) : '')])->all()" />
            @endif
            @if ($admin)
                <form method="post" action="{{ route('staff.plans.state-price', $plan) }}" style="margin-top:14px">
                    @csrf
                    <div class="form-grid">
                        <div class="field"><label>State</label><input type="text" name="state" placeholder="e.g. NY" maxlength="2" required>@error('state')<div class="err">{{ $message }}</div>@enderror</div>
                        <div class="field"><label>Price ($)</label><input type="text" inputmode="decimal" name="price"></div>
                        <div class="field"><label>Activation ($)</label><input type="text" inputmode="decimal" name="activation_fee"></div>
                        <div class="field"><label>SIM ($)</label><input type="text" inputmode="decimal" name="sim_fee"></div>
                    </div>
                    <div class="form-foot"><x-reason /><button class="btn" type="submit">Set</button><button class="btn ghost" type="submit" name="end" value="1">End for this state</button></div>
                </form>
            @endif
        </x-section>
        @if ($plan->kind === 'plan')
            <x-section title="Bundled top-ups" lead="Features bundled in this plan (e.g. unlimited international calling), given at activation and with every renewal. Lines run by Telgoo5 get them from Telgoo5's own set-up of the plan; the dealer portal and the customer sites read this list from the BSS.">
                @if ($plan->linkedAddons->isEmpty())
                    <p class="empty">None.</p>
                @else
                    <div class="table-scroll"><table>
                        <tbody>
                        @foreach ($plan->linkedAddons as $a)
                            <tr><td><a href="{{ route('staff.plans.show', $a) }}"><b>{{ $a->name }}</b></a><span class="sub code">{{ $a->code }}</span></td>
                                <td>{{ \App\Models\Plan::LINK_GIVEN[$a->pivot->given] ?? $a->pivot->given }}</td>
                                <td>@if ($admin)<form method="post" action="{{ route('staff.plans.linked.remove', [$plan, $a]) }}" class="inline-form" data-confirm="Stop bundling {{ $a->name }} in this plan?">@csrf<input type="text" name="reason" required minlength="5" placeholder="Reason" aria-label="Reason"><button class="btn ghost sm" type="submit">Remove</button></form>@endif</td></tr>
                        @endforeach
                        </tbody>
                    </table></div>
                @endif
                @if ($admin)
                    @php
                        $candidates = \App\Models\Plan::where('kind', 'addon')->whereIn('status', ['active', 'hidden'])->orderBy('display_order')->get()
                            ->filter(fn ($a) => array_intersect((array) $a->networks, (array) $plan->networks));
                    @endphp
                    @if ($candidates->isNotEmpty())
                        <form method="post" action="{{ route('staff.plans.linked', $plan) }}" style="margin-top:12px">
                            @csrf
                            <div class="form-grid">
                                <div class="field"><label>Top-up</label><select name="addon">@foreach ($candidates as $a)<option value="{{ $a->code }}">{{ $a->name }} ({{ $a->code }})</option>@endforeach</select></div>
                                <div class="field"><label>Given</label><select name="given">@foreach (\App\Models\Plan::LINK_GIVEN as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select></div>
                            </div>
                            <div class="form-foot"><x-reason /><button class="btn" type="submit">Bundle in this plan</button></div>
                        </form>
                    @endif
                @endif
            </x-section>
        @endif
        <x-section title="Multi-line discounts" lead="Per line, once the account has this many lines or more.">
            @if ($admin)
                <form method="post" action="{{ route('staff.plans.discounts', $plan) }}">
                    @csrf
                    @php
                        $d = $plan->lineDiscounts->pluck('discount_cents', 'line_count');
                    @endphp
                    <div class="form-grid" style="grid-template-columns:repeat(4, minmax(0, 1fr))">@foreach ([2, 3, 4, 5] as $n)<div class="field"><label>{{ $n }}{{ $n === 5 ? '+' : '' }} lines ($ off)</label><input type="text" inputmode="decimal" name="discount[{{ $n }}]" value="{{ isset($d[$n]) ? number_format($d[$n] / 100, 2) : '' }}"></div>@endforeach</div>
                    <div class="form-foot"><x-reason /><button class="btn" type="submit">Save</button></div>
                </form>
            @elseif ($plan->lineDiscounts->isEmpty())
                <p class="empty">None.</p>
            @else
                <x-facts :items="$plan->lineDiscounts->mapWithKeys(fn ($d) => [$d->line_count.'+ lines' => Fmt::money($d->discount_cents).' off per line'])->all()" />
            @endif
        </x-section>
    </div>

    @if ($admin)
        <div class="row2">
            <x-section title="Status" lead="Active: sold. Hidden: not sold, still renews. Retired: not sold; move its customers.">
                <form method="post" action="{{ route('staff.plans.status', $plan) }}">
                    @csrf
                    <div class="form-grid"><div class="field"><label>Status</label><select name="status">@foreach (\App\Models\Plan::STATUSES as $s)<option value="{{ $s }}" @selected($plan->status === $s)>{{ ucfirst($s) }}</option>@endforeach</select>@error('status')<div class="err">{{ $message }}</div>@enderror</div></div>
                    <div class="form-foot"><x-reason /><button class="btn" type="submit">Change status</button></div>
                </form>
            </x-section>
            <x-section title="Copy this plan" lead="The copy starts as a draft with the same details, price and carriers.">
                <form method="post" action="{{ route('staff.plans.clone', $plan) }}">
                    @csrf
                    <div class="form-grid"><div class="field"><label>New code</label><input type="text" name="new_code" required>@error('new_code')<div class="err">{{ $message }}</div>@enderror</div></div>
                    <div class="form-foot"><x-reason /><button class="btn" type="submit">Copy</button></div>
                </form>
            </x-section>
        </div>
    @endif

    <x-section title="History" flush>
        <div class="table-scroll"><table>
            <thead><tr><th>When (UTC)</th><th>What</th><th>Changes</th><th>By</th><th>Reason</th></tr></thead>
            <tbody>
            @foreach ($plan->changes()->limit(100)->get() as $c)
                <tr><td>{{ Fmt::dateTime($c->created_at) }}</td><td>{{ ucfirst(Fmt::label($c->what)) }}</td>
                    <td class="wrap">@foreach ($c->changes ?? [] as $field => [$old, $new]){{ Fmt::label($field) }}: {{ is_array($old) ? json_encode($old) : var_export($old, true) }} → <b>{{ is_array($new) ? json_encode($new) : var_export($new, true) }}</b>@if (! $loop->last); @endif @endforeach</td>
                    <td>{{ \Illuminate\Support\Str::limit($c->by, 28) }}</td><td class="wrap">{{ $c->reason }}</td></tr>
            @endforeach
            </tbody>
        </table></div>
    </x-section>
@endsection
