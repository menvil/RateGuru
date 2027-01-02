@props(['preference', 'layout' => 'header'])

{{-- One button: the page follows the device's theme until it is pressed, and each press turns the theme the page shows
     the other way, light or dark — worked out on the page from the theme it shows then, so two quick presses go there
     and back (rgThemeSwitcher, resources/js/switchers.js). It shows the theme in use: a sun or a moon, drawn by the
     page's data-theme, so the device's theme is right before any script, and named from it as soon as the page starts —
     a guest's choice is kept in the browser, out of the server's sight — and again at every change; the label drawn
     here, for the `preference` the layout applies, stands only until then.

     A member's choice is kept on their account too: `data-keep-at` says where.

     `layout`: 'header', 40px like the language's, or 'compact', the height of the drawer's close button, still 40px to
     the finger. --}}
@php
    $labels = ['light' => __('ui.theme').': '.__('ui.theme_options.light'), 'dark' => __('ui.theme').': '.__('ui.theme_options.dark')];
    $label = $labels[$preference] ?? __('ui.theme');
@endphp
<div data-testid="theme-switcher">
    <button
        type="button"
        x-data="rgThemeSwitcher"
        x-on:click="turn()"
        x-on:rg-theme-applied.window="name()"
        data-testid="theme-toggle"
        title="{{ $label }}"
        aria-label="{{ $label }}"
        data-label-light="{{ $labels['light'] }}"
        data-label-dark="{{ $labels['dark'] }}"
        @auth data-keep-at="{{ route('account.theme', absolute: false) }}" @endauth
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
