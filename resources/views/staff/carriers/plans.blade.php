@extends('layouts.staff')
@section('title', $carrier->name.' plans')
@section('content')
    @php($admin = auth()->user()->hasRole('admin'))
    @php($perLine = \App\Carriers\PlanFormats\PlanFormats::for($carrier)?->costPerLine() ?? false)
    <x-head :title="$carrier->name" :status="$carrier->status" :back="route('staff.carriers')" back-label="Carriers">
        <x-slot:tabs>@include('staff.carriers._tabs')</x-slot:tabs>
    </x-head>

    <x-section title="Plans" :lead="$carrier->name.'\'s own plans'.($perLine ? ', with the billing code each new line is activated on' : ' and wholesale costs').'. New plans start unconfirmed.'" flush>
        <x-slot:actions>@if ($admin)<a class="btn" href="{{ route('staff.carriers.plans.new', $carrier) }}">Add a plan</a>@endif</x-slot:actions>
        @if ($plans->isEmpty())
            <p class="empty">No plans yet.</p>
        @else
            <div class="table-scroll"><table>
                <thead><tr><th>Code</th><th>Name</th><th>Status</th><th>Allowance</th><th class="num">Days</th><th>eSIM</th><th>{{ $perLine ? 'Billing code' : 'Cost / month' }}</th></tr></thead>
                <tbody>
                @foreach ($plans as $p)
                    @php($cost = $p->costOn())
                    <tr>
                        <td class="code"><a href="{{ route('staff.carriers.plans.edit', [$carrier, $p]) }}">{{ $p->code }}</a></td>
                        <td>{{ $p->name }}</td>
                        <td><x-status :value="$p->status" /></td>
                        <td class="wrap">{{ Fmt::allowance($p) }}</td>
                        <td class="num">{{ $p->validity_days ?? '–' }}</td>
                        <td>{{ $p->esim_allowed ? 'Yes' : 'No' }}</td>
                        <td>@if ($perLine)@if ($p->billingCode)<a class="code" href="{{ route('staff.carriers.billing-codes.show', [$carrier, $p->billingCode]) }}">{{ $p->billingCode->code }}</a><span class="sub">{{ Fmt::money($p->billingCode->costOn()) }} a month</span>@else – @endif
                            @else{{ Fmt::money($cost) }}@endif</td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
        @endif
    </x-section>

    <x-section title="Features (SOC codes)" flush>
        @if ($features->isEmpty())
            <p class="empty">No features yet.</p>
        @else
            <div class="table-scroll"><table>
                <thead><tr><th>Code</th><th>Name</th><th>Kind</th><th>At activation</th><th>Needs</th><th>Rule</th><th class="num">Cost</th><th>Status</th></tr></thead>
                <tbody>
                @foreach ($features as $f)
                    <tr><td class="code">{{ $f->code }}</td><td>{{ $f->name }}</td><td>{{ ucfirst(Fmt::label($f->kind)) }}</td><td>{{ $f->default_on ? 'On' : 'Off' }}</td>
                        <td>{{ $f->needs ? 'E911 address' : '–' }}</td><td class="wrap">{{ $f->order_rule ?: '–' }}</td>
                        <td class="num">{{ Fmt::money($f->monthly_cents) }}</td><td><x-status :value="$f->status" /></td></tr>
                @endforeach
                </tbody>
            </table></div>
        @endif
    </x-section>

    @if ($admin)
        <x-section title="Add or update a feature" lead="An existing code is updated.">
            @if ($errors->any())<div class="msg bad">{{ $errors->first() }}</div>@endif
            <form method="post" action="{{ route('staff.carriers.features.create', $carrier) }}">
                @csrf
                <div class="form-grid">
                    <div class="field"><label>Code</label><input type="text" name="code" required maxlength="60"></div>
                    <div class="field"><label>Name</label><input type="text" name="name" required maxlength="150"></div>
                    <div class="field"><label>Kind</label><select name="kind">@foreach (\App\Models\CarrierFeature::KINDS as $k)<option value="{{ $k }}">{{ ucfirst(Fmt::label($k)) }}</option>@endforeach</select></div>
                    <div class="field"><label>Cost a month ($)</label><input type="text" name="monthly" inputmode="decimal"></div>
                    <div class="field wide"><label>Rule</label><input type="text" name="order_rule" maxlength="255" placeholder="e.g. to change the address: off, then on"></div>
                    <div class="field wide checks"><label><input type="checkbox" name="default_on" value="1"> On at activation</label><label><input type="checkbox" name="needs_e911" value="1"> Needs an E911 address</label></div>
                </div>
                <input type="hidden" name="status" value="live">
                <div class="form-foot"><button class="btn" type="submit">Save feature</button></div>
            </form>
        </x-section>
    @endif
@endsection
