@extends('layouts.staff')
@section('title', 'Health')
@section('content')
    <h1>Health</h1>
    <p class="lead">Live checks of this installation. Environment: {{ app()->environment() }}.</p>
    <div class="table-wrap">
        <table>
            <thead><tr><th>Check</th><th>Result</th><th>Detail</th></tr></thead>
            <tbody>
            @foreach ($checks as $c)
                <tr><td>{{ $c['name'] }}</td><td><span class="badge {{ $c['ok'] ? 'ok' : 'bad' }}">{{ $c['ok'] ? 'OK' : 'Problem' }}</span></td><td>{{ $c['detail'] }}</td></tr>
            @endforeach
            </tbody>
        </table>
    </div>
@endsection
