@php
    /*
     * A regional scale in the drawer (RatingScalesEditor): its name, its
     * countries, its options with their words and the bounds dragged over
     * the question's own, whether its words read the same in every language,
     * and, once saved, whether visitors see it. Turned off, it keeps its
     * options as they were: switching it on is all that may change.
     */
    $scale = $drawer['scale'];
    $creating = $drawer['creating'];
    $off = $drawer['off'];
    $drawerId = 'rg-admin-rating-scale-drawer';
    $ruler = ['length' => $length, 'own' => array_column($own, 'label'), 'cast' => $drawer['cast'], 'locked' => $off];
@endphp

<x-admin.ui.drawer
    :id="$drawerId"
    editor
    :title="$creating ? 'New regional scale' : $scale->name"
    :subtitle="$group->label.($creating ? '' : ' · '.number_format($drawer['votes']).' '.\Illuminate\Support\Str::plural('vote', $drawer['votes']))"
    wire:key="rating-scale-drawer-{{ $creating ? 'new' : $scale->id }}"
    x-on:dismiss="$wire.closeScaleDrawer()"
>
    <form id="{{ $drawerId }}-form" class="rg-admin-taxonomy__form" wire:submit="saveScale" novalidate>
        @error('scale')
            <x-admin.ui.inline-notice tone="danger" data-testid="rating-scale-error">{{ $message }}</x-admin.ui.inline-notice>
        @enderror

        @if ($off)
            <x-admin.ui.inline-notice tone="info">
                Turned off: its countries see the question’s own options, and its votes still count by the bounds it has. Switch it on to change it.
            </x-admin.ui.inline-notice>
        @endif

        <x-admin.ui.text-field
            label="Name"
            id="{{ $drawerId }}-name"
            :value="$draftName"
            placeholder="e.g. United States"
            hint="For administrators. Visitors see their own country’s name instead."
            :disabled="$off"
            maxlength="120"
            wire:model.blur="draftName"
        />

        <section class="rg-admin-scales__section" aria-labelledby="{{ $drawerId }}-countries">
            <span class="rg-admin-label" id="{{ $drawerId }}-countries">Countries</span>
            <ul class="rg-admin-scales__chips" aria-label="Countries of the scale">
                @forelse ($draftCountries as $code)
                    <li class="rg-admin-scales__chip" wire:key="scale-country-{{ $code }}">
                        <span aria-hidden="true">{{ \App\Support\Geo\Countries::flag($code) }}</span>
                        {{ \App\Support\Geo\Countries::name($code) }}
                        @unless ($off)
                            <button type="button" class="rg-admin-scales__chip-remove" wire:click="removeCountry('{{ $code }}')" aria-label="Remove {{ \App\Support\Geo\Countries::name($code) }}">
                                <x-admin.ui.icon name="x" :size="12" />
                            </button>
                        @endunless
                    </li>
                @empty
                    <li class="rg-admin-hint">None yet.</li>
                @endforelse
            </ul>
            @unless ($off)
                <x-admin.ui.combobox
                    label="Add a country"
                    id="{{ $drawerId }}-country"
                    :options="$countries"
                    :value="null"
                    search-placeholder="Search countries"
                    empty="No country matches."
                    wire:model.live="countryToAdd"
                />
            @endunless
            <p class="rg-admin-hint">Visitors from these countries see this scale, found by their address. A country is in one switched-on scale of a question; one in another says so.</p>
        </section>

        <section class="rg-admin-scales__section" x-data="rgAdminScaleRuler(@js($ruler))" aria-labelledby="{{ $drawerId }}-options">
            <div class="rg-admin-scales__section-head">
                <div>
                    <span class="rg-admin-label" id="{{ $drawerId }}-options">Options</span>
                    <p class="rg-admin-hint">
                        @if ($drawer['votes'] > 0)
                            Moved bounds move the votes already cast for them. Adding or taking away an option keeps those votes where they were cast.
                        @else
                            From 2 to 15. A new number splits the bounds evenly again.
                        @endif
                    </p>
                </div>
                <x-admin.ui.number-stepper label="Number of options" id="{{ $drawerId }}-count" :value="$draftCount" :min="2" :max="15" :disabled="$off" hide-label wire:model.live.debounce.600ms="draftCount" />
            </div>

            <div class="rg-admin-scales__editor">
                <div class="rg-admin-scales__editor-row">
                    <span class="rg-admin-scales__editor-name">Own options</span>
                    <div class="rg-admin-scales__ruler rg-admin-scales__ruler--thin" aria-hidden="true">
                        @foreach ($own as $index => $option)
                            <span class="rg-admin-scales__segment" style="left: {{ $index / max(1, $length) * 100 }}%; width: {{ 100 / max(1, $length) }}%" title="{{ $option['label'] }}"><span class="rg-admin-scales__segment-label">{{ $option['label'] }}</span></span>
                        @endforeach
                    </div>
                </div>
                <div class="rg-admin-scales__editor-row">
                    <span class="rg-admin-scales__editor-name">{{ $off ? 'This scale' : 'This scale · drag the bars' }}</span>
                    <div class="rg-admin-scales__track" x-ref="track">
                        <div class="rg-admin-scales__ruler">
                            <template x-for="(option, index) in options" :key="index">
                                <span class="rg-admin-scales__segment" :style="segmentStyle(index)"><span class="rg-admin-scales__segment-label" x-text="option.label || (index + 1)"></span></span>
                            </template>
                        </div>
                        <template x-for="(option, index) in options.slice(0, -1)" :key="'handle-' + index">
                            <button
                                type="button"
                                class="rg-admin-scales__handle"
                                :id="'rg-admin-scale-handle-' + index"
                                role="slider"
                                :style="handleStyle(index)"
                                :aria-label="'Bound between options ' + (index + 1) + ' and ' + (index + 2)"
                                :aria-valuenow="to(index)"
                                :aria-valuetext="fixed(to(index), 1) + ' on the question’s own options'"
                                :aria-valuemin="0"
                                :aria-valuemax="length"
                                :disabled="locked"
                                x-on:pointerdown="drag(index, $event)"
                                x-on:keydown.left.prevent="nudge(index, -step)"
                                x-on:keydown.down.prevent="nudge(index, -step)"
                                x-on:keydown.right.prevent="nudge(index, step)"
                                x-on:keydown.up.prevent="nudge(index, step)"
                            ></button>
                        </template>
                    </div>
                </div>
                <div class="rg-admin-scales__editor-row" aria-hidden="true">
                    <span></span>
                    <div class="rg-admin-scales__ticks">
                        <template x-for="tick in ticks" :key="tick"><span :style="'left: ' + (tick / length * 100) + '%'" x-text="tick"></span></template>
                    </div>
                </div>
            </div>

            <div class="rg-admin-scales__section-head">
                <span class="rg-admin-hint">Each handle moves by a tenth of an option; the arrow keys move a focused one.</span>
                <x-admin.ui.button size="sm" icon="columns-2" :disabled="$off" wire:click="splitEvenly">Split evenly</x-admin.ui.button>
            </div>

            <div class="rg-admin-scales__options" role="table" aria-label="Options of the scale">
                <div class="rg-admin-scales__option rg-admin-scales__option--head" role="row">
                    <span role="columnheader">#</span>
                    <span role="columnheader">Label</span>
                    <span role="columnheader">On own options</span>
                    <span role="columnheader">One vote counts as</span>
                </div>
                @foreach ($draftOptions as $index => $option)
                    <div class="rg-admin-scales__option" role="row" wire:key="scale-option-{{ $index }}">
                        <span role="cell" class="rg-admin-scales__option-index">{{ $index + 1 }}</span>
                        <span role="cell">
                            <input
                                type="text"
                                class="rg-admin-input rg-admin-scales__label-input"
                                aria-label="Label of option {{ $index + 1 }}"
                                placeholder="Option {{ $index + 1 }}"
                                maxlength="120"
                                @disabled($off)
                                wire:model="draftOptions.{{ $index }}.label"
                            />
                        </span>
                        <span role="cell" class="rg-admin-scales__option-stretch" x-text="stretch({{ $index }})"></span>
                        <span role="cell" class="rg-admin-table__meta" x-text="sharesOf({{ $index }})"></span>
                    </div>
                @endforeach
            </div>

            <template x-if="effect.length > 0">
                <x-admin.ui.inline-notice tone="warning">
                    <span>Votes already cast in this scale move with the bounds, over every post:</span>
                    <span x-text="effect.join(' · ')"></span>
                </x-admin.ui.inline-notice>
            </template>
        </section>

        <x-admin.ui.switch
            layout="row"
            label="Same in every language"
            id="{{ $drawerId }}-same"
            :checked="$draftSame"
            on-hint="Letters or numbers, like A, B, C or 1, 2, 3: Translation Center skips them."
            off-hint="Words: Translation Center asks for each one in every language."
            :disabled="$off"
            wire:model="draftSame"
        />

        @unless ($creating)
            <x-admin.ui.switch
                layout="row"
                label="Active"
                id="{{ $drawerId }}-active"
                :checked="$draftActive"
                on-hint="Shown to visitors from its countries."
                off-hint="Off: its countries see the question’s own options. Its votes still count."
                wire:model="draftActive"
            />
        @endunless
    </form>

    <x-slot:footer>
        @unless ($creating)
            @if ($drawer['used'])
                <span class="rg-admin-hint">Someone answered in it: turn it off rather than remove it.</span>
            @elseif ($confirmingRemove)
                <x-admin.ui.button variant="danger" wire:click="removeScale">Remove {{ $scale->name }}</x-admin.ui.button>
            @else
                <x-admin.ui.button variant="ghost" icon="trash-2" wire:click="askToRemoveScale">Remove</x-admin.ui.button>
            @endif
        @endunless
        <span class="rg-admin-taxonomy__spacer"></span>
        <x-admin.ui.button x-on:click="dismiss()">Cancel</x-admin.ui.button>
        <x-admin.ui.button variant="primary" type="submit" form="{{ $drawerId }}-form" data-testid="save-rating-scale" wire:loading.attr="disabled" wire:target="saveScale">
            {{ $creating ? 'Add scale' : 'Save scale' }}
        </x-admin.ui.button>
    </x-slot:footer>
</x-admin.ui.drawer>
