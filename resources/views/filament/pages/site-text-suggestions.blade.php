@php
    /*
     * Suggestions (SiteTextSuggestionsPage): the tabs, then one card — the
     * language filter, the table and its pages. Each row says what the line
     * read, what is proposed and why, and who; Waiting decides, Accepted can
     * be taken back, History says what became of each. Nothing decided here
     * changes the site: these lines come with a release.
     */
    $columns = '--rg-admin-table-columns: 120px minmax(220px, 1fr) minmax(300px, 1.6fr) minmax(180px, 1fr) 260px; --rg-admin-table-min-width: 1120px';
    $total = $paginator->total();
@endphp

<div class="rg-admin rg-admin-screen" x-data>
    <section class="rg-admin-page-header" aria-labelledby="rg-admin-suggestions-title">
        <div class="rg-admin-page-header__text">
            <h1 id="rg-admin-suggestions-title" class="rg-admin-page-header__title">Suggestions</h1>
            <p class="rg-admin-page-header__description">
                Changes translators suggest to the site’s own texts. Accepted ones wait for a release; until then the site says what it said.
            </p>
        </div>
    </section>

    <div class="rg-admin-screen__body">
        <x-admin.ui.tabs label="Suggestions by state" :active="$tab" :items="$tabs" />

        <div class="rg-admin-table">
            <div class="rg-admin-toolbar">
                <x-admin.ui.filter-dropdown label="Language" id="rg-admin-suggestions-language" :options="$languages" :value="$language" wire:model.live="language" />
                {{-- Always present, so a screen reader hears the new count. --}}
                <span class="rg-admin-toolbar__count" role="status">{{ number_format($total) }} {{ \Illuminate\Support\Str::plural('suggestion', $total) }}</span>
            </div>

            @if ($rows !== [])
                <div class="rg-admin-table__scroll">
                    <div class="rg-admin-table__grid" role="table" aria-label="Suggestions" style="{{ $columns }}">
                        <div class="rg-admin-table__row rg-admin-table__row--head" role="row">
                            <div class="rg-admin-table__cell" role="columnheader">Language</div>
                            <div class="rg-admin-table__cell" role="columnheader">Text</div>
                            <div class="rg-admin-table__cell" role="columnheader">Now → suggested</div>
                            <div class="rg-admin-table__cell" role="columnheader">Why · by</div>
                            <div class="rg-admin-table__cell rg-admin-table__cell--end" role="columnheader">{{ $tab === 'history' ? 'What became of it' : 'Decide' }}</div>
                        </div>

                        @foreach ($rows as $row)
                            @include('filament.pages.site-text-suggestions.row', ['row' => $row, 'tab' => $tab])
                        @endforeach
                    </div>
                </div>

                <x-admin.ui.pagination :paginator="$paginator" noun="suggestions" note="newest first" action="goToPage" label="Suggestions pages" />
            @else
                <x-admin.ui.empty-state icon="check" tone="success" title="{{ ['waiting' => 'Nothing waiting', 'accepted' => 'Nothing waiting for a release', 'history' => 'Nothing decided yet'][$tab] }}">
                    {{ ['waiting' => 'When a translator suggests a change to a site text, it waits here for you.', 'accepted' => 'Suggestions you accept wait here until a release brings them.', 'history' => 'Rejected, withdrawn and closed suggestions are kept here.'][$tab] }}
                </x-admin.ui.empty-state>
            @endif
        </div>
    </div>
</div>
