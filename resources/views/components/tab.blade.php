@props(['href', 'on' => false])
<a href="{{ $href }}" @class(['tab', 'on' => $on]) @if ($on) aria-current="page" @endif>{{ $slot }}</a>
