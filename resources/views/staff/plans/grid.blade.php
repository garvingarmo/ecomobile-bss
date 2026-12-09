@extends('layouts.staff')
@section('title', 'Plans grid')
@section('content')
    <x-head title="Plans grid" lead="Edit the cells, then Save. Only the cells you change are saved, plan by plan, with your reason in each plan's history. A plan someone else changed after you opened this page is skipped, not overwritten. A plan that cannot be made active (no carrier and no Telgoo5 code) keeps its status and is listed.">
        <x-slot:tabs>@include('staff.plans._tabs')</x-slot:tabs>
        <x-slot:actions><a class="btn ghost" href="{{ route(($f['kind'] ?? 'plan') === 'addon' ? 'staff.topups' : 'staff.plans') }}">Back to the list</a></x-slot:actions>
    </x-head>
    @error('grid')<div class="msg warn">{{ $message }}</div>@enderror

    <x-section>
        <form method="get" action="{{ route('staff.plans.grid') }}" class="filters">
            <select name="kind">@foreach (['all' => 'Plans and top-ups', 'plan' => 'Plans', 'addon' => 'Data top-ups'] as $k => $l)<option value="{{ $k }}" @selected($f['kind'] === $k)>{{ $l }}</option>@endforeach</select>
            <select name="status">@foreach (['all' => 'All statuses', 'active' => 'Active', 'draft' => 'Draft', 'hidden' => 'Hidden', 'retired' => 'Retired'] as $k => $l)<option value="{{ $k }}" @selected($f['status'] === $k)>{{ $l }}</option>@endforeach</select>
            <select name="network"><option value="">All networks</option>@foreach (\App\Models\Plan::NETWORKS as $k => $l)<option value="{{ $k }}" @selected(($f['network'] ?? '') === $k)>{{ $l }}</option>@endforeach</select>
            <input type="search" name="q" value="{{ $f['q'] ?? '' }}" placeholder="Code or name">
            <button class="btn ghost" type="submit">Show</button>
        </form>
    </x-section>

    @if ($plans->isEmpty())
        <x-section><p class="empty">No plans match these filters.</p></x-section>
    @else
        <form method="post" action="{{ route('staff.plans.grid', array_filter(\Illuminate\Support\Arr::only($f, ['status', 'kind', 'network', 'q']), fn ($x) => $x && $x !== 'all')) }}" data-grid autocomplete="off">
            @csrf
            <x-section flush>
                <div class="table-scroll"><table class="plan-grid">
                    <thead><tr>
                        <th>Plan</th><th>Name</th><th>Status</th><th title="Price in dollars">Price $</th><th title="Order in lists">Order</th>
                        <th title="Carrier that delivers the plan (set on the plan's page)">Carrier</th><th>Network</th><th title="Single line, family (shared) or multi-line">Type</th>
                        <th title="Minutes; tick for unlimited">Minutes</th><th title="Unlimited minutes">Unl.</th><th title="SMS; tick for unlimited">SMS</th><th title="Unlimited SMS">Unl.</th>
                        <th title="Unlimited data (the high-speed amount still applies)">Unl. data</th><th title="High-speed data in MB (1 GB = 1024)">High-speed MB</th><th title="Hotspot MB; empty = not limited, 0 = none">Hotspot MB</th>
                        @foreach (\App\Models\Plan::CHANNELS as $k => $l)<th title="Sold in: {{ $l }}">{{ ['portal' => 'Portal', 'myaccount' => 'My Acct', 'activate' => 'Self-act', 'csr' => 'Staff', 'api' => 'API', 'app' => 'App', 'ivr' => 'IVR'][$k] ?? $k }}</th>@endforeach
                        @foreach (\App\Plans\PlanGrid::SWITCHES as $k => [$short, $long])<th title="{{ $long }}">{{ $short }}</th>@endforeach
                        <th title="Telgoo5 plan code">T5 code</th><th title="Dealer portal plan ID">Portal ID</th>
                    </tr></thead>
                    <tbody>
                    @foreach ($plans as $p)
                        @php($v = $grid->values($p))
                        @php($n = 'rows['.$p->code.']')
                        <tr>
                            <td><a href="{{ route('staff.plans.show', $p) }}"><b class="code">{{ $p->code }}</b></a>@if ($p->kind === 'addon')<span class="sub">top-up</span>@endif<input type="hidden" name="{{ $n }}[_v]" value="{{ $grid->version($p) }}"></td>
                            <td><input type="text" name="{{ $n }}[name]" value="{{ $v['name'] }}" data-original="{{ $v['name'] }}" maxlength="150" style="min-width:220px" aria-label="{{ $p->code }} name"></td>
                            <td><select name="{{ $n }}[status]" data-original="{{ $v['status'] }}" aria-label="{{ $p->code }} status">@foreach (\App\Models\Plan::STATUSES as $s)<option value="{{ $s }}" @selected($v['status'] === $s)>{{ ucfirst($s) }}</option>@endforeach</select></td>
                            <td><input type="number" name="{{ $n }}[price]" value="{{ $v['price'] }}" data-original="{{ $v['price'] }}" step="0.01" min="0" style="width:90px" aria-label="{{ $p->code }} price"></td>
                            <td><input type="number" name="{{ $n }}[display_order]" value="{{ $v['display_order'] }}" data-original="{{ $v['display_order'] }}" min="0" style="width:70px" aria-label="{{ $p->code }} order"></td>
                            <td class="sub" style="white-space:nowrap">{{ \App\Plans\PlanGrid::carrier($p) }}</td>
                            <td><select name="{{ $n }}[network]" data-original="{{ $v['network'] }}" aria-label="{{ $p->code }} network">@foreach (\App\Models\Plan::NETWORKS as $k => $l)<option value="{{ $k }}" @selected($v['network'] === $k)>{{ $l }}</option>@endforeach</select></td>
                            <td><select name="{{ $n }}[account_type]" data-original="{{ $v['account_type'] }}" aria-label="{{ $p->code }} single or family">@foreach (\App\Models\Plan::ACCOUNT_TYPES as $k => $l)<option value="{{ $k }}" @selected($v['account_type'] === $k)>{{ ['single' => 'Single', 'family' => 'Family', 'multi_line' => 'Multi-line'][$k] ?? $l }}</option>@endforeach</select></td>
                            @foreach ([['talk_minutes', 'unlimited_talk', 'minutes'], ['texts', 'unlimited_text', 'SMS']] as [$amt, $unl, $what])
                                <td><input type="number" name="{{ $n }}[{{ $amt }}]" value="{{ $v[$amt] }}" data-original="{{ $v[$amt] }}" min="0" style="width:90px" aria-label="{{ $p->code }} {{ $what }}"></td>
                                <td class="center"><input type="hidden" name="{{ $n }}[{{ $unl }}]" value="0"><input type="checkbox" name="{{ $n }}[{{ $unl }}]" value="1" data-original="{{ $v[$unl] }}" @checked($v[$unl] === '1') aria-label="{{ $p->code }} unlimited {{ $what }}"></td>
                            @endforeach
                            <td class="center"><input type="hidden" name="{{ $n }}[unlimited_data]" value="0"><input type="checkbox" name="{{ $n }}[unlimited_data]" value="1" data-original="{{ $v['unlimited_data'] }}" @checked($v['unlimited_data'] === '1') aria-label="{{ $p->code }} unlimited data"></td>
                            <td><input type="number" name="{{ $n }}[high_speed_mb]" value="{{ $v['high_speed_mb'] }}" data-original="{{ $v['high_speed_mb'] }}" min="0" style="width:100px" aria-label="{{ $p->code }} data MB"></td>
                            <td><input type="number" name="{{ $n }}[hotspot_mb]" value="{{ $v['hotspot_mb'] }}" data-original="{{ $v['hotspot_mb'] }}" min="0" style="width:100px" placeholder="not limited" aria-label="{{ $p->code }} hotspot MB"></td>
                            @foreach (array_keys(\App\Models\Plan::CHANNELS) as $c)
                                <td class="center"><input type="hidden" name="{{ $n }}[ch_{{ $c }}]" value="0"><input type="checkbox" name="{{ $n }}[ch_{{ $c }}]" value="1" data-original="{{ $v['ch_'.$c] }}" @checked($v['ch_'.$c] === '1') aria-label="{{ $p->code }} sold in {{ $c }}"></td>
                            @endforeach
                            @foreach (array_keys(\App\Plans\PlanGrid::SWITCHES) as $s)
                                <td class="center"><input type="hidden" name="{{ $n }}[{{ $s }}]" value="0"><input type="checkbox" name="{{ $n }}[{{ $s }}]" value="1" data-original="{{ $v[$s] }}" @checked($v[$s] === '1') aria-label="{{ $p->code }} {{ \App\Plans\PlanGrid::SWITCHES[$s][1] }}"></td>
                            @endforeach
                            <td><input type="text" name="{{ $n }}[t5_plan_code]" value="{{ $v['t5_plan_code'] }}" data-original="{{ $v['t5_plan_code'] }}" maxlength="40" style="width:80px" aria-label="{{ $p->code }} Telgoo5 code"></td>
                            <td><input type="text" name="{{ $n }}[portal_plan_id]" value="{{ $v['portal_plan_id'] }}" data-original="{{ $v['portal_plan_id'] }}" maxlength="20" style="width:90px" aria-label="{{ $p->code }} portal plan ID"></td>
                        </tr>
                    @endforeach
                    </tbody>
                </table></div>
            </x-section>
            <div class="form-foot">
                <div class="field"><label>A new price reaches existing lines</label><select name="existing_lines"><option value="next_renewal">At their next renewal</option><option value="immediate">At once</option></select></div>
                <x-reason placeholder="e.g. add Self-activation to all T-Mobile plans" />
                <span class="sub" data-grid-count>No changes yet</span>
                <button class="btn" type="submit">Save</button>
            </div>
        </form>
    @endif
@endsection
