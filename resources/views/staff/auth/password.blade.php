@extends('layouts.staff')
@section('title', 'New password')
@section('content')
    <x-head title="My password" :lead="auth()->user()->must_change_password ? 'Your account has a temporary password. Choose your own to continue.' : 'Change your password.'" />
    <x-section>
        <form method="post" action="{{ route('staff.password.save') }}" class="stack" style="max-width:480px">
            @csrf
            <div>
                <label for="current_password">Current (temporary) password</label>
                <input id="current_password" type="password" name="current_password" autocomplete="current-password" required>
                @error('current_password')<div class="err">{{ $message }}</div>@enderror
            </div>
            <div>
                <label for="password">New password</label>
                <input id="password" type="password" name="password" autocomplete="new-password" required>
                <div class="hint">At least {{ \App\Support\Settings::get('security.password_min_length') }} characters, with upper- and lower-case letters and a number.</div>
                @error('password')<div class="err">{{ $message }}</div>@enderror
            </div>
            <div>
                <label for="password_confirmation">New password again</label>
                <input id="password_confirmation" type="password" name="password_confirmation" autocomplete="new-password" required>
            </div>
            <div class="form-foot"><button class="btn" type="submit">Save password</button></div>
        </form>
    </x-section>
    @php($remembered = app(\App\Staff\TrustedDevices::class)->count(auth()->user()))
    <x-section title="Remembered computers" :lead="($remembered ? $remembered.' '.($remembered === 1 ? 'computer' : 'computers').' can sign in with your password only.' : 'None: every sign-in asks for a code.').' Changing your password forgets them all.'">
        @if ($remembered)<form method="post" action="{{ route('staff.devices.forget') }}">@csrf<button class="btn ghost" type="submit">Forget my computers</button></form>@else<p class="empty" style="margin:0">Nothing to forget.</p>@endif
    </x-section>
@endsection
