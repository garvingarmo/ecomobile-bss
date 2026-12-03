@extends('layouts.staff-auth')
@section('title', 'Sign in')
@section('content')
    <h1>Sign in</h1>
    <p class="lead">EcoMobile staff only.</p>
    <form method="post" action="{{ route('staff.login.post') }}" class="stack">
        @csrf
        <div>
            <label for="email">Email</label>
            <input id="email" type="email" name="email" value="{{ old('email') }}" autocomplete="username" required autofocus>
            @error('email')<div class="err">{{ $message }}</div>@enderror
        </div>
        <div>
            <label for="password">Password</label>
            <input id="password" type="password" name="password" autocomplete="current-password" required>
        </div>
        <button class="btn" type="submit">Continue</button>
    </form>
@endsection
