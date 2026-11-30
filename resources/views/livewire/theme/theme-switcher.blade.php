@php
    $options = [
        ['value' => 'system', 'label' => __('ui.theme_options.system'), 'icon' => 'monitor'],
        ['value' => 'light',  'label' => __('ui.theme_options.light'),  'icon' => 'sun'],
        ['value' => 'dark',   'label' => __('ui.theme_options.dark'),   'icon' => 'moon'],
    ];
@endphp

{{-- A guest's choice lives in the browser, out of the server's sight: once the
     page has applied it, a switcher drawn with another one takes it up. Taken
     up on livewire:navigated, which Livewire fires once a page is in — on the
     first load as after a navigate link, where the choice is applied again
     only then — so once a page, and after the theme scripts have run. --}}
@php($follow = "if (document.documentElement.dataset.themePreference && document.documentElement.dataset.themePreference !== ".\Illuminate\Support\Js::from($preference).") \$wire.followPreference(document.documentElement.dataset.themePreference)")

@if($layout === 'dropdown')
    {{-- Icon-only buttons for inside the user dropdown --}}
    <div data-testid="theme-switcher" class="flex gap-1" x-data x-on:livewire:navigated.document="{{ $follow }}">
        @foreach($options as $option)
            <button
                type="button"
                wire:key="theme-option-{{ $option['value'] }}"
                wire:click="setThemePreference('{{ $option['value'] }}')"
                onclick="rgSetTheme('{{ $option['value'] }}')"
                data-testid="theme-option-{{ $option['value'] }}"
                title="{{ $option['label'] }}"
                aria-label="{{ $option['label'] }}"
                aria-pressed="{{ $preference === $option['value'] ? 'true' : 'false' }}"
                @class([
                    'flex flex-1 cursor-pointer items-center justify-center rounded-rgSm py-2 transition-all',
                    'bg-rg-card2 text-rg-text shadow-sm ring-1 ring-rg-border' => $preference === $option['value'],
                    'text-rg-muted hover:bg-rg-card2 hover:text-rg-text' => $preference !== $option['value'],
                ])
            >
                <x-ui.icon name="{{ $option['icon'] }}" class="size-4" />
            </button>
        @endforeach
    </div>
@else
    {{-- The header's: one button showing the theme in use, which moves to the
         next one — system, light, dark, and round again — so the header keeps
         room for the content mode switcher beside it. --}}
    @php($current = collect($options)->firstWhere('value', $preference) ?? $options[0])
    @php($next = $options[(array_search($current, $options, true) + 1) % count($options)])
    {{-- The next one is worked out from the theme the page shows when the
         button is pressed, not from this render's: pressed twice before the
         server answers, it still goes two steps on. --}}
    @php($cycle = 'const order = '.\Illuminate\Support\Js::from(array_column($options, 'value')).'; const next = order[(Math.max(0, order.indexOf(document.documentElement.dataset.themePreference)) + 1) % order.length]; rgSetTheme(next); $wire.setThemePreference(next)')
    <div data-testid="theme-switcher" x-data x-on:livewire:navigated.document="{{ $follow }}">
        <button
            type="button"
            wire:key="theme-cycle-{{ $current['value'] }}"
            x-on:click="{{ $cycle }}"
            data-testid="theme-cycle"
            data-theme-next="{{ $next['value'] }}"
            title="{{ __('ui.theme') }}: {{ $current['label'] }}"
            aria-label="{{ __('ui.theme') }}: {{ $current['label'] }}"
            class="flex h-[38px] w-[38px] cursor-pointer items-center justify-center rounded-rgControl border border-rg-border2 bg-rg-card text-rg-text2 transition-colors hover:text-rg-text focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent"
        >
            <x-ui.icon name="{{ $current['icon'] }}" class="size-4" />
        </button>
    </div>
@endif
