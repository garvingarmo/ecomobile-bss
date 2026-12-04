@props(['title' => null, 'lead' => null, 'flush' => false])
{{-- A white card with an optional title, description and actions. flush: no inner padding (tables). --}}
<section {{ $attributes->class(['section', 'flush' => $flush]) }}>
    @if ($title || (isset($actions) && $actions->isNotEmpty()))
        <div class="section-head">
            <div>
                @if ($title)<h2>{{ $title }}</h2>@endif
                @if ($lead)<p class="section-lead">{{ $lead }}</p>@endif
            </div>
            @if (isset($actions) && $actions->isNotEmpty())<div class="section-actions">{{ $actions }}</div>@endif
        </div>
    @endif
    <div class="section-body">{{ $slot }}</div>
</section>
