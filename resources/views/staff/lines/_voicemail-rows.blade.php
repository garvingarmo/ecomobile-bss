{{-- Voicemail box rows for a line the BSS runs (line page and profile). Expects $l. --}}
@php
    $lastLang = \App\Models\LineEvent::where('line_id', $l->id)->where('event', 'voicemail')->where('summary', 'like', 'Voicemail language set to %')->latest('id')->first();
@endphp
<div class="lc-rows">
    <div class="lc-row">
        <div class="lc-row-label"><b>Password</b><span>The customer chooses a new voicemail password the next time they call voicemail.</span></div>
        <form method="post" action="{{ route('staff.lines.change', $l) }}" data-confirm="Reset the voicemail password for {{ $l->number() }}?" data-busy="Resetting…">@csrf<input type="hidden" name="change" value="vm_reset"><button class="btn ghost" type="submit">Reset password</button></form>
    </div>
    @include('staff.lines._result', ['box' => 'voicemail', 'only' => ['vm_reset']])
    <div class="lc-row">
        <div class="lc-row-label"><b>Language</b><span>The language of the voicemail prompts.
            {{ $lastLang ? 'Last set to '.\Illuminate\Support\Str::after($lastLang->summary, 'set to ').' on '.Fmt::date($lastLang->created_at).'.' : 'Not changed from the BSS yet.' }}</span></div>
        <div class="lc-choice">
            @foreach (['en' => 'English', 'es' => 'Spanish'] as $code => $name)
                <form method="post" action="{{ route('staff.lines.change', $l) }}" data-confirm="Set the voicemail language for {{ $l->number() }} to {{ $name }}?" data-busy="Setting…">@csrf
                    <input type="hidden" name="change" value="vm_language"><input type="hidden" name="language" value="{{ $code }}">
                    <button class="btn ghost" type="submit">{{ $name }}</button>
                </form>
            @endforeach
        </div>
    </div>
    @include('staff.lines._result', ['box' => 'voicemail', 'only' => ['vm_language']])
</div>
