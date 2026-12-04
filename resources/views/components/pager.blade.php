@props(['items'])
@if ($items->lastPage() > 1)
    <div class="pager">
        @if ($items->previousPageUrl())<a href="{{ $items->previousPageUrl() }}">← Newer</a>@endif
        <span>Page {{ $items->currentPage() }} of {{ $items->lastPage() }}</span>
        @if ($items->nextPageUrl())<a href="{{ $items->nextPageUrl() }}">Older →</a>@endif
    </div>
@endif
