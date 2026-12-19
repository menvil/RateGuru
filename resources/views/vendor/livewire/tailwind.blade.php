@once
<style>
.rg-pgn-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    height: 40px;
    min-width: 40px;
    padding: 0 5px;
    border-radius: var(--rg-radius-sm);
    border: 1px solid var(--rg-border-2);
    font-size: 11px;
    font-weight: 600;
    cursor: pointer;
    transition: background-color 150ms, color 150ms;
    background-color: var(--rg-card);
    color: var(--rg-text-2);
    text-decoration: none;
    line-height: 1;
}
.rg-pgn-btn:hover {
    background-color: var(--rg-card-2);
    color: var(--rg-text);
}
.rg-pgn-active {
    border-color: var(--rg-accent-border);
    background-color: var(--rg-accent-soft);
    color: var(--rg-accent-2);
    cursor: default;
}
.rg-pgn-active:hover {
    background-color: var(--rg-accent-soft);
    color: var(--rg-accent-2);
}
.rg-pgn-off {
    border-color: var(--rg-border);
    background-color: var(--rg-card);
    color: var(--rg-muted);
    opacity: 0.35;
    cursor: not-allowed;
    pointer-events: none;
}
.rg-pgn-dot {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    height: 26px;
    width: 16px;
    font-size: 11px;
    color: var(--rg-muted);
    user-select: none;
}
</style>
@endonce

@php
// The page goes back to its top for the next one, as Livewire's own pager does;
// a list that must not scroll passes scrollTo: false.
if (! isset($scrollTo)) {
    $scrollTo = 'body';
}
$scrollIntoViewJsSnippet = $scrollTo
    ? "(\$el.closest('{$scrollTo}') || document.querySelector('{$scrollTo}')).scrollIntoView()"
    : '';
@endphp

