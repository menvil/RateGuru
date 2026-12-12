@php
    /*
     * Every signal Engagement can count, in one table (TBL-01) whose header and
     * rows share this grid. The card scrolls sideways where it is narrower than
     * the grid; the page never does.
     */
    $columns = '--rg-admin-table-columns: minmax(190px, 1.1fr) minmax(210px, 1.5fr) 100px minmax(150px, 1fr) minmax(100px, 0.8fr) 64px 180px; --rg-admin-table-min-width: 1000px';
    $total = count($rows);
@endphp

<div class="rg-admin rg-admin-screen">
    <section class="rg-admin-page-header" aria-labelledby="rg-admin-engagement-signals-title">
        <div class="rg-admin-page-header__text">
            <h1 id="rg-admin-engagement-signals-title" class="rg-admin-page-header__title">Signals</h1>
            <p class="rg-admin-page-header__description">
                Everything Engagement can count. Signals come from code: a new kind of action needs a developer once, then works in every rule built from it.
            </p>
        </div>
        <dl class="rg-admin-stats">
            <div class="rg-admin-stat">
                <dt class="rg-admin-stat__label">Recorded</dt>
                <dd class="rg-admin-stat__value">{{ number_format($stats['recorded']) }}</dd>
            </div>
            <div class="rg-admin-stat">
                <dt class="rg-admin-stat__label">Not recorded yet</dt>
                <dd class="rg-admin-stat__value">{{ number_format($stats['waiting']) }}</dd>
            </div>
        </dl>
    </section>

    {{--
        The search and the group filter run over the rows already on the page and
        keep themselves in the address (?q=, ?group=) with replaceState, so a link
        or a reload opens the same view without a request per keystroke. Nothing
        here talks to the server (wire:ignore), so a re-render leaves the rows as
        the browser filtered them.
    --}}
    <div
        class="rg-admin-screen__body"
        wire:ignore
        x-data="{
            query: @js($query),
            group: @js($group),
            rows: [],
            init() {
                this.$watch('query', () => this.remember())
                this.$watch('group', () => this.remember())
            },
            get needle() {
                return this.query.trim().toLowerCase().replaceAll('’', &quot;'&quot;)
            },
            matches(search, group) {
                return (this.needle === '' || search.includes(this.needle)) && (this.group === '' || group === this.group)
            },
            get shown() {
                return this.rows.filter((row) => this.matches(row.search, row.group)).length
            },
            remember() {
                const url = new URL(location.href)
                const query = this.query.trim()

                query === '' ? url.searchParams.delete('q') : url.searchParams.set('q', query)
                this.group === '' ? url.searchParams.delete('group') : url.searchParams.set('group', this.group)

                if (url.href !== location.href) {
                    history.replaceState(history.state, '', url)
                }
            },
            clear() {
                this.query = ''
                this.group = ''
                this.$nextTick(() => document.getElementById('rg-admin-engagement-signals-search')?.focus())
            },
        }"
    >
        @if ($stats['recorded'] === 0)
            <x-admin.ui.inline-notice tone="info">
                Nothing records a fact yet: the site starts writing each signal as its action is connected. Until then a signal says Not recorded yet, and rules can already be planned with it.
            </x-admin.ui.inline-notice>
        @endif

        {{-- One effect shows and hides every row, reading the search and the group each time either changes. --}}
        <div
            class="rg-admin-table rg-admin-table--menus"
            x-init="rows = [...$el.querySelectorAll('[data-search]')].map((row) => ({ search: row.dataset.search, group: row.dataset.group }))"
            x-effect="[needle, group]; $el.querySelectorAll('[data-search]').forEach((row) => row.style.display = matches(row.dataset.search, row.dataset.group) ? '' : 'none')"
        >
            <div class="rg-admin-toolbar">
                <x-admin.ui.search-field
                    class="rg-admin-toolbar__search"
                    placeholder="Search signal name, key or meaning"
                    name="q"
                    id="rg-admin-engagement-signals-search"
                    maxlength="100"
                    x-model="query"
                    clearable
                />
                <x-admin.ui.filter-dropdown label="Group" id="rg-admin-engagement-signals-group" :options="$groups" :value="$group" x-model="group" />
                {{-- Always present, so a screen reader hears the new count while focus stays in the field. --}}
                <span
                    class="rg-admin-toolbar__count"
                    role="status"
                    x-text="`${shown} of {{ $total }} signals`"
                >{{ $total }} of {{ $total }} signals</span>
            </div>

            {{-- Opened with a search or a group: the rows wait for the browser to apply it rather than flash unfiltered. --}}
            <div class="rg-admin-table__scroll" @if ($query !== '' || $group !== '') x-cloak @endif>
                <div class="rg-admin-table__grid" role="table" aria-label="Engagement signals" style="{{ $columns }}">
                    <div class="rg-admin-table__row rg-admin-table__row--head" role="row">
                        <div class="rg-admin-table__cell" role="columnheader">Signal</div>
                        <div class="rg-admin-table__cell" role="columnheader">One fact is</div>
                        <div class="rg-admin-table__cell" role="columnheader">Group</div>
                        <div class="rg-admin-table__cell" role="columnheader">Counted as</div>
                        <div class="rg-admin-table__cell" role="columnheader">Filters</div>
                        <div class="rg-admin-table__cell" role="columnheader">Guests</div>
                        <div class="rg-admin-table__cell" role="columnheader">Status</div>
                    </div>

                    @foreach ($rows as $row)
                        <div
                            class="rg-admin-table__row rg-admin-engagement-signals__row"
                            role="row"
                            wire:key="signal-{{ $row['key'] }}"
                            data-search="{{ $row['search'] }}"
                            data-group="{{ $row['group'] }}"
                        >
                            <div class="rg-admin-table__cell" role="cell">
                                <div class="rg-admin-table__primary">{{ $row['label'] }}</div>
                                {{-- A long key breaks after a dot or an underscore before it breaks inside a word. --}}
                                <div class="rg-admin-table__meta rg-admin-mono rg-admin-engagement-signals__key">{!! str_replace(['.', '_'], ['.<wbr>', '_<wbr>'], e($row['key'])) !!}</div>
                            </div>
                            <div class="rg-admin-table__cell rg-admin-engagement-signals__text" role="cell">{{ $row['description'] }}</div>
                            <div class="rg-admin-table__cell rg-admin-engagement-signals__text" role="cell">{{ $row['groupLabel'] }}</div>
                            <div class="rg-admin-table__cell rg-admin-engagement-signals__text" role="cell">{{ $row['counts'] }}</div>
                            <div class="rg-admin-table__cell rg-admin-engagement-signals__text" role="cell">
                                @if ($row['filters'] === '')
                                    <span class="rg-admin-table__none">—</span>
                                @else
                                    {{ $row['filters'] }}
                                @endif
                            </div>
                            <div class="rg-admin-table__cell rg-admin-engagement-signals__text" role="cell">
                                @if ($row['guests'])
                                    Yes
                                @else
                                    <span class="rg-admin-table__none">—</span>
                                @endif
                            </div>
                            <div class="rg-admin-table__cell" role="cell">
                                <x-admin.ui.badge :tone="$row['statusTone']">{{ $row['status'] }}</x-admin.ui.badge>
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>

            {{-- Signals are listed, but the search or the group matches none of them. --}}
            <div x-cloak x-show="rows.length > 0 && shown === 0">
                <x-admin.ui.empty-state title="No signal matches these filters">
                    Search by a signal’s name, its key or what one fact of it is, in any group.
                    <x-slot:action>
                        <x-admin.ui.button size="sm" x-on:click="clear()">Clear filters</x-admin.ui.button>
                    </x-slot:action>
                </x-admin.ui.empty-state>
            </div>

            <div class="rg-admin-card__footer">
                Guests: whether a guest’s browser can have the fact before there is an account. It becomes the account’s when someone signs up or in from that browser.
            </div>
        </div>
    </div>
</div>
