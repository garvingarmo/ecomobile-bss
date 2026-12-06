@extends('layouts.staff')
@section('title', 'API client secret')
@section('content')
    <x-head :title="$channel->name" :back="route('staff.integrations.show', 'api_clients')" back-label="API clients"
        :lead="($rotate ? 'New secret. The old one no longer works.' : 'API client created.').' Copy the key ID and secret into the calling system\'s secret store now: the secret is not shown again and cannot be recovered (make a new one if lost).'" />
    <x-section>
        <x-facts :items="['Code' => $channel->code, 'Key ID' => $channel->key_id]" />
        <div class="block-label" style="margin-top:12px">Secret (shown once)</div>
        <pre class="code" style="white-space:pre-wrap;word-break:break-all;background:var(--field);padding:10px 12px;border-radius:8px;margin:4px 0 0">{{ $secret }}</pre>
        <p class="hint" style="margin-top:8px">Never paste it in chat or email.</p>
        <div class="form-foot"><a class="btn" href="{{ route('staff.integrations.show', 'api_clients') }}">Done, I copied it</a></div>
    </x-section>
@endsection
