@extends('layouts.staff')
@section('title', 'Tax rules')
@section('content')
    @php($admin = auth()->user()->hasRole('admin'))
    <x-head title="Tax rules" lead="Fallback rules, used only when the tax service cannot answer. Each rule is entered once and used by every plan it covers.">
        <x-slot:tabs>@include('staff.plans._tabs')</x-slot:tabs>
    </x-head>

    <x-section flush>
        @if ($rules->isEmpty())
            <p class="empty">No tax rules yet.</p>
        @else
            <div class="table-scroll"><table>
                <thead><tr><th>Name</th><th class="num">Rate / amount</th><th>Level</th><th>Where</th><th>Charged on</th><th>From</th><th>Status</th>@if ($admin)<th></th>@endif</tr></thead>
                <tbody>
                @foreach ($rules as $r)
                    <tr>
                        <td><b>{{ $r->name }}</b></td>
                        <td class="num">{{ $r->rate_ppm !== null ? rtrim(rtrim(number_format($r->rate_ppm / 10000, 4), '0'), '.').' %' : Fmt::money($r->amount_cents) }}</td>
                        <td>{{ ucfirst($r->level) }}</td><td>{{ $r->states ? implode(', ', $r->states) : 'All states' }}</td>
                        <td>{{ \App\Models\TaxRule::CHARGED_ON[$r->charged_on] }}</td><td>{{ Fmt::date($r->effective_from) }}</td>
                        <td><x-status :value="$r->active ? 'on' : 'off'" /></td>
                        @if ($admin)<td><form method="post" action="{{ route('staff.tax-rules.toggle', $r) }}" class="inline-form">@csrf<input class="sm" type="text" name="reason" placeholder="Reason" required minlength="5"><button class="btn ghost sm">{{ $r->active ? 'Switch off' : 'Switch on' }}</button></form></td>@endif
                    </tr>
                @endforeach
                </tbody>
            </table></div>
        @endif
    </x-section>

    @if ($admin)
        <x-section title="Add a tax rule">
            @if ($errors->any())<div class="msg bad" data-flash>{{ $errors->first() }}</div>@endif
            <form method="post" action="{{ route('staff.tax-rules.create') }}">
                @csrf
                <div class="form-grid">
                    <div class="field"><label>Name</label><input type="text" name="name" required maxlength="100" placeholder="e.g. NY 911 surcharge"></div>
                    <div class="field"><label>Level</label><select name="level">@foreach (\App\Models\TaxRule::LEVELS as $l)<option value="{{ $l }}">{{ ucfirst($l) }}</option>@endforeach</select></div>
                    <div class="field"><label>States</label><input type="text" name="states" placeholder="e.g. NY, NJ"><div class="hint">Empty: all states.</div></div>
                    <div class="field"><label>Kind</label><select name="kind"><option value="rate">Rate (%)</option><option value="amount">Fixed amount ($)</option></select></div>
                    <div class="field"><label>Value</label><input type="text" inputmode="decimal" name="value" required placeholder="6.625 or 0.90"></div>
                    <div class="field"><label>Charged on</label><select name="charged_on">@foreach (\App\Models\TaxRule::CHARGED_ON as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select></div>
                </div>
                <div class="form-foot"><x-reason /><button class="btn" type="submit">Add rule</button></div>
            </form>
        </x-section>
    @endif
@endsection
