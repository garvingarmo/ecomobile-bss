@props(['title', 'lead' => null, 'back' => null, 'backLabel' => null, 'status' => null])
{{-- Page header, the same on every staff page: back link or tabs, title (+ status), details line, description, actions. --}}
<div class="head">
    @if ($back)<a class="crumb" href="{{ $back }}">← {{ $backLabel }}</a>@endif
    @if (isset($tabs) && $tabs->isNotEmpty())<nav class="tabs" aria-label="Section">{{ $tabs }}</nav>@endif
    <div class="head-row">
        <div class="head-text">
            <h1>{{ $title }}@if ($status !== null) <x-status :value="$status" />@endif</h1>
            @if (isset($meta) && $meta->isNotEmpty())<div class="meta">{{ $meta }}</div>@endif
            @if ($lead)<p class="lead">{{ $lead }}</p>@endif
        </div>
        @if (isset($actions) && $actions->isNotEmpty())<div class="head-actions">{{ $actions }}</div>@endif
    </div>
</div>
