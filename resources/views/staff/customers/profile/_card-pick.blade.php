{{--
    The card to charge on a Telgoo5 account: a saved card (Telgoo5 charges it through its tokens) or "New card" (typed;
    passed through to Telgoo5 only, never kept). Expects $c, $t5Cards, $savedAllowed, $idp (a prefix for the field ids).
--}}
@php
    $a = $c->addresses->firstWhere('kind', 'mailing');
@endphp
<div class="form-grid">
    <div class="field wide"><label for="{{ $idp }}card">Card</label>
        <select id="{{ $idp }}card" name="card" required>
            @if ($savedAllowed)@foreach ($t5Cards as $card)<option value="{{ $card->id }}" @selected(old('card') == $card->id)>{{ $card->label() }}{{ $card->expires() ? ' · '.$card->expires() : '' }}{{ $card->is_primary ? ' · main' : '' }}</option>@endforeach @endif
            <option value="new" @selected(old('card') === 'new' || ! $savedAllowed || $t5Cards->isEmpty())>New card (type it below)</option>
        </select>
        @unless ($savedAllowed)<div class="hint">Telgoo5 takes this only from a card typed in.</div>@endunless</div>
    <div class="field wide"><label for="{{ $idp }}num">Card number <span class="muted">(new card only)</span></label><input type="text" id="{{ $idp }}num" name="card_number" inputmode="numeric" pattern="[0-9 ]{13,23}" maxlength="23" autocomplete="off"></div>
    <div class="field"><label for="{{ $idp }}mm">Expiry month</label><select id="{{ $idp }}mm" name="expiration_month"><option value="">MM</option>@for ($m = 1; $m <= 12; $m++)<option value="{{ $m }}">{{ str_pad((string) $m, 2, '0', STR_PAD_LEFT) }}</option>@endfor</select></div>
    <div class="field"><label for="{{ $idp }}yy">Expiry year</label><select id="{{ $idp }}yy" name="expiration_year"><option value="">YYYY</option>@for ($y = now()->year; $y <= now()->year + 15; $y++)<option value="{{ $y }}">{{ $y }}</option>@endfor</select></div>
    <div class="field"><label for="{{ $idp }}cvv">CVV</label><input type="password" id="{{ $idp }}cvv" name="cvv" inputmode="numeric" pattern="[0-9]{3,4}" maxlength="4" autocomplete="off"></div>
    <div class="field wide"><label for="{{ $idp }}noc">Name on card</label><input type="text" id="{{ $idp }}noc" name="name_on_card" value="{{ old('name_on_card', $c->name()) }}" maxlength="60" required></div>
    <div class="field wide"><label for="{{ $idp }}a1">Billing street</label><input type="text" id="{{ $idp }}a1" name="billing_address1" value="{{ old('billing_address1', $a->address1 ?? $c->address1) }}" maxlength="100" required></div>
    <div class="field"><label for="{{ $idp }}ci">City</label><input type="text" id="{{ $idp }}ci" name="billing_city" value="{{ old('billing_city', $a->city ?? $c->city) }}" maxlength="60" required></div>
    <div class="field"><label for="{{ $idp }}st">State</label><input type="text" id="{{ $idp }}st" name="billing_state" value="{{ old('billing_state', $a->state ?? $c->state) }}" maxlength="2" required></div>
    <div class="field"><label for="{{ $idp }}zp">ZIP</label><input type="text" id="{{ $idp }}zp" name="billing_zip" value="{{ old('billing_zip', $a->zip ?? $c->zip) }}" inputmode="numeric" maxlength="5" required></div>
</div>
