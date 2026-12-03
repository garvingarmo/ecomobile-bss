@extends('layouts.staff')
@section('title', 'New password')
@section('content')
    <h1>Choose a new password</h1>
    <p class="lead">{{ auth()->user()->must_change_password ? 'Your account has a temporary password. Choose your own to continue.' : 'Change your password.' }}</p>
    <div class="card">
        <form method="post" action="{{ route('staff.password.save') }}" class="stack">
            @csrf
            <div>
                <label for="current_password">Current (temporary) password</label>
                <input id="current_password" type="password" name="current_password" autocomplete="current-password" required>
                @error('current_password')<div class="err">{{ $message }}</div>@enderror
            </div>
            <div>
                <label for="password">New password</label>
                <input id="password" type="password" name="password" autocomplete="new-password" required>
                <div class="hint">At least 12 characters, with upper- and lower-case letters and a number.</div>
                @error('password')<div class="err">{{ $message }}</div>@enderror
            </div>
            <div>
                <label for="password_confirmation">New password again</label>
                <input id="password_confirmation" type="password" name="password_confirmation" autocomplete="new-password" required>
            </div>
            <div class="actions"><button class="btn" type="submit">Save password</button></div>
        </form>
    </div>
@endsection
