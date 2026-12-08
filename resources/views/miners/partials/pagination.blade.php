{{--
    Previous and next links for a paginated list (3.9, 6.6). Plain links, so it works without
    script; nothing inline and nothing from another origin (NFR-10). The unavailable direction is
    shown as muted text (aria-disabled), not as a link.

    Expects:
      $paginator  an Illuminate\Pagination\LengthAwarePaginator
      $label      what the pages are of, for the navigation's accessible name
--}}
@if ($paginator->hasPages())
    <nav aria-label="{{ $label }}" class="mt-4 flex flex-wrap items-center justify-between gap-3" data-pagination>
        @if ($paginator->onFirstPage())
            <span aria-disabled="true" class="inline-flex min-h-control items-center px-1 text-ink-muted">Previous page<span class="sr-only"> (not available on the first page)</span></span>
        @else
            <a href="{{ $paginator->previousPageUrl() }}" rel="prev" class="btn btn-secondary">Previous page</a>
        @endif

        <span aria-current="page" class="text-sm font-semibold">Page {{ $paginator->currentPage() }} of {{ $paginator->lastPage() }}</span>

        @if ($paginator->hasMorePages())
            <a href="{{ $paginator->nextPageUrl() }}" rel="next" class="btn btn-secondary">Next page</a>
        @else
            <span aria-disabled="true" class="inline-flex min-h-control items-center px-1 text-ink-muted">Next page<span class="sr-only"> (not available on the last page)</span></span>
        @endif
    </nav>
@endif
