{{-- A guest's choice lives in the browser, out of the server's sight: once the
     page has applied it, a switcher drawn with another one takes it up. Taken
     up on livewire:navigated, which Livewire fires once a page is in — on the
     first load as after a navigate link, where the choice is applied again
     only then — so once a page, and after the theme scripts have run. --}}
{{-- What the button says: the theme in use. The server knows it once the
     person chose; while the page follows the device, the page names it. --}}
@php($labels = ['light' => __('ui.theme').': '.__('ui.theme_options.light'), 'dark' => __('ui.theme').': '.__('ui.theme_options.dark')])
@php($label = $labels[$preference] ?? __('ui.theme'))

@php($follow = "if (document.documentElement.dataset.themePreference && document.documentElement.dataset.themePreference !== ".\Illuminate\Support\Js::from($preference).") \$wire.followPreference(document.documentElement.dataset.themePreference)")

{{-- One button: the page follows the device's theme until it is pressed, and
     each press turns the theme the page shows the other way, light or dark —
     worked out on the page from the theme it shows then, so two quick presses
     go there and back. It shows the theme in use: a sun or a moon, drawn by
     the page's data-theme, so the device's theme is right before any script.
     One key whatever the theme, so the button stays the same element and
     keeps the focus. In the header 40px, like the language's; in the drawer
     ('compact') the height of its close button, still 40px to the finger. --}}
<div data-testid="theme-switcher" x-data x-on:livewire:navigated.document="{{ $follow }}">
    <button
        type="button"
        wire:key="theme-toggle"
        x-init="if (! $el.dataset.chosen) $el.title = $el.ariaLabel = $el.dataset[document.documentElement.dataset.theme === 'dark' ? 'labelDark' : 'labelLight']"
        x-on:rg-theme-applied.window="if (! $el.dataset.chosen) $el.title = $el.ariaLabel = $el.dataset[document.documentElement.dataset.theme === 'dark' ? 'labelDark' : 'labelLight']"
        x-on:click="const next = document.documentElement.dataset.theme === 'dark' ? 'light' : 'dark'; rgSetTheme(next); $el.title = $el.ariaLabel = $el.dataset[next === 'dark' ? 'labelDark' : 'labelLight']; $wire.setThemePreference(next)"
        data-testid="theme-toggle"
        data-theme-current="{{ $preference }}"
        title="{{ $label }}"
        aria-label="{{ $label }}"
        data-label-light="{{ $labels['light'] }}"
        data-label-dark="{{ $labels['dark'] }}"
        @if (isset($labels[$preference])) data-chosen="1" @endif
        @class([
            'size-10 rounded-rgControl bg-rg-card' => $layout !== 'compact',
            'size-8 rounded-rgSm bg-rg-card2 before:absolute before:-inset-1' => $layout === 'compact',
            'relative grid shrink-0 cursor-pointer place-items-center border border-rg-border2 text-rg-text2 transition-colors hover:text-rg-text focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent',
        ])
    >
        <x-ui.icon name="sun" class="size-4 [[data-theme=dark]_&]:hidden" />
        <x-ui.icon name="moon" class="hidden size-4 [[data-theme=dark]_&]:block" />
    </button>
</div>
