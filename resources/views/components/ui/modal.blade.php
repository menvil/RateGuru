@props([
    'title',
    'size' => 'md',
    'state' => 'open',
    'allowOverflow' => false,
    // Opt-in dialog behaviours. All off by default, so every existing modal
    // renders and behaves exactly as it did before they existed.
    'trapFocus' => false,     // keep focus inside, give it back on close, lock page scroll while open
    'closeOnEscape' => false, // Escape closes the dialog
    'fitViewport' => false,   // never taller than the viewport: header stays put, body scrolls
    'belowHeader' => false,   // laid out between the app header and the bottom of the screen, with equal gaps
    'autofocus' => false,     // with trap-focus: on open, focus the [autofocus] field inside, else the first control
    'sheetOnPhones' => false, // on a phone, upright or on its side, a sheet that comes up from the bottom and is pulled down to close
    // "auto" for a title people wrote (a post's, passed as :title so it is
    // escaped once, here): it reads its own way, or keeps the page's
    // direction when it has no letter (WrittenText). The site's own titles
    // keep the page's direction.
    'titleDir' => null,
    // What tells this dialog apart from the same one drawn again by the same
    // Livewire component: a post's id, on each card of a feed.
    'titleKey' => null,
    // An Alpine expression for the title's text, for a dialog whose title is known in the browser before the
    // server draws it (the page's picture viewer, opened by a card). `title` stays what is drawn without it. It
    // reads its own way when it has a letter, as WrittenText decides on the server: one without keeps the page's.
    'titleText' => null,
])

@php
    $sizes = [
        'sm' => 'sm:max-w-sm',
        'md' => 'sm:max-w-md',
        'lg' => 'sm:max-w-lg',
        'xl' => 'sm:max-w-xl',
        'fullscreen' => 'sm:max-w-[min(96vw,1200px)]',
    ];

    $maxWidthClass = $sizes[$size] ?? $sizes['md'];
    // The same on every render, so a Livewire redraw leaves the dialog's
    // attributes as they were: made from the Livewire component drawing it,
    // whose id it keeps from render to render, and from what tells the dialog
    // apart in it — unique on the page as long as a dialog repeated in one
    // component is given its titleKey.
    $drawingComponent = app('livewire')->current();
    $titleId = 'ui-modal-title-'.substr(md5(implode('|', [
        $drawingComponent ? $drawingComponent->getId() : '',
        (string) $titleKey,
        (string) ($title ?? ''),
        $state,
        (string) $attributes->get('data-testid', ''),
    ])), 0, 16);
@endphp

<div
    {{ $attributes }}
    x-show="{{ $state }}"
    x-cloak
    x-transition:enter="motion-safe:transition-opacity motion-reduce:transition-none ease-out duration-200"
    x-transition:enter-start="opacity-0"
    x-transition:enter-end="opacity-100"
    x-transition:leave="motion-safe:transition-opacity motion-reduce:transition-none ease-in duration-150"
    x-transition:leave-start="opacity-100"
    x-transition:leave-end="opacity-0"
    x-on:click.stop
    @if ($closeOnEscape)
        {{-- Heard on the window before anything else is, and stopped there
             while the dialog is open: Escape is the dialog's, so a drawer or
             panel under it that listens for Escape stays as it is. --}}
        x-on:keydown.escape.window.capture="if ({{ $state }}) { {{ $state }} = false; $event.stopPropagation() }"
    @endif
    @if ($belowHeader)
        {{-- A page-level dialog sits under the sticky header (z-[60]), so its
             top must start where the header ends — measured, because the
             header grows on mobile and a dialog may live inside a panel. --}}
        x-effect="if ({{ $state }}) { $nextTick(() => rgPlaceModalBelowHeader($el)) }"
        x-on:resize.window="if ({{ $state }}) { rgPlaceModalBelowHeader($el) }"
        data-modal-below-header
        class="fixed inset-x-0 bottom-0 top-[var(--rg-modal-top,0px)] z-50 overflow-y-auto px-4 py-6 sm:px-6"
    @else
    class="fixed inset-0 z-50 overflow-y-auto px-4 py-6 sm:px-6{{ $sheetOnPhones ? ' rg-modal-sheet' : '' }}"
    @endif
    role="dialog"
    aria-modal="true"
    aria-labelledby="{{ $titleId }}"
