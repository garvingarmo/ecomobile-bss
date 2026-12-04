@extends('layouts.staff-auth')
@section('title', 'Code')
@section('content')
    <h1>Enter your code</h1>
    <p class="lead">Open your authenticator app and enter the 6-digit code for EcoMobile BSS.</p>
    <form method="post" action="{{ route('staff.2fa.post') }}" class="stack">
        @csrf
        <div>
            <label for="code">Code</label>
            <input id="code" type="text" name="code" inputmode="numeric" pattern="[0-9 ]*" maxlength="7" autocomplete="one-time-code" required autofocus>
            @error('code')<div class="err">{{ $message }}</div>@enderror
        </div>
            @if (\App\Staff\TrustedDevices::enabled())
            <label style="font-weight:400;display:flex;gap:8px;align-items:center"><input type="checkbox" name="remember" value="1" checked> Remember this computer for {{ \App\Staff\TrustedDevices::days() }} days</label>
            <div class="hint" style="margin-top:-8px">Only on your own computer: the password is still needed, the code is not.</div>
            @endif
        <button class="btn" type="submit">Sign in</button>
    </form>
    <p class="small muted" style="margin-top:18px"><a href="{{ route('staff.login') }}">Start again</a></p>
@endsection
