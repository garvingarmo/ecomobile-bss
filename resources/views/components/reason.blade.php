@props(['label' => 'Reason', 'placeholder' => 'Why this change is made', 'value' => ''])
{{-- Every change needs a reason (kept in the history). --}}
<div class="field reason"><label>{{ $label }}</label><input type="text" name="reason" required minlength="5" maxlength="255" placeholder="{{ $placeholder }}" value="{{ old('reason', $value) }}">@error('reason')<div class="err">{{ $message }}</div>@enderror</div>
