@props([
    'paginator' => null,
    'client' => null,
    'noun' => 'items',
    'note' => null,
    'action' => null,
    'label' => 'Pagination',
])

@php
    /*
     * NAV-04. The footer of a list a server reads one page at a time: the
     * range shown (“26–50 of 1,231 calls”), then the pages — the first, the
     * last, and the ones either side of the current page, with a gap where
     * pages are left out — between Previous and Next, which are disabled at
     * the ends.
     *
     * paginator is a LengthAwarePaginator. With action, each page is a button
     * that calls that Livewire method with the page number, and nothing
     * reloads; without it, each page is a link to the paginator's own URL.
     *
     *     <x-admin.ui.pagination :paginator="$calls" noun="calls" note="newest first" action="goToCallsPage" />
     *
     * A list the browser holds whole and draws a page of at a time takes
     * client instead: an Alpine expression of the screen for { page, last,
     * total, perPage }, and action the screen's method each button calls with
     * the page number. The same footer, drawn by the browser.
     *
     *     <x-admin.ui.pagination client="paging" action="goToPage" noun="texts" />
     */
    if ($client !== null) {
        if (! is_string($action) || $action === '') {
            throw new InvalidArgumentException('Admin pagination drawn in the browser needs the method each page calls.');
        }
    } elseif (! $paginator instanceof \Illuminate\Contracts\Pagination\LengthAwarePaginator) {
        throw new InvalidArgumentException('Admin pagination needs a length-aware paginator.');
    }
@endphp

@if ($client !== null)
    <nav
        {{ $attributes->class(['rg-admin-pagination']) }}
        aria-label="{{ $label }}"
        x-data="{
            get pagination() {
                return {{ $client }}
            },
            // The first and last pages and the ones either side of the current one, a gap where pages are left out.
            get links() {
                const { page, last } = this.pagination
                const pages = [...new Set([1, page - 1, page, page + 1, last])].filter((number) => number >= 1 && number <= last).sort((a, b) => a - b)

                return pages.flatMap((number, index) => index > 0 && number - pages[index - 1] > 1
                    ? [{ key: 'gap-' + number, gap: true }, { key: number, page: number }]
                    : [{ key: number, page: number }])
            },
            // From the page and its size, as the server's footer says it; a page past the last one holds nothing.
            get range() {
                const { page, last, total, perPage } = this.pagination
                const figure = (number) => Number(number).toLocaleString('en-US')

                if (total === 0 || page > last) {
                    return @js('No '.$noun)
                }

                return figure((page - 1) * perPage + 1) + '–' + figure(Math.min(total, page * perPage)) + ' of ' + figure(total) + ' ' + @js($noun) + @js($note !== null ? ' · '.$note : '')
            },
        }"
    >
        <span class="rg-admin-pagination__range" x-text="range"></span>
        <ul class="rg-admin-pagination__pages">
            <li>
                <x-admin.ui.icon-button icon="chevron-left" label="Previous page" variant="ghost" size="sm" x-bind:disabled="pagination.page <= 1" x-on:click="{{ $action }}(pagination.page - 1)" />
            </li>
            <template x-for="link in links" x-bind:key="link.key">
                <li x-bind:class="link.gap ? 'rg-admin-pagination__gap' : null" x-bind:aria-hidden="link.gap ? 'true' : null">
                    <template x-if="link.gap">
                        <span>…</span>
                    </template>
                    <template x-if="! link.gap">
                        <button
                            type="button"
                            class="rg-admin-pagination__page"
                            x-on:click="{{ $action }}(link.page)"
                            x-bind:aria-label="'Page ' + link.page"
                            x-bind:aria-current="link.page === pagination.page ? 'page' : null"
                            x-text="Number(link.page).toLocaleString('en-US')"
                        ></button>
                    </template>
                </li>
            </template>
            <li>
                <x-admin.ui.icon-button icon="chevron-right" label="Next page" variant="ghost" size="sm" x-bind:disabled="pagination.page >= pagination.last" x-on:click="{{ $action }}(pagination.page + 1)" />
            </li>
        </ul>
    </nav>
@else
    @php
        $current = $paginator->currentPage();
        $last = $paginator->lastPage();
        $pages = array_values(array_unique(array_filter([1, $current - 1, $current, $current + 1, $last], fn (int $page): bool => $page >= 1 && $page <= $last)));
        sort($pages);
        // The range from the page and its size, so it reads the same whether or not the page's items are loaded;
        // a page past the last one holds nothing, so it says so rather than claim a range.
        $empty = $paginator->total() === 0 || $current > $last;
        $range = $empty
            ? 'No '.$noun
            : number_format(($current - 1) * $paginator->perPage() + 1).'–'.number_format(min($paginator->total(), $current * $paginator->perPage())).' of '.number_format($paginator->total()).' '.$noun;
    @endphp

    <nav {{ $attributes->class(['rg-admin-pagination']) }} aria-label="{{ $label }}">
        <span class="rg-admin-pagination__range">{{ $range }}@if ($note !== null && ! $empty) · {{ $note }}@endif</span>
        <ul class="rg-admin-pagination__pages">
            <li>
                @if ($action !== null)
                    <x-admin.ui.icon-button icon="chevron-left" label="Previous page" variant="ghost" size="sm" :disabled="$current <= 1" wire:click="{{ $action }}({{ max(1, $current - 1) }})" />
                @else
                    <x-admin.ui.icon-button icon="chevron-left" label="Previous page" variant="ghost" size="sm" :disabled="$current <= 1" :href="$current > 1 ? $paginator->url($current - 1) : null" />
                @endif
            </li>
            @foreach ($pages as $index => $page)
                @if ($index > 0 && $page - $pages[$index - 1] > 1)
                    <li class="rg-admin-pagination__gap" aria-hidden="true">…</li>
                @endif
                <li>
                    @if ($action !== null)
                        <button
                            type="button"
                            class="rg-admin-pagination__page"
                            wire:click="{{ $action }}({{ $page }})"
                            aria-label="Page {{ $page }}"
                            @if ($page === $current) aria-current="page" @endif
                        >{{ number_format($page) }}</button>
                    @else
                        <a
                            class="rg-admin-pagination__page"
                            href="{{ $paginator->url($page) }}"
                            aria-label="Page {{ $page }}"
                            @if ($page === $current) aria-current="page" @endif
                        >{{ number_format($page) }}</a>
                    @endif
                </li>
            @endforeach
            <li>
                @if ($action !== null)
                    <x-admin.ui.icon-button icon="chevron-right" label="Next page" variant="ghost" size="sm" :disabled="$current >= $last" wire:click="{{ $action }}({{ min($last, $current + 1) }})" />
                @else
                    <x-admin.ui.icon-button icon="chevron-right" label="Next page" variant="ghost" size="sm" :disabled="$current >= $last" :href="$current < $last ? $paginator->url($current + 1) : null" />
                @endif
            </li>
        </ul>
    </nav>
@endif
