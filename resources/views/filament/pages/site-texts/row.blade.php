@php
    /*
     * One line of the site's own text: its area and key, its English, and
     * the target language's text — read only, written that language's way
     * (right to left for Hebrew, Arabic or Urdu). A line with a number shows
     * its forms one under another, each named by the numbers that show it. A
     * language with no such line says so: its visitors read the English.
     *
     * The row has no Alpine scope of its own, as hundreds are drawn at once;
     * its key is written into the expressions instead.
     */
    $dom = $row['dom'];
    $key = \Illuminate\Support\Js::from($row['key']);
@endphp

<div
    id="{{ $dom }}"
    class="rg-admin-translation-row rg-admin-site-text"
    role="row"
    data-key="{{ $row['key'] }}"
    x-show="shows({{ $key }})"
    x-bind:class="{ 'rg-admin-translation-row--linked': linked === {{ $key }} }"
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
        @endif
    </div>
</div>
