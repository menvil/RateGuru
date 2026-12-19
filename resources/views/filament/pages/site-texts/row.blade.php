@php
    /*
     * One line of the site's own text: its area and key, its English, and
     * the target language's text — read only, written that language's way
     * (right to left for Hebrew, Arabic or Urdu). A line with a number shows
     * its forms one under another, each named by the numbers that show it. A
     * language with no such line says so: its visitors read the English.
     *
     * Under the text, its check: Reviewed, Not reviewed or Changed since
     * review — with what a release changed since — and Looks right. The state
     * is the browser's from the moment the page opens (state()), so a check
     * shows at once; the server draws the one it opens in.
     *
     * The row has no Alpine scope of its own, as hundreds are drawn at once;
     * its key is written into the expressions instead.
     */
    $dom = $row['dom'];
    $key = \Illuminate\Support\Js::from($row['key']);
    $state = $row['review']['state'];
    // One badge, its tone and words following the state: hundreds of rows draw it.
    $badges = ['reviewed' => ['success', 'Reviewed'], 'unreviewed' => ['outline', 'Not reviewed'], 'changed' => ['warning', 'Changed since review']];
    // The AI's button follows the row, as in Project content: a new version, or the English changed under it.
    $aiLabel = $row['englishChange'] !== null ? 'Update with AI' : 'Suggest alternative';
@endphp

<div
    id="{{ $dom }}"
    @class(['rg-admin-translation-row', 'rg-admin-site-text', 'rg-admin-translation-row--outdated' => $state === 'changed'])
    role="row"
    data-key="{{ $row['key'] }}"
    x-show="shows({{ $key }})"
    x-bind:class="{ 'rg-admin-translation-row--linked': linked === {{ $key }}, 'rg-admin-translation-row--outdated': state({{ $key }}) === 'changed' }"
