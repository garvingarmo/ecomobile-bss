{{--
    Lines on this account (owner, Dec 10 2026), CSR Manager: add a new line (an activation), move an existing line here,
    take the selected line off. Expects $c, $l (the selected line), $lines.
--}}
@php
    $manager = auth()->user()->hasRole('csr_manager');
    $anyT5 = $lines->contains(fn ($x) => $x->byTelgoo5());
@endphp
@if ($manager)
    <x-section title="Lines on this account" :lead="$lines->count().' line'.($lines->count() === 1 ? '' : 's').' on account '.$c->accountLabel().'. A new line is an activation; an existing line can be moved here or taken off.'.($anyT5 ? ' For lines run by Telgoo5, also change the family plan in Telgoo5\'s own screens (it has no API for this).' : '')" class="full">
        @error('family')<div class="msg bad" style="margin:0 0 12px">{{ $message }}</div>@enderror
        <div class="pf-grid">
            <div>
                <div class="block-label">Move an existing line here</div>
                <form method="post" action="{{ route('staff.account-lines.in', $c) }}" class="pf-form" data-confirm="Move that line onto this account?">@csrf
                    <input type="text" name="number" inputmode="numeric" maxlength="14" required placeholder="Its phone number" aria-label="Phone number of the line to move here">
                    <input type="text" name="reason" minlength="3" maxlength="200" required placeholder="Reason" aria-label="Reason">
                    <button class="btn ghost" type="submit">Move here</button>
                </form>
                @if (auth()->user()->hasRole('admin') && $c->status === 'active')
                    <p style="margin:10px 0 0"><a class="btn ghost sm" href="{{ route('staff.orders.add-line', ['customer' => $c->id]) }}">Add a new line (activation)</a></p>
                @endif
            </div>
            @if ($lines->count() > 1)
                <div>
                    <div class="block-label">Take {{ $l->numberLabel() }} off this account</div>
                    <form method="post" action="{{ route('staff.account-lines.out', [$c, $l]) }}" class="pf-form" data-confirm="Take {{ $l->numberLabel() }} off this account?">@csrf
                        <select name="to" aria-label="Move it to"><option value="new">To its own new account</option><option value="account">To another account</option></select>
                        <input type="text" name="account" maxlength="20" placeholder="That account's number or one of its phone numbers" aria-label="Other account">
                        <input type="text" name="reason" minlength="3" maxlength="200" required placeholder="Reason" aria-label="Reason">
                        <button class="btn ghost" type="submit">Take off</button>
                    </form>
                </div>
            @endif
        </div>
    </x-section>
@endif
