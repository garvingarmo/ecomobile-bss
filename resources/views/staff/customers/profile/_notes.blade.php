{{-- Customer profile > Notes: add a note (optionally about one line, pinned to the top); notes are voided, never deleted --}}
<div class="pf-grid">
    <x-section title="Add a note" class="full">
        <form method="post" action="{{ route('staff.profile.notes.add', $c) }}">@csrf
            <div class="form-grid">
                <div class="field"><label for="ntype">Type</label><select id="ntype" name="type">@foreach (\App\Models\CustomerNote::TYPES as $k => $label)<option value="{{ $k }}" @selected(old('type') === $k)>{{ $label }}</option>@endforeach</select></div>
                <div class="field"><label for="nline">About a line (optional)</label><select id="nline" name="line_id"><option value="">The whole account</option>@foreach ($lines as $o)<option value="{{ $o->id }}" @selected((string) old('line_id') === (string) $o->id)>{{ $o->msisdn ? $o->number() : $o->iccid }}</option>@endforeach</select></div>
                <div class="field wide"><label for="nbody">Note</label><textarea id="nbody" name="body" rows="3" maxlength="4000" required placeholder="What happened, what was agreed, what to do next">{{ old('body') }}</textarea>@error('body')<div class="err">{{ $message }}</div>@enderror</div>
                <div class="field wide checks"><label><input type="checkbox" name="pinned" value="1"> Pin to the top of the profile</label></div>
            </div>
            <div class="form-foot"><button class="btn" type="submit">Add note</button></div>
        </form>
    </x-section>
    <div class="full">
        @php
            $shown = $notes->sortByDesc(fn ($n) => [$n->voided_at === null ? 1 : 0, $n->pinned ? 1 : 0, $n->id]);
        @endphp
        @if ($notes->isEmpty())
            <x-section><p class="empty" style="margin:0">No notes yet.</p></x-section>
        @else
            @foreach ($shown as $n)
                <div @class(['note', 'pinned' => $n->pinned && ! $n->voided_at, 'void' => $n->voided_at])>
                    <div class="note-top">
                        <b>{{ $n->pinned && ! $n->voided_at ? '📌 ' : '' }}{{ \App\Models\CustomerNote::TYPES[$n->type] ?? $n->type }}</b>
                        @if ($n->line)<span class="pf-chip light">{{ $n->line->msisdn ? $n->line->number() : $n->line->iccid }}</span>@endif
                        <span>{{ Fmt::dateTime($n->created_at) }} · {{ \Illuminate\Support\Str::before($n->by, ' <') }}</span>
                        @if ($n->voided_at)
                            <span>· voided {{ Fmt::dateTime($n->voided_at) }} by {{ \Illuminate\Support\Str::before((string) $n->voided_by, ' <') }}</span>
                        @else
                            <form method="post" action="{{ route('staff.profile.notes.void', [$c, $n]) }}" data-confirm="Void this note? It stays in the archive.">@csrf<button class="btn ghost sm" type="submit">Void</button></form>
                        @endif
                    </div>
                    <div class="note-body">{{ $n->body }}</div>
                </div>
            @endforeach
        @endif
    </div>
</div>
