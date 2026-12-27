@php
    /*
     * Content Studio's sample library (StudioSampleLibrary). The header band
     * with what the library holds and what waits for review; the imports —
     * every file given to it, read by the model, each with where it stands,
     * Review and Discard — read again every few seconds while one is being
     * read; then the filters, in a bar of their own: the search over the
     * text, Kind, Language, Intent and whether the removed samples are
     * shown, read on the server, with how many samples they leave; under
     * them what they choose — the library's statistics, then one card with
     * the table and its pages. Add samples, in the top bar, opens its drawer
     * over the page, and Review an import's. Header and rows share one grid;
     * where the card is narrower than the grid, it scrolls sideways and every
     * column stays (TBL-01).
     */
    $columns = '--rg-admin-table-columns: minmax(300px, 1.6fr) 110px 90px minmax(240px, 1fr) 80px 200px; --rg-admin-table-min-width: 1040px';
    $total = $paginator->total();
@endphp

<div class="rg-admin rg-admin-screen" x-data @if ($polling) wire:poll.{{ \App\Filament\Pages\StudioSampleLibrary::POLL_SECONDS }}s="refreshImports" @endif>
    <section class="rg-admin-page-header" aria-labelledby="rg-admin-studio-samples-title">
        <div class="rg-admin-page-header__text">
            <h1 id="rg-admin-studio-samples-title" class="rg-admin-page-header__title">Sample library</h1>
            <p class="rg-admin-page-header__description">Real titles, descriptions, comments and replies that Content Studio imitates. Upload them from any source; nothing joins the library until you review and save it.</p>
        </div>
        <dl class="rg-admin-stats">
            <div class="rg-admin-stat">
                <dt class="rg-admin-stat__label">In the library</dt>
                <dd class="rg-admin-stat__value">{{ $stats['samples'] }}</dd>
            </div>
            <div class="rg-admin-stat">
                <dt class="rg-admin-stat__label">Languages</dt>
                <dd class="rg-admin-stat__value">{{ $stats['languages'] }}</dd>
            </div>
            <div class="rg-admin-stat">
                <dt class="rg-admin-stat__label">Waiting for review</dt>
                <dd class="rg-admin-stat__value">{{ $stats['waiting'] }}</dd>
            </div>
        </dl>
    </section>

    <div class="rg-admin-screen__body rg-admin-samples">
        @unless ($configured)
            <x-admin.ui.inline-notice tone="warning">
                Reading samples is not configured: no file can be read until Content Studio’s OpenAI integration is switched on. The library itself works as before.
            </x-admin.ui.inline-notice>
        @endunless

        @include('filament.pages.studio-sample-library.imports')

        {{-- The search and filters first: the statistics and the table under them show what they choose. --}}
        <div class="rg-admin-samples__filters">
            <div class="rg-admin-toolbar">
                <x-admin.ui.search-field
                    class="rg-admin-toolbar__search"
                    placeholder="Search the samples’ text"
                    name="q"
                    id="rg-admin-studio-samples-search"
                    :value="$q"
                    wire:model.live.debounce.300ms="q"
                    clearable
                />
                <x-admin.ui.filter-dropdown label="Kind" id="rg-admin-studio-samples-kind" :options="$kinds" :value="$kind" wire:model.live="kind" />
                <x-admin.ui.filter-dropdown label="Language" id="rg-admin-studio-samples-language" :options="$languages" :value="$language" wire:model.live="language" />
                <x-admin.ui.filter-dropdown label="Intent" id="rg-admin-studio-samples-intent" :options="$intents" :value="$intent" wire:model.live="intent" />
                <x-admin.ui.filter-dropdown label="Show" id="rg-admin-studio-samples-show" :options="$shows" :value="$show" wire:model.live="show" />
                @foreach ([['Kind', $kindName, 'kind'], ['Language', $languageName, 'language'], ['Intent', $intentName, 'intent']] as [$label, $name, $property])
                    @if ($name !== null)
                        <span class="rg-admin-filter-chip">
                            {{ $label }}: {{ $name }}
                            <button type="button" class="rg-admin-filter-chip__remove" aria-label="Remove filter {{ $label }}: {{ $name }}" wire:click="$set('{{ $property }}', '')">
                                <x-admin.ui.icon name="x" :size="12" />
                            </button>
                        </span>
                    @endif
                @endforeach
                {{-- Always present, so a screen reader hears the new count while focus stays in the field. --}}
                <span class="rg-admin-toolbar__count" role="status">{{ number_format($total) }} {{ $removed ? 'removed ' : '' }}{{ \Illuminate\Support\Str::plural('sample', $total) }}{{ $filtered ? ($total === 1 ? ' matches' : ' match') : '' }}</span>
            </div>
        </div>

        @if ($statistics !== [])
            @include('filament.pages.studio-sample-library.statistics')
        @endif

        <div class="rg-admin-table">
            @if ($rows !== [])
                <div class="rg-admin-table__scroll">
                    <div class="rg-admin-table__grid" role="table" aria-label="{{ $removed ? 'Samples removed from the library' : 'Samples in the library' }}" style="{{ $columns }}">
                        <div class="rg-admin-table__row rg-admin-table__row--head" role="row">
                            <div class="rg-admin-table__cell" role="columnheader">Sample</div>
                            <div class="rg-admin-table__cell" role="columnheader">Kind</div>
                            <div class="rg-admin-table__cell" role="columnheader">Language</div>
                            <div class="rg-admin-table__cell" role="columnheader">Labels</div>
                            <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="columnheader">Words</div>
                            <div class="rg-admin-table__cell rg-admin-table__cell--end" role="columnheader">Actions</div>
                        </div>

                        @foreach ($rows as $row)
                            @include('filament.pages.studio-sample-library.row', ['row' => $row])
                        @endforeach
                    </div>
                </div>

                <x-admin.ui.pagination :paginator="$paginator" noun="samples" note="newest first" action="goToPage" label="Sample library pages" />
            @elseif ($empty && ! $filtered)
                <x-admin.ui.empty-state icon="files" title="The library is empty">
                    Upload a forum’s JSON, a page, a CSV, text or screenshots with Add samples: the model finds the titles, descriptions, comments and replies in them for you to review.
                    <x-slot:action>
                        <x-admin.ui.button size="sm" variant="primary" icon="plus" wire:click="addSamples">Add samples</x-admin.ui.button>
                    </x-slot:action>
                </x-admin.ui.empty-state>
            @elseif ($removed && ! $filtered)
                <x-admin.ui.empty-state icon="archive" title="No samples removed">
                    A sample removed from the library is listed here, and can be restored.
                </x-admin.ui.empty-state>
            @else
                <x-admin.ui.empty-state icon="search-x" title="No samples match">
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

    @if ($adding)
        @include('filament.pages.studio-sample-library.add')
    @endif

    @if ($review !== null)
        @include('filament.pages.studio-sample-library.review')
    @endif

    @if (($confirmation['what'] ?? null) === 'save')
        <x-admin.ui.confirm-dialog
            id="rg-admin-studio-samples-save"
            icon="save"
            :title="'Save '.number_format($confirmation['ticked']).' '.\Illuminate\Support\Str::plural('sample', $confirmation['ticked']).' to the library?'"
            wire:key="confirm-save-studio-samples-{{ $confirmation['id'] }}"
            x-on:dismiss="$wire.closeConfirmation()"
        >
            <p>The ticked samples join the library, where Content Studio’s generation picks them from. Those the library already has are left out, and the rest of the import is dropped.</p>

            <x-slot:details>
                <div class="rg-admin-dialog-subject">
                    <span class="rg-admin-dialog-subject__icon" aria-hidden="true"><x-admin.ui.icon name="files" :size="16" /></span>
                    <span class="rg-admin-dialog-subject__text">
                        <span class="rg-admin-dialog-subject__title">{{ $confirmation['name'] }}</span>
                        <span class="rg-admin-dialog-subject__meta">{{ number_format($confirmation['ticked']) }} of {{ number_format($confirmation['samples']) }} ticked</span>
                    </span>
                </div>
            </x-slot:details>

            <x-slot:actions>
                <x-admin.ui.button x-on:click="dismiss()" autofocus>Keep reviewing</x-admin.ui.button>
                <x-admin.ui.button variant="primary" icon="save" wire:click="save" wire:loading.attr="disabled">Save to library</x-admin.ui.button>
            </x-slot:actions>
        </x-admin.ui.confirm-dialog>
    @elseif (($confirmation['what'] ?? null) === 'discard')
        <x-admin.ui.confirm-dialog
            id="rg-admin-studio-samples-discard"
            tone="warning"
            icon="trash-2"
            title="Discard this import?"
            wire:key="confirm-discard-studio-samples-{{ $confirmation['id'] }}"
            x-on:dismiss="$wire.closeConfirmation()"
        >
            @if ($confirmation['reading'])
                <p>Reading stops: the parts still to read are never sent, and what was read from it so far is deleted. Nothing of it joins the library.</p>
            @else
                <p>Nothing of it joins the library: what was read from it is deleted. To read the file again, upload it again.</p>
            @endif

            <x-slot:details>
                <div class="rg-admin-dialog-subject">
                    <span class="rg-admin-dialog-subject__icon" aria-hidden="true"><x-admin.ui.icon name="files" :size="16" /></span>
                    <span class="rg-admin-dialog-subject__text">
                        <span class="rg-admin-dialog-subject__title">{{ $confirmation['name'] }}</span>
                        <span class="rg-admin-dialog-subject__meta">{{ number_format($confirmation['samples']) }} {{ \Illuminate\Support\Str::plural('sample', $confirmation['samples']) }} read</span>
                    </span>
                </div>
            </x-slot:details>

            <x-slot:actions>
                <x-admin.ui.button x-on:click="dismiss()" autofocus>Keep it</x-admin.ui.button>
                <x-admin.ui.button variant="primary" icon="trash-2" wire:click="discard" wire:loading.attr="disabled">Discard import</x-admin.ui.button>
            </x-slot:actions>
        </x-admin.ui.confirm-dialog>
    @endif
</div>
