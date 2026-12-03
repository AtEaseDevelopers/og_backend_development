{{-- The pager of every list of the customer portal (user, 3 Dec 2026: Laravel's own showed as a bulleted list with
     "Previous" and "Next" on top of each other): Previous, the page of how many, Next - as buttons, on one line.
     Nothing when the list is a single page. --}}
@if ($paginator->hasPages())
    <nav class="pager" aria-label="Pages">
        @if ($paginator->onFirstPage())
            <span class="pager-btn is-off" aria-disabled="true">← Previous</span>
        @else
            <a class="pager-btn" href="{{ $paginator->previousPageUrl() }}" rel="prev">← Previous</a>
        @endif

        <span class="pager-now">Page {{ $paginator->currentPage() }}@if (method_exists($paginator, 'lastPage')) of {{ $paginator->lastPage() }}@endif</span>

        @if ($paginator->hasMorePages())
            <a class="pager-btn" href="{{ $paginator->nextPageUrl() }}" rel="next">Next →</a>
        @else
            <span class="pager-btn is-off" aria-disabled="true">Next →</span>
        @endif
    </nav>
@endif
