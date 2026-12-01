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
    {{-- A dropdown, its arrow always drawn and its list, in the language
         switcher's style (x-locale-switcher), opening from its start: in the
         header beside the brand ('header'), the mode's name in words and no
         box, so it reads with the brand and is never larger than it, still
         40px to the finger — one size at every width: where it does not fit,
         the header's fit puts it away whole, never smaller; in the drawer beside the language ('compact'),
         boxed like the language and the height of the close button. --}}
    @php($compact = $layout === 'compact')
    {{-- A disclosure: the button shows or hides the three, each a button of
         its own that Tab reaches; Escape hides them and goes back to it.
         Taken before the drawer's own Escape, which then never sees it: the
         drawer, and the button focus goes back to, stay open. --}}
    <div class="relative shrink-0" x-data="{ open: false }" x-on:click.outside="open = false" x-on:keydown.escape.window.capture="if (open) { open = false; $event.stopPropagation(); $refs.toggle.focus() }" data-testid="content-mode-switcher">
        <button
            type="button"
            x-ref="toggle"
            x-on:click="open = ! open"
            x-bind:aria-expanded="open.toString()"
            aria-controls="{{ $this->getId() }}-modes"
            data-testid="content-mode-toggle"
            title="{{ __('ui.content_mode.label') }}: {{ $label($current) }}"
            aria-label="{{ __('ui.content_mode.label') }}: {{ $label($current) }}"
            @class([
                'h-10 rounded-rgControl px-0.5 text-[13px]' => ! $compact,
                'h-8 rounded-rgSm border border-rg-border2 bg-rg-card2 px-1.5 text-xs before:absolute before:-inset-1' => $compact,
                'relative inline-flex cursor-pointer items-center gap-0.5 whitespace-nowrap font-semibold text-rg-text2 transition-colors hover:text-rg-text focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent focus-visible:ring-offset-2 focus-visible:ring-offset-rg-bg',
            ])
        >
            <span data-testid="content-mode-current">{{ $label($current) }}</span>
            <svg @class(['shrink-0 fill-current opacity-60', 'size-3' => ! $compact, 'size-2.5' => $compact]) viewBox="0 0 20 20" aria-hidden="true"><path fill-rule="evenodd" d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z" clip-rule="evenodd"/></svg>
        </button>

        <div
            x-cloak
            x-show="open"
            x-transition:enter="transition ease-out duration-100"
            x-transition:enter-start="opacity-0 scale-95"
            x-transition:enter-end="opacity-100 scale-100"
            x-transition:leave="transition ease-in duration-75"
            x-transition:leave-start="opacity-100 scale-100"
            x-transition:leave-end="opacity-0 scale-95"
            id="{{ $this->getId() }}-modes"
            role="group"
            aria-label="{{ __('ui.content_mode.label') }}"
            data-testid="content-mode-menu"
            class="absolute inset-s-0 z-50 mt-1 w-max min-w-32 rounded-rgCard border border-rg-border bg-rg-card p-1 shadow-rgPopover ltr:origin-top-left rtl:origin-top-right"
            style="display: none;"
        >
            @foreach ($modes as $option)
                <button
                    type="button"
                    aria-pressed="{{ $current === $option ? 'true' : 'false' }}"
                    wire:key="content-mode-choice-{{ $option->value }}"
                    wire:click="setContentMode('{{ $option->value }}')"
                    x-on:click="open = false; $refs.toggle.focus()"
                    data-testid="content-mode-choice-{{ $option->value }}"
                    @class([
                        'flex w-full cursor-pointer items-center gap-2 rounded-rgSm px-3 py-2 text-start text-sm transition hover:bg-rg-card2',
                        'font-semibold text-rg-text' => $current === $option,
                        'text-rg-text2' => $current !== $option,
                    ])
                >
                    {{ $label($option) }}
                    @if ($current === $option)
                        <svg class="ms-auto size-3 text-rg-accent" fill="currentColor" viewBox="0 0 20 20" aria-hidden="true"><path fill-rule="evenodd" d="M16.707 5.293a1 1 0 010 1.414l-8 8a1 1 0 01-1.414 0l-4-4a1 1 0 011.414-1.414L8 12.586l7.293-7.293a1 1 0 011.414 0z" clip-rule="evenodd"/></svg>
                    @endif
                </button>
            @endforeach
        </div>
    </div>
@endif
