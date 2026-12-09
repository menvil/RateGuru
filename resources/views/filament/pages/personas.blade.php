@php
    /*
     * The Personas (ListPersonas), the last tab of the Users area. The header
     * band with what can be counted now; the Users area's tabs, Personas
     * chosen; one card: the search over the username, the names and the
     * language codes, Status and Language, read on the server; the table and
     * its pages. Header and rows share one grid; where the card is narrower
     * than the grid, the card scrolls sideways and every column stays
     * (TBL-01). A Persona is made and edited in the drawer over the list
     * (PersonaEditor).
     */
    $columns = '--rg-admin-table-columns: minmax(220px, 1fr) 120px 130px 80px 90px 80px 150px 150px; --rg-admin-table-min-width: 1020px';
    $total = $paginator->total();
@endphp

<div class="rg-admin rg-admin-screen" x-data>
    @include('filament.pages.editor.script')

    <section class="rg-admin-page-header" aria-labelledby="rg-admin-personas-title">
        <div class="rg-admin-page-header__text">
            <h1 id="rg-admin-personas-title" class="rg-admin-page-header__title">Personas</h1>
            <p class="rg-admin-page-header__description">
                Accounts run by Content Studio, each writing in its own languages. They never sign in, are not counted as users, and their status changes only through moderation in Users.
            </p>
        </div>
        <dl class="rg-admin-stats">
            <div class="rg-admin-stat">
                <dt class="rg-admin-stat__label">Total</dt>
                <dd class="rg-admin-stat__value">{{ $stats['total'] }}</dd>
            </div>
            <div class="rg-admin-stat">
                <dt class="rg-admin-stat__label">Languages covered</dt>
                <dd class="rg-admin-stat__value">{{ $stats['languages'] }}</dd>
            </div>
            <div class="rg-admin-stat">
                <dt class="rg-admin-stat__label">Active today</dt>
                <dd class="rg-admin-stat__value">{{ $stats['activeToday'] }}</dd>
            </div>
        </dl>
    </section>

    <div class="rg-admin-screen__body">
        <x-admin.ui.tabs label="Users by status" active="personas" :items="$tabs" />

        <div class="rg-admin-table">
            <div class="rg-admin-toolbar">
                <x-admin.ui.search-field
                    class="rg-admin-toolbar__search"
                    placeholder="Search username, name or language"
                    name="q"
                    id="rg-admin-personas-search"
                    :value="$q"
                    wire:model.live.debounce.300ms="q"
                    clearable
                />
                <x-admin.ui.filter-dropdown label="Status" id="rg-admin-personas-status" :options="$statuses" :value="$status" wire:model.live="status" />
                <x-admin.ui.filter-dropdown label="Language" id="rg-admin-personas-language" :options="$languageOptions" :value="$language" wire:model.live="language" />
                @if ($statusName !== null)
                    <span class="rg-admin-filter-chip">
                        Status: {{ $statusName }}
                        <button type="button" class="rg-admin-filter-chip__remove" aria-label="Remove filter Status: {{ $statusName }}" wire:click="$set('status', '')">
                            <x-admin.ui.icon name="x" :size="12" />
                        </button>
                    </span>
                @endif
                @if ($languageName !== null)
                    <span class="rg-admin-filter-chip">
                        Language: {{ $languageName }}
                        <button type="button" class="rg-admin-filter-chip__remove" aria-label="Remove filter Language: {{ $languageName }}" wire:click="$set('language', '')">
                            <x-admin.ui.icon name="x" :size="12" />
                        </button>
                    </span>
                @endif
                {{-- Always present, so a screen reader hears the new count while focus stays in the field. --}}
                <span class="rg-admin-toolbar__count" role="status">{{ number_format($total) }} {{ \Illuminate\Support\Str::plural('persona', $total) }}{{ $filtered ? ' match' : '' }}</span>
            </div>

            @if ($rows !== [])
                <div class="rg-admin-table__scroll">
                    <div class="rg-admin-table__grid" role="table" aria-label="Personas" style="{{ $columns }}">
                        <div class="rg-admin-table__row rg-admin-table__row--head" role="row">
                            <div class="rg-admin-table__cell" role="columnheader">Persona</div>
                            <div class="rg-admin-table__cell" role="columnheader">Languages</div>
                            <div class="rg-admin-table__cell" role="columnheader">Status</div>
                            <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="columnheader">Posts</div>
                            <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="columnheader">Comments</div>
                            <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="columnheader">Votes</div>
                            <div class="rg-admin-table__cell" role="columnheader">Last active</div>
                            <div class="rg-admin-table__cell rg-admin-table__cell--end" role="columnheader">Actions</div>
                        </div>

                        @foreach ($rows as $row)
                            @include('filament.pages.personas.row', ['row' => $row])
                        @endforeach
                    </div>
                </div>

                <x-admin.ui.pagination :paginator="$paginator" noun="personas" note="newest first" action="goToPage" label="Personas pages" />
            @elseif ($empty && ! $filtered)
                <x-admin.ui.empty-state icon="bot" title="No personas yet">
                    A persona is an account that Content Studio runs, writing in its own languages. Create the first one, or import a set.
                    <x-slot:action>
                        <x-admin.ui.button size="sm" variant="primary" icon="plus" wire:click="createPersona">Create persona</x-admin.ui.button>
                    </x-slot:action>
                </x-admin.ui.empty-state>
            @else
                <x-admin.ui.empty-state icon="search-x" title="No personas match">
                    Try a different search, or remove the filters.
                    @if ($filtered)
                        <x-slot:action>
                            <x-admin.ui.button size="sm" wire:click="clearFilters">Clear filters</x-admin.ui.button>
                        </x-slot:action>
                    @endif
                </x-admin.ui.empty-state>
            @endif
        </div>
    </div>

    {{-- The editor, over the list: drawn afresh for each Persona it opens on. --}}
    @if ($editing !== '')
        <livewire:admin.persona-editor :persona-id="$editing === 'new' ? 0 : (int) $editing" :key="'persona-editor-'.$editing" />
    @endif
</div>
