@php
    /*
     * Suggestions (SiteTextSuggestionsPage): the tabs, then one card — the
     * language filter, the table and its pages. Each row says what the line
     * read, what is proposed and why, and who; Waiting decides, Accepted can
     * be taken back or put in a batch, Batches lists the batches to download,
     * History says what became of each. Nothing decided here changes the
     * site: these lines come with a release.
     */
    $columns = '--rg-admin-table-columns: 120px minmax(220px, 1fr) minmax(300px, 1.6fr) minmax(180px, 1fr) 260px; --rg-admin-table-min-width: 1120px';
    $batchColumns = '--rg-admin-table-columns: 140px minmax(200px, 1fr) minmax(240px, 1.4fr) 280px; --rg-admin-table-min-width: 900px';
    $noun = $tab === 'batches' ? 'batch' : 'suggestion';
    $total = $paginator->total();
@endphp

<div class="rg-admin rg-admin-screen" x-data>
    <section class="rg-admin-page-header" aria-labelledby="rg-admin-suggestions-title">
        <div class="rg-admin-page-header__text">
            <h1 id="rg-admin-suggestions-title" class="rg-admin-page-header__title">Suggestions</h1>
            <p class="rg-admin-page-header__description">
                Changes translators suggest to the site’s own texts, and their questions about them. Accepted changes wait for a release; until then the site says what it said.
            </p>
        </div>
    </section>

    <div class="rg-admin-screen__body">
        <x-admin.ui.tabs label="Suggestions by state" :active="$tab" :items="$tabs" />

        <div class="rg-admin-table">
            <div class="rg-admin-toolbar">
                <x-admin.ui.filter-dropdown label="Language" id="rg-admin-suggestions-language" :options="$languages" :value="$language" wire:model.live="language" />
                {{-- Always present, so a screen reader hears the new count. --}}
                <span class="rg-admin-toolbar__count" role="status">{{ number_format($total) }} {{ \Illuminate\Support\Str::plural($noun, $total) }}</span>
                @if ($tab === 'accepted' && $batch !== null)
                    <span class="rg-admin-toolbar__count">In batch #{{ $batch }} · <a href="{{ \App\Filament\Pages\SiteTextSuggestionsPage::getUrl(array_filter(['tab' => 'accepted', 'language' => $language === '' ? null : $language])) }}" x-on:click="if (! ($event.metaKey || $event.ctrlKey || $event.shiftKey || $event.altKey)) { $event.preventDefault(); $wire.$set('batch', '') }" class="rg-admin-link rg-admin-link--quiet">Show every accepted change</a></span>
                @endif
                @if ($tab === 'accepted' && $unbatched > 0)
                    <x-admin.ui.button size="sm" variant="primary" wire:click="makeBatch" wire:loading.attr="disabled" wire:target="makeBatch">
                        Put {{ number_format($unbatched) }} in a batch
                    </x-admin.ui.button>
                @endif
            </div>

            @if ($tab === 'batches')
                {{-- How a batch reaches the site: nothing here changes it by itself; a release does. --}}
                <x-admin.ui.inline-notice tone="info" icon="info" strip>
                    <p class="rg-admin-site-text__steps-title">How a batch reaches the site</p>
                    <p>The site reads its texts from the files of its release, so a batch changes nothing by itself: the server never reads the file. A developer applies it to <code>lang/</code>, and the next release brings it.</p>
                    <ol class="rg-admin-site-text__steps">
                        <li>On the Accepted tab, put the accepted changes in a batch, then download its file here, just before applying it. Never apply a copy kept from before.</li>
                        <li>On a checkout of the latest develop, see what it would do: <code>php artisan rateguru:translations:apply-reviews &lt;file&gt; --check</code>. Then apply it without <code>--check</code>. A line is changed only while it reads what it read when the change was accepted; one changed since is reported and left as it is.</li>
                        <li>If the batch changes English, translate those lines again in every other language, run <code>php artisan rateguru:translations:confirm-english</code>, and commit the record it writes.</li>
                        <li>Read <code>git diff lang/</code>, commit <code>lang/</code> — never the file, which holds the translators’ reasons — and open a pull request to develop.</li>
                        <li>Once a release with it is deployed, each change the release reads as it was accepted — over the same English — is shown as On the site within the hour, and its translator is told. One whose English changed since stays on the Accepted tab, which says so: look at it again there against the English now.</li>
                        <li>From then on History can revert a change that replaced a text, as long as it is the line’s latest change on the site, the site still reads the line and its English as that change left them, nothing else waits for the line, and the text it replaced would still be accepted for the line today — not one whose placeholders or number of forms the line no longer takes. A later release that changed the line or its English takes Revert away. One that added a missing line cannot be reverted there. Revert does not change the site by itself: it makes a change back, which goes through a batch and a release like any other.</li>
                    </ol>
                </x-admin.ui.inline-notice>
            @endif

            @if ($rows !== [] && $tab === 'batches')
                <div class="rg-admin-table__scroll">
                    <div class="rg-admin-table__grid" role="table" aria-label="Batches" style="{{ $batchColumns }}">
                        <div class="rg-admin-table__row rg-admin-table__row--head" role="row">
                            <div class="rg-admin-table__cell" role="columnheader">Batch</div>
                            <div class="rg-admin-table__cell" role="columnheader">Made</div>
                            <div class="rg-admin-table__cell" role="columnheader">Changes</div>
                            <div class="rg-admin-table__cell rg-admin-table__cell--end" role="columnheader">The file</div>
                        </div>

                        @foreach ($rows as $row)
                            <div class="rg-admin-table__row" role="row" wire:key="batch-{{ $row['id'] }}" data-batch="{{ $row['id'] }}">
                                <div class="rg-admin-table__cell" role="cell"><span class="rg-admin-site-text__key">#{{ $row['id'] }}</span></div>
                                <div class="rg-admin-table__cell" role="cell">
                                    <span>{{ $row['when'] }}</span>
                                    <span class="rg-admin-table__meta">by {{ $row['by'] ?? 'an administrator' }}</span>
                                </div>
                                <div class="rg-admin-table__cell" role="cell">
                                    <span>{{ number_format($row['changes']) }} {{ \Illuminate\Support\Str::plural('change', $row['changes']) }}{{ $row['live'] > 0 ? ' · '.number_format($row['live']).' on the site' : '' }}</span>
                                    <span class="rg-admin-table__meta">{{ $row['languages'] }}</span>
                                    <a href="{{ $row['showUrl'] }}" class="rg-admin-link rg-admin-link--quiet">Show its changes<span class="rg-admin-sr-only">: batch #{{ $row['id'] }}</span></a>
                                </div>
                                <div class="rg-admin-table__cell rg-admin-table__cell--end" role="cell">
                                    <x-admin.ui.button size="sm" variant="primary" icon="download" wire:click="download({{ $row['id'] }})">Download<span class="rg-admin-sr-only">: batch #{{ $row['id'] }}</span></x-admin.ui.button>
                                    <span class="rg-admin-table__meta">Made again from the batch on every download</span>
                                </div>
                            </div>
                        @endforeach
                    </div>
                </div>

                <x-admin.ui.pagination :paginator="$paginator" noun="batches" note="newest first" action="goToPage" label="Batches pages" />
            @elseif ($rows !== [])
                <div class="rg-admin-table__scroll">
                    <div class="rg-admin-table__grid" role="table" aria-label="Suggestions" style="{{ $columns }}">
                        <div class="rg-admin-table__row rg-admin-table__row--head" role="row">
                            <div class="rg-admin-table__cell" role="columnheader">Language</div>
                            <div class="rg-admin-table__cell" role="columnheader">Text</div>
                            <div class="rg-admin-table__cell" role="columnheader">Now → suggested, or the question</div>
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
                <x-admin.ui.empty-state icon="check" tone="success" title="{{ ['waiting' => 'Nothing waiting', 'accepted' => 'Nothing waiting for a release', 'batches' => 'No batch yet', 'history' => 'Nothing decided yet'][$tab] }}">
                    {{ ['waiting' => 'When a translator suggests a change to a site text, it waits here for you.', 'accepted' => 'Suggestions you accept wait here until a release brings them.', 'batches' => 'Put accepted changes in a batch to download them as the file a release is made from.', 'history' => 'Rejected, withdrawn and closed suggestions are kept here.'][$tab] }}
                </x-admin.ui.empty-state>
            @endif
        </div>
    </div>
</div>
