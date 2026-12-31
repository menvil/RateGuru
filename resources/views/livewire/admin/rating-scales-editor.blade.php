@php
    /*
     * A question's regional scales (RatingScalesEditor): the scales, the
     * question's own options as the row everyone else sees, the map of how
     * one vote reads in every scale, the question's results over every post
     * in the scale picked, and the drawer a scale is added or changed in.
     * The map and the drawer's ruler are drawn by the browser
     * (resources/js/admin/rating-scales.js, which the panel loads on the
     * group's editor).
     */
    $columns = '--rg-admin-table-columns: minmax(170px, 1.1fr) minmax(190px, 1.4fr) 76px 80px minmax(200px, 1.4fr) 90px 80px; --rg-admin-table-min-width: 980px';
    $resultColumns = '--rg-admin-table-columns: minmax(110px, 1fr) minmax(140px, 2fr) 90px 100px 70px; --rg-admin-table-min-width: 560px';
@endphp

<div class="rg-admin-scales" data-testid="rating-scales">
    <x-admin.ui.card flush>
        <div class="rg-admin-rating-group__options-header">
            <div class="rg-admin-rating-group__options-title">
                <h2 class="rg-admin-card__title">Regional scales</h2>
                <p class="rg-admin-card__description">Optional. Visitors from a scale’s countries see its options instead of the question’s own, and anyone can pick another country’s scale in their settings. Votes from every scale add up to one result.</p>
            </div>
            <x-admin.ui.button size="sm" icon="plus" wire:click="createScale">Add regional scale</x-admin.ui.button>
        </div>

        @if ($rows === [])
            <x-admin.ui.inline-notice tone="info" strip>
                No regional scales: everyone sees the question’s own options, each in their own language.
            </x-admin.ui.inline-notice>
        @else
            <x-admin.ui.inline-notice tone="info" strip>
                The question’s own options are the line every scale lies over: while it has a scale, they can be renamed but not added, removed, switched or reordered.
            </x-admin.ui.inline-notice>
        @endif

        <div class="rg-admin-table__scroll">
            <div class="rg-admin-table__grid" role="table" aria-label="Regional scales of {{ $group->label }}" style="{{ $columns }}">
                <div class="rg-admin-table__row rg-admin-table__row--head" role="row">
                    <div class="rg-admin-table__cell" role="columnheader">Scale</div>
                    <div class="rg-admin-table__cell" role="columnheader">Countries</div>
                    <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="columnheader">Options</div>
                    <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="columnheader">Votes</div>
                    <div class="rg-admin-table__cell" role="columnheader">Translations</div>
                    <div class="rg-admin-table__cell" role="columnheader">Status</div>
                    <div class="rg-admin-table__cell rg-admin-table__cell--end" role="columnheader"><span class="rg-admin-sr-only">Actions</span></div>
                </div>

                @foreach ($rows as $row)
                    <div @class(['rg-admin-table__row', 'rg-admin-scales__row--off' => ! $row['active']]) role="row" wire:key="rating-scale-{{ $row['id'] }}">
                        <div class="rg-admin-table__cell rg-admin-table__cell--padded" role="cell">
                            <div class="rg-admin-table__primary">{{ $row['name'] }}</div>
                            <div class="rg-admin-table__meta">{{ $row['even'] ? 'Split evenly' : 'Bounds moved by hand' }}</div>
                        </div>
                        <div class="rg-admin-table__cell rg-admin-table__meta" role="cell">{{ $row['countries'] }}</div>
                        <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="cell">{{ $row['options'] }}</div>
                        <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="cell">{{ number_format($row['votes']) }}</div>
                        <div class="rg-admin-table__cell rg-admin-table__meta" role="cell">
                            {{ $row['translations']['text'] }}
                            @if ($row['translations']['url'] !== null)
                                <a class="rg-admin-link" href="{{ $row['translations']['url'] }}">Translate →</a>
                            @endif
                        </div>
                        <div class="rg-admin-table__cell" role="cell">
                            <x-admin.ui.badge :tone="$row['active'] ? 'success' : 'neutral'" :dot="$row['active']">{{ $row['active'] ? 'Active' : 'Off' }}</x-admin.ui.badge>
                        </div>
                        <div class="rg-admin-table__cell rg-admin-table__cell--end" role="cell">
                            <x-admin.ui.button size="sm" data-testid="edit-rating-scale-{{ $row['id'] }}" wire:click="editScale({{ $row['id'] }})">
                                Edit<span class="rg-admin-sr-only"> {{ $row['name'] }}</span>
                            </x-admin.ui.button>
                        </div>
                    </div>
                @endforeach

                <div class="rg-admin-table__row rg-admin-scales__row--own" role="row">
                    <div class="rg-admin-table__cell rg-admin-table__cell--padded" role="cell">
                        <div class="rg-admin-table__primary">Everyone else</div>
                        <div class="rg-admin-table__meta">The question’s own options</div>
                    </div>
                    <div class="rg-admin-table__cell rg-admin-table__meta" role="cell">{{ collect($rows)->contains('active', true) ? 'Every other country' : 'Every country' }}</div>
                    <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="cell">{{ $length }}</div>
                    <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="cell">{{ number_format($ownVotes) }}</div>
                    <div class="rg-admin-table__cell rg-admin-table__meta" role="cell">
                        {{ $ownTranslations['text'] }}
                        @if ($ownTranslations['url'] !== null)
                            <a class="rg-admin-link" href="{{ $ownTranslations['url'] }}">Translate →</a>
                        @endif
                    </div>
                    <div class="rg-admin-table__cell" role="cell"><x-admin.ui.badge tone="outline">Always</x-admin.ui.badge></div>
                    <div class="rg-admin-table__cell rg-admin-table__cell--end" role="cell"></div>
                </div>
            </div>
        </div>

        <div class="rg-admin-card__body">
            <x-admin.ui.switch
                layout="row"
                label="Own options read the same in every language"
                id="rg-admin-scales-own-same"
                :checked="$ownSame"
                on-hint="Letters or numbers, like A, B, C: Translation Center skips them."
                off-hint="Words: Translation Center asks for each one in every language."
                wire:model.live="ownSame"
            />
        </div>
    </x-admin.ui.card>

    @if (count($map) > 1)
        <x-admin.ui.card title="Scale map" description="Every scale lies over the same line, from the first of the question’s own options to the last. Pick an option to see how one vote for it counts in every other scale.">
            {{-- Keyed by what it draws: Alpine reads the scales once, so a scale saved, added or turned off draws a new map. --}}
            <div class="rg-admin-scales__map" x-data="rgAdminScaleMap(@js($map), {{ $length }})" wire:key="rating-scale-map-{{ md5(json_encode($map)) }}" data-testid="rating-scale-map">
                <template x-for="row in rows" :key="row.id">
                    <div class="rg-admin-scales__map-row">
                        <div class="rg-admin-scales__map-name"><b x-text="row.name"></b><span x-text="row.options.length + ' options'"></span></div>
                        <div class="rg-admin-scales__ruler" role="group" :aria-label="row.name">
                            <template x-for="(option, index) in row.options" :key="index">
                                <button
                                    type="button"
                                    class="rg-admin-scales__segment"
                                    :class="{ 'rg-admin-scales__segment--picked': isPicked(row, index), 'rg-admin-scales__segment--hit': share(row, option) > 0 }"
                                    :style="segmentStyle(option, share(row, option))"
                                    :title="option.label + ': ' + fixed(option.from, 1) + '–' + fixed(option.to, 1)"
                                    :aria-pressed="isPicked(row, index) ? 'true' : 'false'"
                                    x-on:click="pick(row, index)"
                                >
                                    <span class="rg-admin-scales__segment-label" x-text="option.label"></span>
                                    <span class="rg-admin-scales__segment-share" x-show="share(row, option) > 0" x-text="fixed(share(row, option), 2)"></span>
                                </button>
                            </template>
                        </div>
                    </div>
                </template>
                <div class="rg-admin-scales__map-row" aria-hidden="true">
                    <span></span>
                    <div class="rg-admin-scales__ticks">
                        <template x-for="tick in ticks" :key="tick"><span :style="'left: ' + (tick / length * 100) + '%'" x-text="tick"></span></template>
                    </div>
                </div>
                <div class="rg-admin-scales__caption" aria-live="polite">
                    <div class="rg-admin-scales__caption-title" x-text="'One vote for ' + picked.row.name + ' «' + picked.option.label + '» counts as'"></div>
                    <template x-for="row in others" :key="row.id">
                        <div class="rg-admin-scales__caption-row">
                            <span x-text="row.name"></span>
                            <span x-text="readAs(row)"></span>
                        </div>
                    </template>
                </div>
            </div>
        </x-admin.ui.card>
    @endif

    <x-admin.ui.card flush>
        <div class="rg-admin-rating-group__options-header">
            <div class="rg-admin-rating-group__options-title">
                <h2 class="rg-admin-card__title">Results</h2>
                <p class="rg-admin-card__description">{{ number_format($results['people']) }} {{ \Illuminate\Support\Str::plural('answer', $results['people']) }} over every post, read in the scale picked.</p>
            </div>
            @if (count($results['views']) > 4)
                <x-admin.ui.combobox
                    label="Show results as"
                    id="rg-admin-scales-results-in"
                    :options="collect($results['views'])->map(fn (string $name, string|int $value): array => ['value' => (string) $value, 'label' => $name])->values()->all()"
                    :value="$results['in']"
                    search-placeholder="Search scales"
                    empty="No scale matches."
                    wire:model.live="resultsIn"
                />
            @elseif (count($results['views']) > 1)
                <x-admin.ui.segmented label="Show results as" :options="$results['views']" :value="$results['in']" compact wire:model.live="resultsIn" />
            @endif
        </div>

        <div class="rg-admin-table__scroll">
            <div class="rg-admin-table__grid" role="table" aria-label="Results of {{ $group->label }}" style="{{ $resultColumns }}">
                <div class="rg-admin-table__row rg-admin-table__row--head" role="row">
                    <div class="rg-admin-table__cell" role="columnheader">Option</div>
                    <div class="rg-admin-table__cell" role="columnheader"><span class="rg-admin-sr-only">Share drawn</span></div>
                    <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="columnheader">Exact</div>
                    <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="columnheader">On the site</div>
                    <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="columnheader">Share</div>
                </div>
                @foreach ($results['rows'] as $index => $result)
                    <div class="rg-admin-table__row" role="row" wire:key="rating-result-{{ $results['in'] }}-{{ $index }}">
                        <div class="rg-admin-table__cell rg-admin-table__primary" role="cell">{{ $result['label'] }}</div>
                        <div class="rg-admin-table__cell" role="cell"><span class="rg-admin-scales__bar"><i style="width: {{ $result['bar'] }}%"></i></span></div>
                        <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="cell">{{ number_format($result['exact'], 1) }}</div>
                        <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="cell">{{ number_format($result['count']) }}</div>
                        <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="cell">{{ number_format($result['percent'], 0) }}%</div>
                    </div>
                @endforeach
            </div>
        </div>

        <p class="rg-admin-taxonomy__footer">
            Each answer counts once, one per person on each post. A vote cast in another scale is shared between the options it overlaps, so exact counts have decimals; the site shows whole votes that still add up to the answers given.
            @if ($results['from'] !== [])
                From: {{ collect($results['from'])->map(fn (array $source): string => $source['name'].' '.number_format($source['votes']))->implode(' · ') }}.
            @endif
        </p>
    </x-admin.ui.card>

    @if ($drawer !== null)
        @include('livewire.admin.rating-scales-editor.drawer')
    @endif
</div>
