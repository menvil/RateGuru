{{--
    One line of the site's own text, drawn by the browser for the page of the
    list on screen (x-for over pageTexts, `text` the line): its area and key,
    its English, and the target language's text — read only, written that
    language's way (right to left for Hebrew, Arabic or Urdu). A line with a
    number shows its forms one under another, each named by the numbers that
    show it. A language with no such line says so: its visitors read the
    English.

    Under the text, its check: Reviewed, Not reviewed or Changed since
    review — with what a release changed since — and Looks right. The state
    is the browser's from the moment the page opens, so a check shows at
    once.

    The row keeps nothing of its own: everything it shows is the line's data
    or the screen's (the form open, the draft on its way), so a row drawn
    again — another page, another search — shows the line exactly as it was
    left. Only the target language is the server's here, the same for every
    row. The cells stay direct siblings, with nothing between them: the
    stylesheet rules each one off from the one before.
--}}
<div
    x-bind:id="text.dom"
    class="rg-admin-translation-row rg-admin-site-text"
    role="row"
    x-bind:data-key="text.key"
    x-bind:class="{ 'rg-admin-translation-row--linked': linked === text.key, 'rg-admin-translation-row--outdated': text.state === 'changed' }"
>
    <div class="rg-admin-translation-row__cell rg-admin-translation-row__item" role="cell">
        <x-admin.ui.badge tone="outline" x-text="areaLabel(text.area)" />
        <div class="rg-admin-site-text__key" x-text="text.key"></div>
        <template x-if="text.plural || text.placeholders.length > 0">
            <ul class="rg-admin-translation-row__chips" aria-label="Constraints">
                <template x-if="text.plural">
                    <li class="rg-admin-constraint-chip">Counts a number</li>
                </template>
                <template x-for="(token, index) in text.placeholders" x-bind:key="index">
                    <li class="rg-admin-constraint-chip rg-admin-constraint-chip--placeholder" x-text="token"></li>
                </template>
            </ul>
        </template>
        {{-- The note for translators, an administrator's: one saved in the drawer shows at once. --}}
        <template x-if="text.lineNote">
            <p class="rg-admin-site-text__note">
                <x-admin.ui.icon name="message-square" :size="12" />
                <span class="rg-admin-sr-only">Note for translators: </span>
                <span x-text="text.lineNote"></span>
            </p>
        </template>
        <button type="button" class="rg-admin-translation-row__context" x-on:click="openContext(text.key)">
            <x-admin.ui.icon name="info" :size="14" />
            Context<span class="rg-admin-sr-only" x-text="': ' + text.key"></span>
        </button>
        <button type="button" class="rg-admin-site-text__ask" x-bind:disabled="editing !== null" x-bind:aria-disabled="drafting !== null || marking === text.key ? 'true' : null" x-on:click="startSuggest(text.key, 'question')">
            <x-admin.ui.icon name="circle-help" :size="14" />
            Ask<span class="rg-admin-sr-only" x-text="': ' + text.key"></span>
        </button>
    </div>

    <div class="rg-admin-translation-row__cell" role="cell">
        <span class="rg-admin-translation-row__cell-label">English · reference</span>
        @include('filament.pages.site-texts.forms', ['forms' => 'text.english', 'code' => 'en', 'direction' => 'ltr'])
        <div class="rg-admin-translation-row__meta">
            <button type="button" class="rg-admin-link rg-admin-link--quiet rg-admin-translation-row__source-link" x-bind:disabled="editing !== null" x-bind:aria-disabled="drafting !== null || marking === text.key ? 'true' : null" x-on:click="startSuggest(text.key, 'english')">Suggest English change<span class="rg-admin-sr-only" x-text="': ' + text.key"></span></button>
        </div>
        {{-- What a release changed in the English since the line was checked, until it is checked again. --}}
        <template x-if="text.change !== null && text.state === 'changed'">
            <div class="rg-admin-translation-row__previous">
                <span class="rg-admin-translation-row__previous-label">Changed since it was checked</span>
                <div class="rg-admin-site-text__english-change" x-html="text.change"></div>
            </div>
        </template>
    </div>

    <div class="rg-admin-translation-row__cell rg-admin-site-text__target" role="cell" x-bind:class="drafting === text.key && editing?.key !== text.key ? 'rg-admin-site-text__target--drafting' : ''">
        {{-- While the AI writes a draft asked from the row: the cell dimmed under a moving veil that says so. An
             open form asking again says so itself, and keeps Discard to hand. --}}
        <div class="rg-admin-site-text__drafting" x-show="drafting === text.key && editing?.key !== text.key" aria-hidden="true">
            <span class="rg-admin-translation-row__spinner"></span>
            <span>The AI is writing a draft…</span>
        </div>
        <span class="rg-admin-translation-row__cell-label"><x-admin.lang :code="$target['code']">{{ $target['native'] }}</x-admin.lang> · {{ $target['code'] }}</span>
        <template x-if="text.missing">
            <div class="rg-admin-translation-row__foot">
                <span class="rg-admin-translation-row__state">
                    <x-admin.ui.badge tone="warning">Missing</x-admin.ui.badge>
                    <span class="rg-admin-translation-row__note">Visitors read the English text</span>
                </span>
                <div class="rg-admin-translation-row__actions">
                    <button type="button" class="rg-admin-button rg-admin-button--secondary rg-admin-button--sm rg-admin-site-text__suggest" x-show="editing?.key !== text.key" x-bind:disabled="editing !== null" x-bind:aria-disabled="drafting !== null || marking === text.key ? 'true' : null" x-on:click="startSuggest(text.key, 'translation')">Suggest a translation<span class="rg-admin-sr-only" x-text="': ' + text.key"></span></button>
                    <button type="button" class="rg-admin-button rg-admin-button--secondary rg-admin-button--sm rg-admin-site-text__ai" x-show="editing?.key !== text.key" x-bind:disabled="editing !== null" x-bind:aria-disabled="drafting !== null || marking === text.key ? 'true' : null" x-bind:aria-busy="drafting === text.key ? 'true' : null" x-on:click="draftWithAi(text.key)"><x-admin.ui.icon name="sparkles" :size="14" /><span x-text="drafting === text.key ? 'Asking AI…' : 'AI translate'"></span><span class="rg-admin-sr-only" x-text="': ' + text.key"></span></button>
                </div>
            </div>
        </template>
        @include('filament.pages.site-texts.forms', ['forms' => 'text.translation', 'code' => $target['code'], 'direction' => $target['direction'], 'when' => '! text.missing'])
        <template x-if="! text.missing && text.same">
            <div class="rg-admin-translation-row__meta"><span>Same as English</span></div>
        </template>
        {{-- The language's text as it was checked, which a release has replaced since. --}}
        <template x-if="! text.missing && text.checked !== null && text.state === 'changed'">
            <div class="rg-admin-translation-row__previous">
                <span class="rg-admin-translation-row__previous-label">When it was checked</span>
                @include('filament.pages.site-texts.forms', ['forms' => 'text.checked', 'code' => $target['code'], 'direction' => $target['direction']])
            </div>
        </template>

        @include('filament.pages.site-texts.suggestion')

        <template x-if="! text.missing">
            <div class="rg-admin-translation-row__foot">
                <span class="rg-admin-translation-row__state">
                    {{-- One badge, its tone and words following the state. --}}
                    <span class="rg-admin-badge" x-bind:class="'rg-admin-badge--' + badge(text.key)[0]" x-text="badge(text.key)[1]"></span>
                    <span class="rg-admin-translation-row__note" x-text="text.note"></span>
                </span>
                <div class="rg-admin-translation-row__actions">
                    @if ($suggestionsUrl !== null)
                        <template x-if="text.waiting > 0">
                            <a href="{{ $suggestionsUrl }}" class="rg-admin-link rg-admin-link--quiet"><span x-text="text.waiting + ' waiting'"></span><span class="rg-admin-sr-only" x-text="': suggestions and questions about ' + text.key"></span></a>
                        </template>
                    @endif
                    <button type="button" class="rg-admin-button rg-admin-button--secondary rg-admin-button--sm rg-admin-site-text__suggest" x-show="editing?.key !== text.key" x-bind:disabled="editing !== null" x-bind:aria-disabled="drafting !== null || marking === text.key ? 'true' : null" x-on:click="startSuggest(text.key, 'translation')">Suggest change<span class="rg-admin-sr-only" x-text="': ' + text.key"></span></button>
                    {{-- The AI's button follows the line, as in Project content: a new version, or the English changed under it. --}}
                    <button type="button" class="rg-admin-button rg-admin-button--secondary rg-admin-button--sm rg-admin-site-text__ai" x-show="editing?.key !== text.key" x-bind:disabled="editing !== null" x-bind:aria-disabled="drafting !== null || marking === text.key ? 'true' : null" x-bind:aria-busy="drafting === text.key ? 'true' : null" x-on:click="draftWithAi(text.key)"><x-admin.ui.icon name="sparkles" :size="14" /><span x-text="drafting === text.key ? 'Asking AI…' : (text.change !== null ? 'Update with AI' : 'Suggest alternative')"></span><span class="rg-admin-sr-only" x-text="': ' + text.key"></span></button>
                    <button
                        type="button"
                        class="rg-admin-button rg-admin-button--secondary rg-admin-button--sm rg-admin-site-text__looks-right"
                        x-show="text.state !== 'reviewed'"
                        x-bind:disabled="marking !== null || editing?.key === text.key"
                        x-bind:aria-disabled="drafting === text.key ? 'true' : null"
                        x-on:click="markReviewed(text.key)"
                    >Looks right<span class="rg-admin-sr-only" x-text="': ' + text.key"></span></button>
                    {{-- A checked line sent back to be looked at again: Not reviewed once more. --}}
                    <button
                        type="button"
                        class="rg-admin-button rg-admin-button--ghost rg-admin-button--sm rg-admin-site-text__review-again"
                        x-show="text.state === 'reviewed'"
                        x-bind:disabled="marking !== null || editing?.key === text.key"
                        x-bind:aria-disabled="drafting === text.key ? 'true' : null"
                        x-on:click="reviewAgain(text.key)"
                    >Review again<span class="rg-admin-sr-only" x-text="': ' + text.key"></span></button>
                </div>
            </div>
        </template>
    </div>
</div>