>
    <div
        data-testid="modal-backdrop"
        class="fixed inset-0 bg-rg-overlay backdrop-blur-sm motion-safe:transition-opacity motion-reduce:transition-none"
        x-on:click.stop="{{ $state }} = false"
    ></div>

    {{-- This box covers the backdrop wherever the panel is not, so a click
         on the dimmed page lands here. It closes the dialog only when the
         press began here too: a drag that starts in a field and ends outside
         the panel is a selection, not a dismissal. --}}
    <div
        class="relative mx-auto flex min-h-full items-center justify-center"
        data-modal-frame
        x-data="{ pressedOutside: false }"
        x-on:pointerdown="pressedOutside = $event.target === $el"
        x-on:click.self="if (pressedOutside) { {{ $state }} = false }"
    >
        <div
            data-modal-panel
            class="relative w-full {{ $maxWidthClass }} {{ $allowOverflow ? 'overflow-visible' : 'overflow-hidden' }} rounded-rgCard border border-rg-border2 bg-rg-card text-rg-text shadow-rgPopover{{ $fitViewport ? ' flex max-h-[calc(100dvh-3rem)] flex-col' : '' }}"
            x-on:click.stop
            @if ($trapFocus && $autofocus) x-trap.noscroll="{{ $state }}" @elseif ($trapFocus) x-trap.noscroll.noautofocus="{{ $state }}" @endif
            @if ($sheetOnPhones) x-init="rgSheetSwipe($el, () => { {{ $state }} = false })" @endif
        >
            @if ($sheetOnPhones)
                {{-- Shown only while the dialog is a sheet: what it is pulled down by. --}}
                <div data-modal-handle data-modal-grab aria-hidden="true" class="shrink-0"></div>
            @endif
            <div @if ($sheetOnPhones) data-modal-grab @endif class="flex items-start justify-between gap-4 border-b border-rg-border px-5 py-4{{ $fitViewport ? ' shrink-0' : '' }}">
                <h2 id="{{ $titleId }}" @if ($titleText) x-text="{{ $titleText }} || @js((string) $title)" x-bind:dir="/\p{L}/u.test({{ $titleText }} || @js((string) $title)) ? 'auto' : null" @elseif ($titleDir === 'auto') {{ \App\Support\Locale\WrittenText::dir((string) $title) }} @elseif ($titleDir) dir="{{ $titleDir }}" @endif class="text-base font-semibold text-rg-text">
                    {{ $title }}
                </h2>

                <button
                    type="button"
                    class="cursor-pointer rounded-rgSm border border-rg-border2 bg-rg-card2 p-1 text-rg-text2 transition hover:text-rg-text focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent"
                    aria-label="{{ __('ui.a11y.close') }}"
                    data-testid="modal-close"
                    x-on:click="{{ $state }} = false"
                >
                    <x-ui.icon name="x" class="size-4" />
                </button>
            </div>

            {{-- A body that scrolls is also where anything positioned inside it is placed (relative): a
                 visually hidden field placed by the dialog instead would stick out below it, and focusing
                 a field would then scroll the whole dialog, header and close button with it. --}}
            <div class="px-5 py-4 text-sm text-rg-text2{{ $fitViewport ? ' relative min-h-0 overflow-y-auto overscroll-contain' : '' }}" data-modal-body @if ($fitViewport) data-testid="modal-body" @endif>
                {{ $slot }}
            </div>

            @isset($footer)
                <div class="flex items-center justify-end gap-3 border-t border-rg-border bg-rg-surface px-5 py-4{{ $fitViewport ? ' shrink-0' : '' }}">
                    {{ $footer }}
                </div>
            @endisset
        </div>
    </div>
</div>