<div>
    @if ($paginator->hasPages())
        @php
            $last    = $paginator->lastPage();
            $current = $paginator->currentPage();
            $name    = $paginator->getPageName();

            if ($last <= 7) {
                $pages = range(1, $last);
            } else {
                $set = collect([1, 2, 3, $current, $last - 1, $last])
                    ->filter(fn($p) => $p >= 1 && $p <= $last)
                    ->unique()->sort()->values();

                // Fill single-page gaps to avoid lone ellipsis ("3 … 5" → "3 4 5")
                $filled = collect();
                $arr = $set->toArray();
                foreach ($arr as $i => $page) {
                    $filled->push($page);
                    if (isset($arr[$i + 1]) && $arr[$i + 1] - $page === 2) {
                        $filled->push($page + 1);
                    }
                }
                $pages = $filled->unique()->sort()->values()->toArray();
            }
        @endphp

        {{-- Links, so crawlers and a new tab reach every page at its own address — absolute, as Livewire's paginator path has no leading slash, and with the list's filters (the list's own appends()); a plain click still turns the page in place, a click with a modifier key is the browser's (a new tab, a new window), and an arrow takes no second click or Enter while one is on its way. --}}
        <nav role="navigation" aria-label="{{ __('ui.pagination.label') }}"
             class="flex flex-wrap items-center justify-center gap-1">

            {{-- Previous --}}
            @if ($paginator->onFirstPage())
                <span class="rg-pgn-btn rg-pgn-off" aria-disabled="true" aria-label="{{ __('ui.pagination.previous') }}">
                    <svg class="rg-mirror-rtl" width="10" height="10" fill="currentColor" viewBox="0 0 20 20" aria-hidden="true"><path fill-rule="evenodd" d="M12.707 5.293a1 1 0 010 1.414L9.414 10l3.293 3.293a1 1 0 01-1.414 1.414l-4-4a1 1 0 010-1.414l4-4a1 1 0 011.414 0z" clip-rule="evenodd"/></svg>
                </span>
            @else
                <a href="{{ url($paginator->previousPageUrl()) }}"
                   rel="prev"
                   wire:click.prevent="previousPage('{{ $name }}')"
                   wire:loading.attr="aria-disabled"
                   x-on:click.capture="if ($el.hasAttribute('aria-disabled')) { $event.preventDefault(); $event.stopImmediatePropagation() } else if ($event.metaKey || $event.ctrlKey || $event.shiftKey || $event.altKey) { $event.stopImmediatePropagation() }"
                   wire:loading.class="pointer-events-none"
                   @if($scrollIntoViewJsSnippet) x-on:click="{{ $scrollIntoViewJsSnippet }}" @endif
                   class="rg-pgn-btn"
                   aria-label="{{ __('ui.pagination.previous') }}">
                    <svg class="rg-mirror-rtl" width="10" height="10" fill="currentColor" viewBox="0 0 20 20" aria-hidden="true"><path fill-rule="evenodd" d="M12.707 5.293a1 1 0 010 1.414L9.414 10l3.293 3.293a1 1 0 01-1.414 1.414l-4-4a1 1 0 010-1.414l4-4a1 1 0 011.414 0z" clip-rule="evenodd"/></svg>
                </a>
            @endif

            {{-- Page numbers --}}
            @php $prev = null; @endphp
            @foreach ($pages as $page)
                @if ($prev !== null && $page - $prev > 1)
                    <span class="rg-pgn-dot" aria-hidden="true">…</span>
                @endif

                @if ($page === $current)
                    <span class="rg-pgn-btn rg-pgn-active" aria-current="page"
                          wire:key="paginator-{{ $name }}-page{{ $page }}">{{ $page }}</span>
                @else
                    <a href="{{ url($paginator->url($page)) }}"
                       x-on:click.capture="if ($event.metaKey || $event.ctrlKey || $event.shiftKey || $event.altKey) $event.stopImmediatePropagation()"
                       wire:click.prevent="gotoPage({{ $page }}, '{{ $name }}')"
                       @if($scrollIntoViewJsSnippet) x-on:click="{{ $scrollIntoViewJsSnippet }}" @endif
                       class="rg-pgn-btn"
                       wire:key="paginator-{{ $name }}-page{{ $page }}"
                       aria-label="{{ __('ui.pagination.go_to_page', ['page' => $page]) }}">{{ $page }}</a>
                @endif

                @php $prev = $page; @endphp
            @endforeach

            {{-- Next --}}
            @if ($paginator->hasMorePages())
                <a href="{{ url($paginator->nextPageUrl()) }}"
                   rel="next"
                   wire:click.prevent="nextPage('{{ $name }}')"
                   wire:loading.attr="aria-disabled"
                   x-on:click.capture="if ($el.hasAttribute('aria-disabled')) { $event.preventDefault(); $event.stopImmediatePropagation() } else if ($event.metaKey || $event.ctrlKey || $event.shiftKey || $event.altKey) { $event.stopImmediatePropagation() }"
                   wire:loading.class="pointer-events-none"
                   @if($scrollIntoViewJsSnippet) x-on:click="{{ $scrollIntoViewJsSnippet }}" @endif
                   class="rg-pgn-btn"
                   aria-label="{{ __('ui.pagination.next') }}">
                    <svg class="rg-mirror-rtl" width="10" height="10" fill="currentColor" viewBox="0 0 20 20" aria-hidden="true"><path fill-rule="evenodd" d="M7.293 14.707a1 1 0 010-1.414L10.586 10 7.293 6.707a1 1 0 011.414-1.414l4 4a1 1 0 010 1.414l-4 4a1 1 0 01-1.414 0z" clip-rule="evenodd"/></svg>
                </a>
            @else
                <span class="rg-pgn-btn rg-pgn-off" aria-disabled="true" aria-label="{{ __('ui.pagination.next') }}">
                    <svg class="rg-mirror-rtl" width="10" height="10" fill="currentColor" viewBox="0 0 20 20" aria-hidden="true"><path fill-rule="evenodd" d="M7.293 14.707a1 1 0 010-1.414L10.586 10 7.293 6.707a1 1 0 011.414-1.414l4 4a1 1 0 010 1.414l-4 4a1 1 0 01-1.414 0z" clip-rule="evenodd"/></svg>
                </span>
            @endif

        </nav>
    @endif
</div>
