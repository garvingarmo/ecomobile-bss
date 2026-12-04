@props(['items', 'cols' => 1])
{{-- Label / value pairs, lined up: labels in one column, values beside them. $items: [label => value (HTML-safe string or Htmlable)]. --}}
<dl {{ $attributes->class(['facts', 'cols-'.$cols]) }}>
    @foreach ($items as $label => $value)
        <div class="fact"><dt>{{ $label }}</dt><dd>{{ $value === null || $value === '' ? '–' : $value }}</dd></div>
    @endforeach
</dl>
