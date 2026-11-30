@php
    $label = fn (\App\Enums\FeedContentMode $mode): string => __('ui.content_mode.'.$mode->value);
    $current = \App\Enums\FeedContentMode::tryFrom($mode) ?? \App\Enums\FeedContentMode::default();
@endphp

@if ($layout === 'menu')
    {{-- The three side by side: the account menu, the mobile menu, the account's settings. --}}
    <div data-testid="content-mode-switcher" class="flex gap-1" role="group" aria-label="{{ __('ui.content_mode.label') }}">
        @foreach ($modes as $option)
            <button
                type="button"
                wire:key="content-mode-option-{{ $option->value }}"
                wire:click="setContentMode('{{ $option->value }}')"
                data-testid="content-mode-option-{{ $option->value }}"
                aria-pressed="{{ $current === $option ? 'true' : 'false' }}"
                @class([
                    'flex flex-1 cursor-pointer items-center justify-center rounded-rgSm px-2 py-2 text-xs font-semibold transition-all',
                    'bg-rg-card2 text-rg-text shadow-sm ring-1 ring-rg-border' => $current === $option,
                    'text-rg-muted hover:bg-rg-card2 hover:text-rg-text' => $current !== $option,
                ])
            >{{ $label($option) }}</button>
        @endforeach
    </div>
@else
    {{-- The header's: the mode it shows now, opening the three choices — a
         menu under it, and on a phone a sheet from the bottom of the screen,
         where the button keeps only its icon. --}}
    <div class="relative" x-data="{ open: false }" x-on:keydown.escape.window="open = false" x-on:click.outside="open = false" data-testid="content-mode-switcher">
        <button
            type="button"
            x-on:click="open = ! open"
            x-bind:aria-expanded="open"
            aria-haspopup="menu"
            data-testid="content-mode-toggle"
            title="{{ __('ui.content_mode.label') }}: {{ $label($current) }}"
            aria-label="{{ __('ui.content_mode.label') }}: {{ $label($current) }}"
            class="inline-flex h-[38px] min-w-[38px] cursor-pointer items-center justify-center gap-1.5 rounded-rgControl border border-rg-border2 bg-rg-card px-2.5 text-[13px] font-semibold text-rg-text2 transition-colors hover:text-rg-text focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent sm:px-2"
        >
            <x-ui.icon name="eye" class="size-4 shrink-0" />
            <span class="hidden sm:inline" data-testid="content-mode-current">{{ $label($current) }}</span>
        </button>

        {{-- Under the button from the small width up. --}}
        <div
            x-show="open"
            x-cloak
            role="menu"
            aria-label="{{ __('ui.content_mode.label') }}"
            data-testid="content-mode-menu"
            class="absolute end-0 z-[70] mt-1 hidden w-36 rounded-rgControl border border-rg-border bg-rg-card p-1 shadow-lg sm:block"
        >
            @include('livewire.feed.partials.content-mode-choices', ['surface' => 'choice'])
        </div>

        {{-- On a phone, a sheet from the bottom of the screen: moved to the
             page's end, so nothing fixed on the page (the cookie note) lies over it. --}}
        @teleport('body')
            <div x-show="open" x-cloak class="sm:hidden" data-testid="content-mode-sheet">
                <div x-on:click="open = false" class="fixed inset-0 z-[80] bg-rg-overlay"></div>
                <div
                    role="menu"
                    aria-label="{{ __('ui.content_mode.label') }}"
                    class="fixed inset-x-0 bottom-0 z-[81] rounded-t-rgCard border-t border-rg-border bg-rg-card p-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] shadow-lg"
                >
                    <p class="mb-2 px-1 text-xs font-medium text-rg-muted">{{ __('ui.content_mode.title') }}</p>
                    @include('livewire.feed.partials.content-mode-choices', ['surface' => 'sheet-choice'])
                </div>
            </div>
        @endteleport
    </div>
@endif
