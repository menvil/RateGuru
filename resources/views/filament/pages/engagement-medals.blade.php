@php
    /*
     * Every medal in one table (TBL-01), by collection: its name — a link to
     * its editor — and key, the collection, how it is given, its condition in
     * words, how many members have it and the status. The status tabs, the
     * search and the collection filter run in the browser over these rows.
     */
    $columns = '--rg-admin-table-columns: minmax(220px, 1.3fr) 110px 100px minmax(240px, 1.7fr) 130px 104px; --rg-admin-table-min-width: 960px';
    $total = count($rows);
    $tones = ['active' => 'success', 'draft' => 'neutral', 'archived' => 'outline'];
    $statusLabels = \App\Filament\Pages\EngagementMedalsPage::STATUSES;
    $collectionOptions = [['value' => '', 'label' => 'All collections', 'trigger' => 'All'], ...$collections];
@endphp

<div class="rg-admin rg-admin-screen">
    <section class="rg-admin-page-header" aria-labelledby="rg-admin-engagement-medals-title">
        <div class="rg-admin-page-header__text">
            <h1 id="rg-admin-engagement-medals-title" class="rg-admin-page-header__title">Medals</h1>
            <p class="rg-admin-page-header__description">
                A medal remembers what a member did. Changing a threshold later never takes back a medal already given.
            </p>
        </div>
        <dl class="rg-admin-stats">
            <div class="rg-admin-stat">
                <dt class="rg-admin-stat__label">Active</dt>
                <dd class="rg-admin-stat__value">{{ number_format($counts['active']) }}</dd>
            </div>
            <div class="rg-admin-stat">
                <dt class="rg-admin-stat__label">Drafts</dt>
                <dd class="rg-admin-stat__value">{{ number_format($counts['draft']) }}</dd>
            </div>
        </dl>
    </section>

    <div
        class="rg-admin-screen__body"
        wire:ignore
        x-data="{
            status: @js($status),
            query: @js($query),
            collection: @js($collection),
            rows: [],
            init() {
                ['status', 'query', 'collection'].forEach((key) => this.$watch(key, () => this.remember()))
            },
            get needle() {
                return this.query.trim().toLowerCase()
            },
            matches(row) {
                return (this.status === 'all' || row.status === this.status)
                    && (this.needle === '' || row.search.includes(this.needle))
                    && (this.collection === '' || row.collection === this.collection)
            },
            get shown() {
                return this.rows.filter((row) => this.matches(row)).length
            },
            remember() {
                const url = new URL(location.href)
                const values = { status: this.status === 'all' ? '' : this.status, q: this.query.trim(), collection: this.collection }

                Object.entries(values).forEach(([key, value]) => value === '' ? url.searchParams.delete(key) : url.searchParams.set(key, value))

                if (url.href !== location.href) {
                    history.replaceState(history.state, '', url)
                }
            },
            clear() {
                this.query = ''
                this.collection = ''
                this.$nextTick(() => document.getElementById('rg-admin-engagement-medals-search')?.focus())
            },
        }"
    >
        <nav aria-label="Status">
            <ul class="rg-admin-tabs">
                @foreach ($statusLabels as $id => $label)
                    <li>
                        <button type="button" class="rg-admin-tab" x-on:click="status = @js($id)" x-bind:aria-pressed="status === @js($id) ? 'true' : 'false'" aria-pressed="{{ $status === $id ? 'true' : 'false' }}">
                            {{ $label }}
                            <span class="rg-admin-tab__count">{{ $counts[$id] }}</span>
                        </button>
                    </li>
                @endforeach
            </ul>
        </nav>

        <div
            class="rg-admin-table"
            x-init="rows = [...$el.querySelectorAll('[data-search]')].map((row) => ({ search: row.dataset.search, status: row.dataset.status, collection: row.dataset.collection }))"
            x-effect="[status, needle, collection]; $el.querySelectorAll('[data-search]').forEach((row) => row.style.display = matches(row.dataset) ? '' : 'none')"
        >
            <div class="rg-admin-toolbar">
                <x-admin.ui.search-field
                    class="rg-admin-toolbar__search"
                    placeholder="Search medal name or key"
                    name="q"
                    id="rg-admin-engagement-medals-search"
                    x-model="query"
                    clearable
                />
                <x-admin.ui.filter-dropdown label="Collection" id="rg-admin-engagement-medals-collection" :options="$collectionOptions" :value="$collection" x-model="collection" />
                <x-admin.ui.button variant="secondary" size="sm" icon="layers" x-on:click="$wire.openCollections()">Collections</x-admin.ui.button>
                <span class="rg-admin-toolbar__count" role="status" x-text="`${shown} of {{ $total }} medals`">{{ $total }} of {{ $total }} medals</span>
            </div>

            <div class="rg-admin-table__scroll" @if ($status !== 'all' || $query !== '' || $collection !== '') x-cloak @endif>
                <div class="rg-admin-table__grid" role="table" aria-label="Medals" style="{{ $columns }}">
                    <div class="rg-admin-table__row rg-admin-table__row--head" role="row">
                        <div class="rg-admin-table__cell" role="columnheader">Medal</div>
                        <div class="rg-admin-table__cell" role="columnheader">Collection</div>
                        <div class="rg-admin-table__cell" role="columnheader">Given</div>
                        <div class="rg-admin-table__cell" role="columnheader">Condition</div>
                        <div class="rg-admin-table__cell rg-admin-table__cell--end" role="columnheader">Members have it</div>
                        <div class="rg-admin-table__cell" role="columnheader">Status</div>
                    </div>

                    @foreach ($rows as $row)
                        <div
                            class="rg-admin-table__row rg-admin-engagement-medals__row"
                            role="row"
                            wire:key="medal-{{ $row['key'] }}"
                            data-search="{{ $row['search'] }}"
                            data-status="{{ $row['status'] }}"
                            data-collection="{{ $row['collection'] }}"
                        >
                            <div class="rg-admin-table__cell" role="cell">
                                <a href="{{ $row['href'] }}" class="rg-admin-table__name rg-admin-table__name--link rg-admin-table__ellipsis">{{ $row['name'] }}</a>
                                <div class="rg-admin-table__meta rg-admin-mono">{{ $row['key'] }}</div>
                            </div>
                            <div class="rg-admin-table__cell rg-admin-engagement-signals__text" role="cell">{{ $row['collectionName'] ?? '—' }}</div>
                            <div class="rg-admin-table__cell rg-admin-engagement-signals__text" role="cell">{{ $row['type'] }}</div>
                            <div class="rg-admin-table__cell rg-admin-engagement-signals__text" role="cell">
                                {{ $row['condition'] }}
                                @if ($row['tiers'] !== null)
                                    <div class="rg-admin-table__meta">{{ $row['tiers'] }}</div>
                                @endif
                                @if ($row['waiting'])
                                    <div class="rg-admin-table__meta rg-admin-engagement-medals__waiting">Waits for a signal not recorded yet</div>
                                @endif
                            </div>
                            <div class="rg-admin-table__cell rg-admin-table__cell--end" role="cell">
                                <div>
                                    <div class="rg-admin-table__primary rg-admin-tabular">{{ number_format($row['awarded']) }}</div>
                                    <div class="rg-admin-table__meta">{{ $row['share'] }}% of members</div>
                                </div>
                            </div>
                            <div class="rg-admin-table__cell" role="cell">
                                <x-admin.ui.badge :tone="$tones[$row['status']] ?? 'neutral'">{{ $statusLabels[$row['status']] ?? $row['status'] }}</x-admin.ui.badge>
                            </div>
                        </div>
                    @endforeach
                </div>

                <div x-show="shown === 0" x-cloak>
                    <x-admin.ui.empty-state title="No medal matches these filters">
                        Clear the search or pick another collection.
                        <x-slot:action>
                            <x-admin.ui.button variant="secondary" size="sm" x-on:click="clear()">Clear filters</x-admin.ui.button>
                        </x-slot:action>
                    </x-admin.ui.empty-state>
                </div>
            </div>

            <div class="rg-admin-card__footer">
                A medal’s count is the members who have it now, any tier of it; one taken back is not had. Of {{ number_format($members) }} members.
            </div>
        </div>
    </div>

    @if ($collectionsOpen)
        @include('filament.pages.engagement-medals.collections')
    @endif
</div>
