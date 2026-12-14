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
@endphp

<div
    id="{{ $dom }}"
    class="rg-admin-translation-row rg-admin-site-text"
    role="row"
    data-key="{{ $row['key'] }}"
    x-show="shows({{ $key }})"
    x-bind:class="{ 'rg-admin-translation-row--linked': linked === {{ $key }}, 'rg-admin-translation-row--outdated': state({{ $key }}) === 'changed' }"
    @class(['rg-admin-translation-row--outdated' => $state === 'changed'])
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
        <button type="button" class="rg-admin-translation-row__context" x-on:click="openContext({{ $key }})">
            <x-admin.ui.icon name="info" :size="14" />
            Context<span class="rg-admin-sr-only">: {{ $row['key'] }}</span>
        </button>
    </div>

    <div class="rg-admin-translation-row__cell" role="cell">
        <span class="rg-admin-translation-row__cell-label">English · reference</span>
        @include('filament.pages.site-texts.forms', ['forms' => $row['english'], 'code' => 'en', 'direction' => 'ltr'])
        @if ($row['englishChange'] !== null)
            {{-- What a release changed in the English since the line was checked, until it is checked again. --}}
            <div class="rg-admin-translation-row__previous" x-show="state({{ $key }}) === 'changed'">
                <span class="rg-admin-translation-row__previous-label">Changed since it was checked</span>
                @include('filament.pages.translation-center.english-change', ['change' => $row['englishChange']])
            </div>
        @endif
    </div>

    <div class="rg-admin-translation-row__cell" role="cell">
        <span class="rg-admin-translation-row__cell-label"><x-admin.lang :code="$target['code']">{{ $target['native'] }}</x-admin.lang> · {{ $target['code'] }}</span>
        @if ($row['missing'])
            <div class="rg-admin-translation-row__state">
                <x-admin.ui.badge tone="warning">Missing</x-admin.ui.badge>
                <span class="rg-admin-translation-row__note">Visitors read the English text</span>
            </div>
        @else
            @include('filament.pages.site-texts.forms', ['forms' => $row['translation'], 'code' => $target['code'], 'direction' => $target['direction']])
            @if ($row['same'])
                <div class="rg-admin-translation-row__meta"><span>Same as English</span></div>
            @endif
            @if ($row['checkedTranslation'] !== null)
                {{-- The language's text as it was checked, which a release has replaced since. --}}
                <div class="rg-admin-translation-row__previous" x-show="state({{ $key }}) === 'changed'">
                    <span class="rg-admin-translation-row__previous-label">When it was checked</span>
                    <div class="rg-admin-translation-row__previous-text" lang="{{ $target['code'] }}" dir="{{ $target['direction'] }}">{{ $row['checkedTranslation'] }}</div>
                </div>
            @endif

            <div class="rg-admin-translation-row__foot">
                <span class="rg-admin-translation-row__state">
                    <x-admin.ui.badge tone="success" dot :x-cloak="$state !== 'reviewed'" x-show="state({{ $key }}) === 'reviewed'">Reviewed</x-admin.ui.badge>
                    <x-admin.ui.badge tone="outline" :x-cloak="$state !== 'unreviewed'" x-show="state({{ $key }}) === 'unreviewed'">Not reviewed</x-admin.ui.badge>
                    <x-admin.ui.badge tone="warning" icon="refresh-cw" :x-cloak="$state !== 'changed'" x-show="state({{ $key }}) === 'changed'">Changed since review</x-admin.ui.badge>
                    <span class="rg-admin-translation-row__note" x-text="note({{ $key }})">{{ $row['review']['note'] }}</span>
                </span>
                <div class="rg-admin-translation-row__actions">
                    <x-admin.ui.button
                        size="sm"
                        icon="check"
                        :x-cloak="$state === 'reviewed'"
                        x-show="state({{ $key }}) !== 'reviewed'"
                        x-bind:disabled="marking === {{ $key }}"
                        x-on:click="markReviewed({{ $key }})"
                    >
                        Looks right<span class="rg-admin-sr-only">: {{ $row['key'] }}</span>
                    </x-admin.ui.button>
                </div>
            </div>
        @endif
    </div>
</div>
