@props(['value', 'label' => null])
<span class="badge {{ Fmt::tone($value) }}">{{ $label ?? Fmt::label($value) }}</span>
