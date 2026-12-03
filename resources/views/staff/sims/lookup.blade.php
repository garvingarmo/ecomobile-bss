@extends('layouts.staff')
@section('title', 'SIM lookup')
@section('content')
    <h1>SIM lookup</h1>
    <p class="lead">Asks the SIM's aggregator for its status. Changes nothing.</p>
    <div class="card">
        <form method="post" action="{{ route('staff.sims.lookup.post') }}" class="stack">
            @csrf
            <div class="row2">
                <div>
                    <label for="iccid">ICCID</label>
                    <input id="iccid" type="text" name="iccid" value="{{ $iccid ?? old('iccid') }}" inputmode="numeric" required autofocus>
                </div>
                <div>
                    <label for="supplier">Aggregator</label>
                    <select id="supplier" name="supplier">
                        <option value="">From inventory</option>
                        @foreach ($suppliers as $s)<option value="{{ $s }}" @selected(($supplier ?? '') === $s)>{{ $s }}</option>@endforeach
                    </select>
                    <div class="hint">Only needed for a SIM that is not in inventory.</div>
                </div>
            </div>
            <div class="actions"><button class="btn" type="submit">Look up</button></div>
        </form>
    </div>

    @isset($error)<div class="msg bad">{{ $error }}</div>@endisset

    @isset($inventory)
        <div class="card">
            <h2>In inventory</h2>
            <dl class="kv">
                <dt>Aggregator</dt><dd>{{ $inventory['supplier'] }} ({{ $inventory['network'] }}, {{ $inventory['type'] }})</dd>
                <dt>Status</dt><dd><span class="badge {{ $inventory['status'] }}">{{ str_replace('_', ' ', $inventory['status']) }}</span></dd>
                <dt>Activated by</dt><dd>{{ $inventory['handled_by'] === 'bss' ? 'the BSS' : 'Telgoo5 (today\'s path)' }}</dd>
            </dl>
        </div>
    @endisset

    @isset($result)
        <div class="card">
            <h2>Answer from {{ $asked }} <span class="badge {{ $result->outcome->value }}">{{ $result->outcome->value }}</span></h2>
            @if ($result->errorCode)<div class="msg bad">{{ $result->errorCode }}: {{ $result->errorMessage }}</div>@endif
            @foreach ($result->warnings as $w)<div class="msg warn">{{ $w }}</div>@endforeach
            <dl class="kv">
                @foreach ($data as $k => $v)
                    <dt>{{ str_replace('_', ' ', $k) }}</dt>
                    <dd>{{ is_bool($v) ? ($v ? 'yes' : 'no') : (is_array($v) ? json_encode($v) : ($v ?? '-')) }}</dd>
                @endforeach
                <dt>Our transaction ID</dt><dd class="mono">{{ $result->transactionId }}</dd>
            </dl>
            @if (auth()->user()->hasRole('csr'))
                <p class="small muted" style="margin:14px 0 0">PIN / PUK: <a href="{{ route('staff.sims.codes') }}">SIM codes</a> (recorded).</p>
            @endif
        </div>
    @endisset
@endsection
