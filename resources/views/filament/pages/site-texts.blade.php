@php
    /*
     * Translation Center's second list (SiteTextsPage): one target language,
     * every line of the site's own text, English beside the language's text —
     * the texts themselves read only, each marked checked or not. Every line
     * comes from the server once per target language, as data; the browser
     * searches and filters all of them, draws one page of rows at a time and
     * opens one line's context (filament.pages.site-texts.script). The whole
     * screen is keyed by the target language, so choosing another one draws
     * it afresh.
     */
@endphp

<div class="rg-admin rg-admin-screen">
    @include('filament.pages.site-texts.script')

    @if ($target === null)
        <section class="rg-admin-page-header" aria-labelledby="rg-admin-site-texts-title">
            <div class="rg-admin-page-header__text">
                <h1 id="rg-admin-site-texts-title" class="rg-admin-page-header__title">Translation Center</h1>
                <p class="rg-admin-page-header__description">The site’s own texts in every installed language.</p>
            </div>
        </section>

        <div class="rg-admin-screen__body">
            <div class="rg-admin-card">
                <x-admin.ui.empty-state icon="languages" title="No language to show">
                    Only English is installed, and English is the reference every language is translated from. A release that installs another language adds it here.
                </x-admin.ui.empty-state>
            </div>
        </div>
    @else
        <div
            wire:key="rg-admin-site-texts-{{ $target['code'] }}"
            class="rg-admin-translation-center rg-admin-site-texts"
            x-data="rgAdminSiteTexts(@js($client))"
            x-bind:aria-busy="switching ? 'true' : 'false'"
        >
            {{-- Every line, read once as the screen starts: plain data, its markup escaped by JSON_HEX_TAG. --}}
            <script type="application/json" data-site-texts>{!! json_encode($lines, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_THROW_ON_ERROR) !!}</script>

            <section class="rg-admin-page-header rg-admin-translation-center__header" aria-labelledby="rg-admin-site-texts-title">
                <h1 id="rg-admin-site-texts-title" class="rg-admin-sr-only">Translation Center · Site texts</h1>

                <x-admin.ui.combobox
                    id="rg-admin-site-texts-target"
                    class="rg-admin-translation-center__target"
                    label="Target language"
                    :options="$options"
                    :value="$target['code']"
                    :search-placeholder="'Search '.count($options).' target '.\Illuminate\Support\Str::plural('language', count($options))"
                    empty="No installed language matches."
                    x-on:choose="$event.preventDefault(); chooseTarget($event.detail.value)"
                />

                {{-- The language's figures, whatever the filters show; the checks counted again as they are made. --}}
                <dl class="rg-admin-stats rg-admin-translation-center__stats">
                    <div class="rg-admin-stat">
                        <dt class="rg-admin-stat__label">Site texts</dt>
                        <dd class="rg-admin-stat__value">{{ number_format($stats['total']) }}</dd>
                    </div>
                    <div class="rg-admin-stat">
                        <dt class="rg-admin-stat__label">Reviewed</dt>
                        <dd class="rg-admin-stat__value" x-text="figure(count('reviewed'))">{{ number_format($stats['reviewed']) }}</dd>
                    </div>
                    <div class="rg-admin-stat">
                        <dt class="rg-admin-stat__label">Not reviewed</dt>
                        <dd class="rg-admin-stat__value" x-text="figure(count('unreviewed'))">{{ number_format($stats['unreviewed']) }}</dd>
                    </div>
                    <div class="rg-admin-stat rg-admin-translation-center__outdated">
                        <dt class="rg-admin-stat__label">Changed since review</dt>
                        <dd class="rg-admin-stat__value" x-text="figure(count('changed'))">{{ number_format($stats['changed']) }}</dd>
                    </div>
                    <div class="rg-admin-stat">
                        <dt class="rg-admin-stat__label">Same as English</dt>
                        <dd class="rg-admin-stat__value">{{ number_format($stats['same']) }}</dd>
                    </div>
                    {{-- Only a broken release lacks a line, as the tests hold every language to English: drawn only then. --}}
                    @if ($stats['missing'] > 0)
                        <div class="rg-admin-stat rg-admin-translation-center__outdated">
                            <dt class="rg-admin-stat__label">Missing</dt>
                            <dd class="rg-admin-stat__value">{{ number_format($stats['missing']) }}</dd>
                        </div>
                    @endif
                </dl>
            </section>

            <div class="rg-admin-screen__body">
                <x-admin.ui.tabs label="What to translate" active="site" :items="$tabs" />

                <div class="rg-admin-table rg-admin-translation-center__card">
                    <div class="rg-admin-toolbar">
                        <x-admin.ui.search-field
                            class="rg-admin-toolbar__search"
                            placeholder="Search key, English or translation"
                            name="q"
                            id="rg-admin-site-texts-search"
                            :value="$filters['query']"
                            clearable
                            x-model="query"
                        />
                        <x-admin.ui.filter-dropdown
                            id="rg-admin-site-texts-area"
                            label="Area"
                            :options="$areas"
                            :value="$filters['area']"
                            x-model="area"
                        />
                        <x-admin.ui.segmented
                            label="Show"
                            :options="['unreviewed' => 'Not reviewed', 'changed' => 'Changed', 'reviewed' => 'Reviewed', 'all' => 'All']"
                            :value="$filters['mode']"
                            x-model="mode"
                        />
                        {{-- Always present, so a screen reader hears the new count while focus stays in the field. --}}
                        <span class="rg-admin-toolbar__count" role="status" x-text="resultText">{{ number_format(count($lines)) }} of {{ number_format(count($lines)) }} texts</span>
                        {{-- What an AI draft is doing, said as it happens. --}}
                        <span class="rg-admin-sr-only" role="status" aria-live="polite" x-text="announcement"></span>
                    </div>

                    <x-admin.ui.inline-notice tone="info" icon="info" strip>
                        The site reads these texts from the files of its current release, in every installed language, enabled or not. They are shown here to be checked; they change with the next release.
                    </x-admin.ui.inline-notice>

                    {{-- A form left open on a line another page holds: what is typed in it is kept, and one press shows it again. --}}
                    <div data-strip="open-form" x-cloak x-show="openElsewhere !== null">
                        <x-admin.ui.inline-notice tone="info" icon="pencil" strip>
                            <span x-text="openElsewhereText"></span>
                            <x-slot:actions>
                                <x-admin.ui.button variant="secondary" size="sm" x-on:click="showOpenForm()">Show it</x-admin.ui.button>
                            </x-slot:actions>
                        </x-admin.ui.inline-notice>
                    </div>

                    {{-- One page of the lines the filters show, drawn by the browser from the data above. --}}
                    <div class="rg-admin-translation-center__grid" role="table" aria-label="{{ $target['label'] }} site texts" x-ref="grid">
                        <div class="rg-admin-translation-row rg-admin-translation-row--head" role="row">
                            <div class="rg-admin-translation-row__cell" role="columnheader">Text</div>
                            <div class="rg-admin-translation-row__cell" role="columnheader">English · reference</div>
                            <div class="rg-admin-translation-row__cell" role="columnheader"><span><x-admin.lang :code="$target['code']">{{ $target['native'] }}</x-admin.lang> · {{ $target['code'] }}</span></div>
                        </div>

                        <template x-for="text in pageTexts" x-bind:key="text.key">
                            @include('filament.pages.site-texts.row', ['target' => $target, 'suggestionsUrl' => $client['suggestionsUrl']])
                        </template>
                    </div>

                    <div x-cloak x-show="shown > 0" x-ref="footer">
                        <x-admin.ui.pagination client="paging" action="goToPage" noun="texts" label="Site texts pages" />
                    </div>

                    {{-- Done only when nothing is left in either list; one empty list says where the rest is. --}}
                    <div x-cloak x-show="shown === 0 && (mode === 'unreviewed' || mode === 'changed') && query.trim() === '' && area === '' && count('unreviewed') === 0 && count('changed') === 0">
                        <x-admin.ui.empty-state icon="check" tone="success" title="Nothing left to check here">
                            Every {{ $target['label'] }} text has been checked on the English and the text it has now.
                        </x-admin.ui.empty-state>
                    </div>
                    <div x-cloak x-show="shown === 0 && mode === 'reviewed' && query.trim() === '' && area === '' && count('changed') === 0">
                        <x-admin.ui.empty-state icon="check" title="Nothing checked yet">
                            No {{ $target['label'] }} text has been checked yet. A text marked Looks right is listed here, with who checked it and when.
                        </x-admin.ui.empty-state>
                    </div>
                    <div x-cloak x-show="shown === 0 && mode === 'reviewed' && query.trim() === '' && area === '' && count('changed') > 0">
                        <x-admin.ui.empty-state icon="check" title="Nothing in this view">
                            Every checked text has changed since it was checked: see Changed since review.
                        </x-admin.ui.empty-state>
                    </div>
                    <div x-cloak x-show="shown === 0 && (mode === 'unreviewed' || mode === 'changed') && query.trim() === '' && area === '' && (count('unreviewed') > 0 || count('changed') > 0)">
                        <x-admin.ui.empty-state icon="check" title="Nothing in this view">
                            <span x-text="mode === 'unreviewed' ? 'Every line has been checked once. Some changed since: see Changed since review.' : 'No checked line has changed since. Some are still to be checked: see Not reviewed.'"></span>
                        </x-admin.ui.empty-state>
                    </div>
                    <div x-cloak x-show="shown === 0 && ! (mode !== 'all' && query.trim() === '' && area === '')">
                        <x-admin.ui.empty-state title="No texts match these filters">
                            Try a different search or area, or show all texts.
                            <x-slot:action>
                                <x-admin.ui.button size="sm" x-on:click="clearFilters()">Clear filters</x-admin.ui.button>
                            </x-slot:action>
                        </x-admin.ui.empty-state>
                    </div>

                    <div class="rg-admin-translation-center__footer">
                        The project’s own content — categories, tags, pages, settings — is translated under Project content.
                    </div>
                </div>
            </div>

            @include('filament.pages.site-texts.context')
        </div>
    @endif
</div>
