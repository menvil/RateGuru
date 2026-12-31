{{--
    One unit (DOM-01), drawn by the browser for each row the filters show
    (x-for over drawn, `unit` the unit's id, `index` its place in the list):
    what it is, its English reference, and the target field — the field level
    with the English text, and under it, as the length is under the English
    text, its count, its state and note, and the actions. The state badge is
    decided in one place, the browser's state(): Saved is success with the
    live dot, Missing is warning, AI suggestion · not saved is info with its
    dot on an info-tinted field and cell, Edited · not saved is outline with
    the field's gray-400 border, English changed is warning: a stored
    translation made from English the unit no longer has.

    An outdated row shows, under the English, the English its translation
    was made from, until it is saved; the translation stays stored, and what
    visitors see, meanwhile. It can be saved as it is: kept for the new
    English, it is current again.

    The field is a single-line input or a textarea, as the content's own
    editor has it, written the target language's way — right to left for
    Hebrew, Arabic or Urdu, while the screen around it stays left to right —
    and is bound to the browser's draft only: typing sends nothing, and
    nothing is stored until Save. AI translate (on a missing row), Suggest
    alternative (on a saved one, whose saved version stays stored until Save)
    and Regenerate (on an AI suggestion) ask for a suggestion for this row
    alone; while one is on its way the field is read-only and the row's
    actions wait, and the rest of the screen stays usable.

    The row keeps nothing of its own: everything it shows is the unit's data
    or the screen's, so a row drawn again — after a search, say — shows the
    unit exactly as it was left. Only the target language is the server's
    here, the same for every row.
--}}
@php
    $placeholder = 'Missing · type a translation or use AI translate';
    $describedBy = "units[unit].dom + '-note ' + units[unit].dom + '-counter ' + units[unit].dom + '-bulk'";
@endphp
<div
    class="rg-admin-translation-row"
    role="row"
    x-bind:id="units[unit].dom"
    x-bind:data-unit="unit"
    x-bind:aria-rowindex="index + 2"
    x-bind:class="{ 'rg-admin-translation-row--linked': linked === unit, 'rg-admin-translation-row--outdated': state(unit) === 'outdated' }"
>
    <div class="rg-admin-translation-row__cell rg-admin-translation-row__item" role="cell">
        <x-admin.ui.badge tone="outline" x-text="sectionLabel(unit)" />
        <div class="rg-admin-translation-row__entity" x-text="units[unit].entity"></div>
        <template x-if="units[unit].field !== null">
            <div class="rg-admin-translation-row__field" x-text="units[unit].field"></div>
        </template>
        <div class="rg-admin-translation-row__key" x-text="units[unit].key"></div>
        <ul class="rg-admin-translation-row__chips" aria-label="Constraints">
            <li class="rg-admin-constraint-chip" x-text="'Max ' + figure(units[unit].max)"></li>
            <li class="rg-admin-constraint-chip" x-text="units[unit].multiline ? 'Multiline' : 'Single line'"></li>
            <template x-for="(token, place) in units[unit].placeholders" x-bind:key="place">
                <li class="rg-admin-constraint-chip rg-admin-constraint-chip--placeholder" x-text="token"></li>
            </template>
        </ul>
        <button type="button" class="rg-admin-translation-row__context" x-on:click="openContext(unit)">
            <x-admin.ui.icon name="info" :size="14" />
            Context<span class="rg-admin-sr-only" x-text="': ' + units[unit].name"></span>
        </button>
    </div>

    <div class="rg-admin-translation-row__cell" role="cell">
        <span class="rg-admin-translation-row__cell-label">English · reference</span>
        {{-- A long text scrolls in its box, which takes focus so the keyboard can scroll it too. --}}
        <div
            class="rg-admin-translation-row__source"
            lang="en"
            x-bind:class="{ 'rg-admin-translation-row__source--long': units[unit].multiline }"
            x-bind:tabindex="units[unit].multiline ? 0 : null"
            x-bind:role="units[unit].multiline ? 'region' : null"
            x-bind:aria-label="units[unit].multiline ? 'English text of ' + units[unit].name : null"
            x-text="units[unit].reference"
        ></div>
        <div class="rg-admin-translation-row__meta">
            <span x-text="characters(unit)"></span>
            @if ($editsSources)
                <template x-if="units[unit].sourceUrl !== null">
                    <a x-bind:href="units[unit].sourceUrl" class="rg-admin-link rg-admin-link--quiet rg-admin-translation-row__source-link">
                        Edit source<span class="rg-admin-sr-only" x-text="': ' + units[unit].name"></span>
                        <x-admin.ui.icon name="arrow-up-right" :size="12" />
                    </a>
                </template>
            @endif
        </div>
        {{-- What changed in the English the stored translation was made from, until the row is saved and it is current again. --}}
        <template x-if="units[unit].change !== null">
            <div class="rg-admin-translation-row__previous" x-show="units[unit].outdated">
                <span class="rg-admin-translation-row__previous-label">Changed since it was translated</span>
                <div class="rg-admin-translation-row__previous-change" x-html="units[unit].change"></div>
                <template x-if="units[unit].previous !== null">
                    <details class="rg-admin-translation-row__previous-full">
                        <summary>The old English in full</summary>
                        <div class="rg-admin-translation-row__previous-text" lang="en" tabindex="0" role="region" x-bind:aria-label="'English the translation of ' + units[unit].name + ' was made from'" x-text="units[unit].previous"></div>
                    </details>
                </template>
            </div>
        </template>
    </div>

    <div
        class="rg-admin-translation-row__cell rg-admin-translation-row__target"
        role="cell"
        x-bind:aria-busy="waiting(unit) ? 'true' : 'false'"
        x-bind:class="{ 'rg-admin-translation-row__target--generated': state(unit) === 'ai' }"
    >
        <span class="rg-admin-translation-row__cell-label"><x-admin.lang :code="$target['code']">{{ $target['native'] }}</x-admin.lang> · {{ $target['code'] }}</span>
        <label class="rg-admin-sr-only" x-bind:for="units[unit].dom + '-field'" x-text="label + ' translation of ' + units[unit].name"></label>
        {{-- The field first, level with the English text beside it; its state and count sit under it. --}}
        <template x-if="units[unit].multiline">
            <textarea
                lang="{{ $target['code'] }}"
                dir="{{ $target['direction'] }}"
                placeholder="{{ $placeholder }}"
                class="rg-admin-textarea rg-admin-textarea--compact rg-admin-translation-row__field-control"
                x-bind:id="units[unit].dom + '-field'"
                x-bind:rows="units[unit].rows"
                x-model="units[unit].value"
                x-on:input="edited(unit)"
                x-bind:readonly="held(unit)"
                x-bind:class="{ 'rg-admin-textarea--changed': state(unit) === 'edited', 'rg-admin-textarea--info': state(unit) === 'ai', 'rg-admin-textarea--invalid': error(unit) !== null }"
                x-bind:aria-invalid="error(unit) !== null ? 'true' : false"
                x-bind:aria-describedby="error(unit) !== null ? {{ $describedBy }} + ' ' + units[unit].dom + '-error' : {{ $describedBy }}"
            ></textarea>
        </template>
        <template x-if="! units[unit].multiline">
            <div
                class="rg-admin-input rg-admin-translation-row__field-control"
                x-bind:class="{ 'rg-admin-input--changed': state(unit) === 'edited', 'rg-admin-input--info': state(unit) === 'ai', 'rg-admin-input--invalid': error(unit) !== null }"
            >
                <input
                    type="text"
                    lang="{{ $target['code'] }}"
                    dir="{{ $target['direction'] }}"
                    placeholder="{{ $placeholder }}"
                    autocomplete="off"
                    class="rg-admin-input__control"
                    x-bind:id="units[unit].dom + '-field'"
                    x-model="units[unit].value"
                    x-on:input="edited(unit)"
                    x-bind:readonly="held(unit)"
                    x-bind:aria-invalid="error(unit) !== null ? 'true' : false"
                    x-bind:aria-describedby="error(unit) !== null ? {{ $describedBy }} + ' ' + units[unit].dom + '-error' : {{ $describedBy }}"
                />
            </div>
        </template>

        <p class="rg-admin-error rg-admin-translation-row__error" x-bind:id="units[unit].dom + '-error'" x-show="error(unit) !== null">
            <x-admin.ui.icon name="circle-alert" :size="12" />
            <span x-text="error(unit)"></span>
        </p>

        {{-- A creative name's other versions from its last suggestion: one click puts it in the field. --}}
        <div class="rg-admin-translation-row__variants" x-show="units[unit].variants.length > 1" role="group" x-bind:aria-label="'Other versions of ' + units[unit].name">
            <span class="rg-admin-translation-row__variants-label">Versions</span>
            <template x-for="version in units[unit].variants" x-bind:key="version">
                <button
                    type="button"
                    class="rg-admin-translation-row__variant"
                    lang="{{ $target['code'] }}"
                    dir="{{ $target['direction'] }}"
                    x-bind:aria-pressed="units[unit].value === version ? 'true' : 'false'"
                    x-bind:disabled="held(unit)"
                    x-on:click="pick(unit, version)"
                    x-text="version"
                ></button>
            </template>
        </div>

        {{-- Why background generation has no suggestion here, or one too old to show: information, never a field error. --}}
        <p class="rg-admin-translation-row__bulk-issue" x-bind:id="units[unit].dom + '-bulk'" x-show="units[unit].bulkIssue !== null">
            <x-admin.ui.icon name="info" :size="12" />
            <span x-text="units[unit].bulkIssue"></span>
        </p>

        {{--
            Under the field, as the length is under the English text: the count, the state and its note,
            and the actions on the same line. A note too long to follow its badge moves whole onto the
            next line, starting under the badge, so it never pushes the actions aside.
        --}}
        <div class="rg-admin-translation-row__foot">
            <span
                class="rg-admin-field__counter rg-admin-translation-row__counter"
                x-bind:id="units[unit].dom + '-counter'"
                x-bind:class="{ 'rg-admin-field__counter--over': length(unit) > units[unit].max }"
            ><span x-text="length(unit) + ' / ' + figure(units[unit].max)"></span><span class="rg-admin-sr-only"> characters</span></span>
            <span class="rg-admin-translation-row__state">
                <x-admin.ui.badge tone="success" dot x-show="state(unit) === 'saved'">Saved</x-admin.ui.badge>
                <x-admin.ui.badge tone="warning" x-show="state(unit) === 'missing'">Missing</x-admin.ui.badge>
                <x-admin.ui.badge tone="warning" icon="refresh-cw" class="rg-admin-translation-row__outdated-badge" x-show="state(unit) === 'outdated'">English changed · update</x-admin.ui.badge>
                <x-admin.ui.badge tone="info" dot x-show="state(unit) === 'ai'">AI suggestion · not saved</x-admin.ui.badge>
                <x-admin.ui.badge tone="outline" x-show="state(unit) === 'edited'">Edited · not saved</x-admin.ui.badge>
                <span class="rg-admin-translation-row__note" x-bind:id="units[unit].dom + '-note'" x-show="! waiting(unit)" x-text="note(unit)"></span>
                {{-- Said aloud by the page's own status regions; drawn here for whoever is looking at the row. --}}
                <span class="rg-admin-translation-row__generating" x-show="waiting(unit)">
                    <span class="rg-admin-translation-row__spinner" aria-hidden="true"></span>
                    <span x-text="units[unit].generating ? 'Generating a suggestion from context…' : 'Generating in background…'"></span>
                </span>
            </span>
            <div class="rg-admin-translation-row__actions">
                <x-admin.ui.button variant="ghost" size="sm" x-show="isDirty(unit)" x-bind:disabled="held(unit)" x-on:click="discard(unit)">
                    Discard<span class="rg-admin-sr-only" x-text="' the ' + label + ' draft of ' + units[unit].name"></span>
                </x-admin.ui.button>
                {{--
                    aria-disabled rather than disabled while a suggestion is on its way, so the button
                    keeps focus — a disabled one would drop it — and says it is paused.
                --}}
                <x-admin.ui.button
                    size="sm"
                    icon="sparkles"
                    x-show="offersAi(unit)"
                    x-bind:aria-disabled="held(unit) ? 'true' : 'false'"
                    x-on:click="suggest(unit)"
                >
                    <span x-text="aiLabel(unit)"></span><span class="rg-admin-sr-only" x-text="' ' + units[unit].name"></span>
                </x-admin.ui.button>
                <x-admin.ui.button size="sm" disabled x-bind:disabled="! canSave(unit)" x-on:click="save(unit)">
                    Save<span class="rg-admin-sr-only" x-text="' ' + units[unit].name"></span>
                </x-admin.ui.button>
                <x-admin.ui.button variant="primary" size="sm" trailing-icon="arrow-down" disabled x-bind:disabled="! canSave(unit)" x-on:click="save(unit, true)">
                    Save &amp; next<span class="rg-admin-sr-only" x-text="' ' + units[unit].name"></span>
                </x-admin.ui.button>
            </div>
        </div>
    </div>
</div>
