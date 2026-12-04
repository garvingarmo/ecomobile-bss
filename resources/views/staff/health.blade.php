@extends('layouts.staff')
@section('title', 'Health')
@section('content')
    <x-head title="Health" lead="Live checks of this installation.">
        <x-slot:meta><span>Environment <b>{{ app()->environment() }}</b></span></x-slot:meta>
    </x-head>
    <x-section flush>
        <div class="table-scroll"><table>
            <thead><tr><th>Check</th><th>Result</th><th>Detail</th></tr></thead>
            <tbody>
            @foreach ($checks as $c)
                <tr><td>{{ $c['name'] }}</td><td><x-status :value="$c['ok'] ? 'ok' : 'problem'" :label="$c['ok'] ? 'OK' : 'Problem'" /></td><td class="wrap">{{ $c['detail'] }}</td></tr>
            @endforeach
            </tbody>
        </table></div>
    </x-section>
@endsection
