@extends('layouts.staff')
@section('title', 'SIM codes')
@section('content')
    <h1>SIM codes</h1>
    <p class="lead">PIN and PUK of a SIM, for helping a customer. Who looked, when and why is recorded.</p>
    <div class="card">
        <form method="post" action="{{ route('staff.sims.codes.post') }}" class="stack">
            @csrf
            <div class="row2">
                <div>
                    <label for="iccid">ICCID</label>
                    <input id="iccid" type="text" name="iccid" value="{{ $iccid ?? old('iccid') }}" inputmode="numeric" required autofocus>
                    @error('iccid')<div class="err">{{ $message }}</div>@enderror
                </div>
                <div>
                    <label for="supplier">Aggregator</label>
                    <select id="supplier" name="supplier">
                        <option value="">From inventory</option>
                        @foreach ($suppliers as $s)<option value="{{ $s }}" @selected(($supplier ?? '') === $s)>{{ $s }} (ask live)</option>@endforeach
                    </select>
                    <div class="hint">Only for a SIM that is not in inventory.</div>
                </div>
            </div>
            <div>
                <label for="reason">Why</label>
                <input id="reason" type="text" name="reason" value="{{ $reason ?? old('reason') }}" maxlength="255" required placeholder="e.g. customer locked SIM, ticket 123">
                @error('reason')<div class="err">{{ $message }}</div>@enderror
            </div>
            <div class="actions"><button class="btn" type="submit">Show codes</button></div>
        </form>
    </div>

    @isset($error)<div class="msg bad">{{ $error }}</div>@endisset

    @isset($result)
        @if ($result['found'])
            <div class="card">
                <h2>SIM <span class="mono">{{ $result['iccid'] }}</span> <span class="badge">from {{ $result['source'] }}</span></h2>
                <div class="codes">
                    @foreach ($result['codes'] as $name => $value)
                        <div class="stat"><div class="l">{{ strtoupper($name) }}</div><div class="secret">{{ $value ?? '–' }}</div></div>
                    @endforeach
                </div>
                <p class="small muted" style="margin:12px 0 0">This look was recorded. Give codes only to the verified account holder.</p>
            </div>
        @else
            <div class="msg warn">{{ $result['message'] }}</div>
        @endif
    @endisset
@endsection
