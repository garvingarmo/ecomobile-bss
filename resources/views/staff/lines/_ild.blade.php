{{-- International calling (NetworkIP PIN) of a line the BSS runs, with its top-ups. Expects $line. --}}
@php
    $admin = auth()->user()->hasRole('admin');
    $manager = auth()->user()->hasRole('csr_manager');
@endphp
@if (in_array($line->carrier?->code, (array) config('services.networkip.carriers', ['pwg']), true) && ! $line->byTelgoo5())
    @php
        $ild = $line->ildAccount;
        $ildTopups = \App\Models\Plan::where('kind', 'addon')->where('addon_type', 'ild')->where('status', 'active')->whereNotNull('ild_kind')->orderBy('display_order')->get();
    @endphp
    <x-section class="full" title="International calling" lead="NetworkIP: every line has a PIN, linked to its phone number (re-linked when the number changes).">
        <x-facts :items="[
            'PIN' => $ild?->pin ? 'Set (…'.substr((string) $ild->pin, -4).')' : 'Not created yet',
            'Linked number' => $ild?->registered_msisdn ?: '–',
            'Status' => $ild ? ucfirst($ild->status).($ild->last_error ? ': '.$ild->last_error : '') : (config('services.networkip.enabled') ? 'Waiting' : 'NetworkIP is off (Settings > Integrations)'),
        ]" />
        <form method="post" action="{{ route('staff.lines.ild.ensure', $line) }}" style="margin-top:10px">@csrf<button class="btn ghost" type="submit">Create / re-link now</button></form>
        @if ($manager && $ildTopups->isNotEmpty() && $ild?->status === 'active')
            <form method="post" action="{{ route('staff.lines.ild.top-up', $line) }}" data-confirm="Give this international calling top-up?" style="margin-top:12px">
                @csrf
                <div class="inline-form" style="flex-wrap:wrap;gap:8px">
                    <select name="addon" aria-label="Top-up">@foreach ($ildTopups as $a)<option value="{{ $a->code }}">{{ $a->name }} ({{ \App\Models\Plan::ILD_KINDS[$a->ild_kind] ?? $a->ild_kind }})</option>@endforeach</select>
                    <select name="free" aria-label="Paid or free"><option value="0">Paid (money taken)</option><option value="1">Free (skip payment)</option></select>
                    <input type="text" name="reason" minlength="3" maxlength="200" required placeholder="Reason" aria-label="Reason">
                    <button class="btn" type="submit">Give top-up</button>
                </div>
            </form>
        @endif
    </x-section>
@endif