>
    <div class="rg-admin-translation-row__cell rg-admin-translation-row__item" role="cell">
        <x-admin.ui.badge tone="outline">{{ $row['area'] }}</x-admin.ui.badge>
        <div class="rg-admin-site-text__key">{{ $row['key'] }}</div>
        @if ($row['plural'] || $row['placeholders'] !== [])
            <ul class="rg-admin-translation-row__chips" aria-label="Constraints">
                @if ($row['plural'])
                    <li class="rg-admin-constraint-chip">Counts a number</li>
                @endif
                @foreach ($row['placeholders'] as $token)
                    <li class="rg-admin-constraint-chip rg-admin-constraint-chip--placeholder">{{ $token }}</li>
                @endforeach
            </ul>
        @endif
        {{-- The note for translators, an administrator's; the browser's from the start, so one saved in the drawer shows at once. --}}
        <p class="rg-admin-site-text__note" @if ($row['note'] === null) x-cloak @endif x-show="texts[{{ $key }}].lineNote">
            <x-admin.ui.icon name="message-square" :size="12" />
            <span class="rg-admin-sr-only">Note for translators: </span>
            <span x-text="texts[{{ $key }}].lineNote">{{ $row['note'] }}</span>
        </p>
        <button type="button" class="rg-admin-translation-row__context" x-on:click="openContext({{ $key }})">
            <x-admin.ui.icon name="info" :size="14" />
            Context<span class="rg-admin-sr-only">: {{ $row['key'] }}</span>
        </button>
        <button type="button" class="rg-admin-site-text__ask" x-bind:disabled="editing !== null" x-bind:aria-disabled="drafting !== null || marking === {{ $key }} ? 'true' : null" x-on:click="startSuggest({{ $key }}, 'question')">
            <x-admin.ui.icon name="circle-help" :size="14" />
            Ask<span class="rg-admin-sr-only">: {{ $row['key'] }}</span>
        </button>
    </div>

    <div class="rg-admin-translation-row__cell" role="cell">
        <span class="rg-admin-translation-row__cell-label">English · reference</span>
        @include('filament.pages.site-texts.forms', ['forms' => $row['english'], 'code' => 'en', 'direction' => 'ltr'])
        <div class="rg-admin-translation-row__meta">
            <button type="button" class="rg-admin-link rg-admin-link--quiet rg-admin-translation-row__source-link" x-bind:disabled="editing !== null" x-bind:aria-disabled="drafting !== null || marking === {{ $key }} ? 'true' : null" x-on:click="startSuggest({{ $key }}, 'english')">Suggest English change<span class="rg-admin-sr-only">: {{ $row['key'] }}</span></button>
        </div>
        @if ($row['englishChange'] !== null)
            {{-- What a release changed in the English since the line was checked, until it is checked again. --}}
            <div class="rg-admin-translation-row__previous" x-show="state({{ $key }}) === 'changed'">
                <span class="rg-admin-translation-row__previous-label">Changed since it was checked</span>
                @include('filament.pages.translation-center.english-change', ['change' => $row['englishChange']])
            </div>
        @endif
    </div>

    <div class="rg-admin-translation-row__cell rg-admin-site-text__target" role="cell" x-bind:class="drafting === {{ $key }} && editing?.key !== {{ $key }} ? 'rg-admin-site-text__target--drafting' : ''">
        {{-- While the AI writes a draft asked from the row: the cell dimmed under a moving veil that says so. An
             open form asking again says so itself, and keeps Discard to hand. --}}
        <div class="rg-admin-site-text__drafting" x-cloak x-show="drafting === {{ $key }} && editing?.key !== {{ $key }}" aria-hidden="true">
            <span class="rg-admin-translation-row__spinner"></span>
            <span>The AI is writing a draft…</span>
        </div>
        <span class="rg-admin-translation-row__cell-label"><x-admin.lang :code="$target['code']">{{ $target['native'] }}</x-admin.lang> · {{ $target['code'] }}</span>
        @if ($row['missing'])
            <div class="rg-admin-translation-row__foot">
                <span class="rg-admin-translation-row__state">
                    <x-admin.ui.badge tone="warning">Missing</x-admin.ui.badge>
                    <span class="rg-admin-translation-row__note">Visitors read the English text</span>
                </span>
                <div class="rg-admin-translation-row__actions">
                    <button type="button" class="rg-admin-button rg-admin-button--secondary rg-admin-button--sm rg-admin-site-text__suggest" x-show="editing?.key !== {{ $key }}" x-bind:disabled="editing !== null" x-bind:aria-disabled="drafting !== null || marking === {{ $key }} ? 'true' : null" x-on:click="startSuggest({{ $key }}, 'translation')">Suggest a translation<span class="rg-admin-sr-only">: {{ $row['key'] }}</span></button>
                    <button type="button" class="rg-admin-button rg-admin-button--secondary rg-admin-button--sm rg-admin-site-text__ai" x-show="editing?.key !== {{ $key }}" x-bind:disabled="editing !== null" x-bind:aria-disabled="drafting !== null || marking === {{ $key }} ? 'true' : null" x-bind:aria-busy="drafting === {{ $key }} ? 'true' : null" x-on:click="draftWithAi({{ $key }})"><x-admin.ui.icon name="sparkles" :size="14" /><span x-text="drafting === {{ $key }} ? 'Asking AI…' : 'AI translate'">AI translate</span><span class="rg-admin-sr-only">: {{ $row['key'] }}</span></button>
                </div>
            </div>
            @include('filament.pages.site-texts.suggestion', ['key' => $key, 'row' => $row])
        @else
            @include('filament.pages.site-texts.forms', ['forms' => $row['translation'], 'code' => $target['code'], 'direction' => $target['direction']])
            @if ($row['same'])
                <div class="rg-admin-translation-row__meta"><span>Same as English</span></div>
            @endif
            @if ($row['checkedTranslation'] !== null)
                {{-- The language's text as it was checked, which a release has replaced since. --}}
                <div class="rg-admin-translation-row__previous" x-show="state({{ $key }}) === 'changed'">
                    <span class="rg-admin-translation-row__previous-label">When it was checked</span>
                    @include('filament.pages.site-texts.forms', ['forms' => $row['checkedTranslation'], 'code' => $target['code'], 'direction' => $target['direction']])
                </div>
            @endif

            @include('filament.pages.site-texts.suggestion', ['key' => $key, 'row' => $row])

            <div class="rg-admin-translation-row__foot">
                <span class="rg-admin-translation-row__state">
                    <span class="rg-admin-badge rg-admin-badge--{{ $badges[$state][0] }}" x-bind:class="'rg-admin-badge--' + badge({{ $key }})[0]" x-text="badge({{ $key }})[1]">{{ $badges[$state][1] }}</span>
                    <span class="rg-admin-translation-row__note" x-text="note({{ $key }})">{{ $row['review']['note'] }}</span>
                </span>
                <div class="rg-admin-translation-row__actions">
                    @if ($row['waiting'] > 0 && $suggestionsUrl !== null)
                        <a href="{{ $suggestionsUrl }}" class="rg-admin-link rg-admin-link--quiet">{{ $row['waiting'] }} waiting<span class="rg-admin-sr-only">: suggestions and questions about {{ $row['key'] }}</span></a>
                    @endif
                    <button type="button" class="rg-admin-button rg-admin-button--secondary rg-admin-button--sm rg-admin-site-text__suggest" x-show="editing?.key !== {{ $key }}" x-bind:disabled="editing !== null" x-bind:aria-disabled="drafting !== null || marking === {{ $key }} ? 'true' : null" x-on:click="startSuggest({{ $key }}, 'translation')">Suggest change<span class="rg-admin-sr-only">: {{ $row['key'] }}</span></button>
                    <button type="button" class="rg-admin-button rg-admin-button--secondary rg-admin-button--sm rg-admin-site-text__ai" x-show="editing?.key !== {{ $key }}" x-bind:disabled="editing !== null" x-bind:aria-disabled="drafting !== null || marking === {{ $key }} ? 'true' : null" x-bind:aria-busy="drafting === {{ $key }} ? 'true' : null" x-on:click="draftWithAi({{ $key }})"><x-admin.ui.icon name="sparkles" :size="14" /><span x-text="drafting === {{ $key }} ? 'Asking AI…' : '{{ $aiLabel }}'">{{ $aiLabel }}</span><span class="rg-admin-sr-only">: {{ $row['key'] }}</span></button>
                    <button
                        type="button"
                        class="rg-admin-button rg-admin-button--secondary rg-admin-button--sm rg-admin-site-text__looks-right"
                        @if ($state === 'reviewed') x-cloak @endif
                        x-show="state({{ $key }}) !== 'reviewed'"
                        x-bind:disabled="marking !== null || editing?.key === {{ $key }}"
                        x-bind:aria-disabled="drafting === {{ $key }} ? 'true' : null"
                        x-on:click="markReviewed({{ $key }})"
                    >Looks right<span class="rg-admin-sr-only">: {{ $row['key'] }}</span></button>
                    {{-- A checked line sent back to be looked at again: Not reviewed once more. --}}
                    <button
                        type="button"
                        class="rg-admin-button rg-admin-button--ghost rg-admin-button--sm rg-admin-site-text__review-again"
                        @if ($state !== 'reviewed') x-cloak @endif
                        x-show="state({{ $key }}) === 'reviewed'"
                        x-bind:disabled="marking !== null || editing?.key === {{ $key }}"
                        x-bind:aria-disabled="drafting === {{ $key }} ? 'true' : null"
                        x-on:click="reviewAgain({{ $key }})"
                    >Review again<span class="rg-admin-sr-only">: {{ $row['key'] }}</span></button>
                </div>
            </div>
        @endif
    </div>
</div>
