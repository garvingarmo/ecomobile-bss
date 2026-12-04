@extends('layouts.staff-auth')
@section('title', 'Set up two-factor')
@section('content')
    <h1>Set up two-factor</h1>
    <p class="lead">Every sign-in needs a code from an authenticator app (Google Authenticator, Microsoft Authenticator, 1Password …).</p>
    <ol class="small" style="padding-left:18px;margin:0 0 14px">
        <li>In the app, add an account and scan this code.</li>
        <li>Enter the 6-digit code the app shows.</li>
    </ol>
    <div class="qr">{!! $qr !!}</div>
    <p class="hint">Cannot scan? Enter this key in the app: <span class="mono">{{ $secret }}</span></p>
    <form method="post" action="{{ route('staff.2fa.setup.post') }}" class="stack" style="margin-top:14px">
        @csrf
        <div>
            <label for="code">Code from the app</label>
            <input id="code" type="text" name="code" inputmode="numeric" pattern="[0-9 ]*" maxlength="7" autocomplete="one-time-code" required>
            @error('code')<div class="err">{{ $message }}</div>@enderror
        </div>
            @if (\App\Staff\TrustedDevices::enabled())
            <label style="font-weight:400;display:flex;gap:8px;align-items:center"><input type="checkbox" name="remember" value="1" checked> Remember this computer for {{ \App\Staff\TrustedDevices::days() }} days</label>
            <div class="hint" style="margin-top:-8px">Only on your own computer: the password is still needed, the code is not.</div>
            @endif
        <button class="btn" type="submit">Turn on and sign in</button>
    </form>
@endsection
