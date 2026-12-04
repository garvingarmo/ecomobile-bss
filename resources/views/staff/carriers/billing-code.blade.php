@extends('layouts.staff')
@section('title', $code->code.' · '.$carrier->name)
@section('content')
    @php($admin = auth()->user()->hasRole('admin'))
    <x-head :title="$code->code" :status="$code->status" :back="route('staff.carriers.billing-codes', $carrier)" :back-label="$carrier->name.' billing codes'">
        <x-slot:meta><span>Name <b>{{ $code->name }}</b></span><span>Per month <b>{{ Fmt::money($code->costOn()) }}</b></span><span>Plans on it <b>{{ $code->plans->pluck('code')->implode(', ') ?: 'none' }}</b></span></x-slot:meta>
    </x-head>
    @if ($errors->any())<div class="msg bad">{{ $errors->first() }}</div>@endif

    <x-section title="Rules" :lead="'As '.$carrier->name.' states them.'">
        <p style="margin:0;white-space:pre-line">{{ $code->rules ?: 'No rules entered.' }}</p>
    </x-section>

    <x-section title="Rate history" lead="A new rate ends the current one the day before it starts." flush>
        @if ($code->costs->isEmpty())
            <p class="empty">No rate yet.</p>
        @else
            <div class="table-scroll"><table>
                <thead><tr><th>From</th><th>To</th><th class="num">Per month</th><th>Set by</th><th>Note</th></tr></thead>
                <tbody>
                @foreach ($code->costs as $k)
                    <tr><td>{{ Fmt::date($k->effective_from) }}</td><td>{{ $k->effective_to ? Fmt::date($k->effective_to) : 'Now' }}</td><td class="num">{{ Fmt::money($k->monthly_cents) }}</td><td>{{ $k->set_by }}</td><td class="wrap">{{ $k->note }}</td></tr>
                @endforeach
                </tbody>
            </table></div>
        @endif
        @if ($admin)
            <form method="post" action="{{ route('staff.carriers.billing-codes.cost', [$carrier, $code]) }}" style="padding:16px 18px 18px;border-top:1px solid var(--line)">
                @csrf
                <div class="form-grid">
                    <div class="field"><label>Per month ($)</label><input type="text" name="monthly" inputmode="decimal" required></div>
                    <div class="field"><label>From</label><input type="date" name="effective_from" value="{{ now()->toDateString() }}" required></div>
                    <div class="field"><label>Note</label><input type="text" name="note" placeholder="e.g. new rate sheet"></div>
                </div>
                <div class="form-foot"><button class="btn" type="submit">Set rate</button></div>
            </form>
        @endif
    </x-section>

    @if ($admin)
        <x-section title="Edit" lead="A code that a plan uses cannot be retired: give those plans another code first.">
            <form method="post" action="{{ route('staff.carriers.billing-codes.update', [$carrier, $code]) }}">
                @csrf
                <div class="form-grid">
                    <div class="field"><label>Code</label><input type="text" name="code" value="{{ old('code', $code->code) }}" maxlength="40"></div>
                    <div class="field"><label>Name</label><input type="text" name="name" value="{{ old('name', $code->name) }}" maxlength="100"></div>
                    <div class="field"><label>Status</label><select name="status">@foreach (\App\Models\CarrierBillingCode::STATUSES as $s)<option value="{{ $s }}" @selected($code->status === $s)>{{ ucfirst($s) }}</option>@endforeach</select></div>
                    <div class="field wide"><label>Rules</label><textarea name="rules" rows="4">{{ old('rules', $code->rules) }}</textarea></div>
                </div>
                <div class="form-foot"><button class="btn" type="submit">Save</button></div>
            </form>
        </x-section>
    @endif
@endsection
