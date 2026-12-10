@extends('layouts.staff')
@section('title', 'Service area')
@section('content')
    @php($admin = auth()->user()->hasRole('admin'))
    <x-head title="Service area (T-Mobile)" lead="PWG's T-Mobile footprint: a T-Mobile plan is offered in a ZIP only when the ZIP is listed and on. Other networks are not limited by this list. Load it by uploading the footprint file below.">
        <x-slot:tabs>@include('staff.plans._tabs')</x-slot:tabs>
        <x-slot:meta><span>ZIPs listed <b>{{ number_format($total) }}</b></span></x-slot:meta>
    </x-head>

    @error('file')<div class="msg bad">{{ $message }}</div>@enderror
    @if ($admin && $upload)
        <x-section title="Check before saving" :lead="'From '.$upload['name'].'. Nothing is saved until you press Save.'">
            @if ($upload['error'])
                <p class="err">{{ $upload['error'] }}</p>
            @else
                @php($p = $upload['preview'])
                <x-facts cols="2" :items="[
                    'ZIPs in the file' => number_format($p['in_file']),
                    'New (switched on)' => number_format($p['new']),
                    'Already listed (updated' . ($upload['has_active'] ? ', on / off from the file)' : ', on / off kept)') => number_format($p['existing']),
                    'Rows that are not a ZIP and state' => number_format($p['bad']),
                    'Listed but not in the file' => $upload['off_missing'] ? number_format($p['switched_off']).' switched off' : 'Left as they are',
                    'States' => count($upload['states']).': '.collect($upload['states'])->map(fn ($n, $s) => $s.' '.number_format($n))->implode(', '),
                ]" />
                <form method="post" action="{{ route('staff.service-area.apply') }}" class="form-foot" style="margin-top:14px">@csrf
                    <input type="hidden" name="upload" value="{{ $upload['token'] }}">
                    <input type="hidden" name="off_missing" value="{{ $upload['off_missing'] ? 1 : 0 }}">
                    <x-reason placeholder="e.g. PWG footprint of December 2026" />
                    <button class="btn" type="submit" data-confirm="Save this service area?">Save</button>
                    <a class="btn ghost" href="{{ route('staff.service-area') }}">Cancel</a>
                </form>
            @endif
        </x-section>
    @endif
    @if ($admin && ! $upload)
        <x-section title="Upload the footprint file" lead="PWG's Excel file as it comes (.xlsx, first sheet), or a CSV: a ZIP column and a state column (ZIP, State_Abbrv); city, county and active are read when present. You see what changes before anything is saved.">
            <form method="post" action="{{ route('staff.service-area.upload') }}" enctype="multipart/form-data" class="inline-form" style="gap:10px;flex-wrap:wrap">@csrf
                <input type="file" name="file" accept=".xlsx,.csv,.txt,.tsv" required aria-label="Footprint file">
                <label class="checks"><input type="checkbox" name="off_missing" value="1"> Switch off listed ZIPs that are not in this file (a full new footprint)</label>
                <button class="btn" type="submit">Upload and check</button>
            </form>
        </x-section>
    @endif

    <x-section>
        <form method="get" action="{{ route('staff.service-area') }}" class="filters">
            <input type="search" name="q" value="{{ $q }}" placeholder="ZIP, city or state">
            <button class="btn ghost" type="submit">Find</button>
        </form>
    </x-section>

    @if ($q !== '')
        <x-section title="Found" flush>
            @if ($zips->isEmpty())
                <p class="empty">Not found.</p>
            @else
                <div class="table-scroll"><table>
                    <thead><tr><th>ZIP</th><th>City</th><th>State</th><th>County</th><th>Status</th>@if ($admin)<th></th>@endif</tr></thead>
                    <tbody>
                    @foreach ($zips as $z)
                        <tr><td class="code">{{ $z->zip }}</td><td>{{ $z->city }}</td><td>{{ $z->state }}</td><td>{{ $z->county }}</td>
                            <td><x-status :value="$z->active ? 'on' : 'off'" /></td>
                            @if ($admin)<td><form method="post" action="{{ route('staff.service-area.toggle', $z->zip) }}" class="inline-form">@csrf<input class="sm" type="text" name="reason" placeholder="Reason" required minlength="5"><button class="btn ghost sm">{{ $z->active ? 'Switch off' : 'Switch on' }}</button></form></td>@endif</tr>
                    @endforeach
                    </tbody>
                </table></div>
            @endif
        </x-section>
    @endif

    <x-section title="By state" flush>
        @if ($byState->isEmpty())
            <p class="empty">No ZIPs loaded yet.</p>
        @else
            <div class="table-scroll"><table>
                <thead><tr><th>State</th><th class="num">ZIPs</th><th class="num">On</th></tr></thead>
                <tbody>@foreach ($byState as $s)<tr><td>{{ $s->state }}</td><td class="num">{{ number_format($s->n) }}</td><td class="num">{{ number_format($s->on_n) }}</td></tr>@endforeach</tbody>
            </table></div>
        @endif
    </x-section>
@endsection
