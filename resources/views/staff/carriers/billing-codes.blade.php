@extends('layouts.staff')
@section('title', $carrier->name.' billing codes')
@section('content')
    @php($admin = auth()->user()->hasRole('admin'))
    <x-head :title="$carrier->name" :status="$carrier->status" :back="route('staff.carriers')" back-label="Carriers">
        <x-slot:tabs>@include('staff.carriers._tabs')</x-slot:tabs>
    </x-head>
    @if ($errors->any())<div class="msg bad">{{ $errors->first() }}</div>@endif

    <x-section title="Billing codes" :lead="'The wholesale rate is tied to each line through its billing code. Each '.$carrier->name.' plan names the code its new lines are activated on. Open a code for its rules and rate history.'" flush>
        @if ($codes->isEmpty())
            <p class="empty">No billing codes yet.</p>
        @else
            <div class="table-scroll"><table>
                <thead><tr><th>Code</th><th>Name</th><th class="num">Per month</th><th>Status</th><th>Plans on it</th><th>Rules</th></tr></thead>
                <tbody>
                @foreach ($codes as $c)
                    <tr>
                        <td class="code"><a href="{{ route('staff.carriers.billing-codes.show', [$carrier, $c]) }}">{{ $c->code }}</a></td>
                        <td>{{ $c->name }}</td>
                        <td class="num">{{ Fmt::money($c->costOn()) }}</td>
                        <td><x-status :value="$c->status" /></td>
                        <td class="code">{{ $c->plans->pluck('code')->implode(', ') ?: '–' }}</td>
                        <td class="wrap">{{ \Illuminate\Support\Str::limit($c->rules ?? '–', 110) }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
        @endif
    </x-section>

    @if ($admin)
        <x-section title="Add a billing code">
            <form method="post" action="{{ route('staff.carriers.billing-codes.create', $carrier) }}">
                @csrf
                <div class="form-grid">
                    <div class="field"><label>Code</label><input type="text" name="code" maxlength="40" required></div>
                    <div class="field"><label>Name</label><input type="text" name="name" maxlength="100" required></div>
                    <div class="field"><label>Per month ($)</label><input type="text" name="monthly" inputmode="decimal" required></div>
                    <div class="field"><label>Status</label><select name="status"><option value="live">Live</option><option value="retired">Retired</option></select></div>
                    <div class="field wide"><label>Rules</label><textarea name="rules" rows="2"></textarea></div>
                </div>
                <div class="form-foot"><button class="btn" type="submit">Add code</button></div>
            </form>
        </x-section>
    @endif
@endsection
