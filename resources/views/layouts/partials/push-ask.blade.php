{{--
    The window that asks a person to turn notifications on, at a good
    moment only (docs/architecture/push.md, "Asking"): a game's result, a
    duel won, the 5th vote in the feed, a visit on another day — never on a
    page's load. resources/js/push.js decides when; the browser's own
    question comes only after Notify me. Drawn only where notifications are
    offered, from the cache, as the layout read it ($asking, which also
    brings push.js into the head): a page that doesn't ask costs nothing.
--}}
@if ($asking !== null)
    <div
        x-data="rgPushAsk(@js([
            ...$asking,
            'texts' => [
                'game' => __('push.ask.game'),
                'feed' => __('push.ask.feed'),
                'any' => __('push.ask.any'),
                'ios' => __('push.ask.ios'),
                'done' => __('push.ask.done'),
            ],
        ]))"
        x-cloak
        x-show="open"
        x-transition.opacity
        role="dialog"
        aria-modal="false"
        aria-labelledby="rg-push-ask-title"
        {{-- Not modal, so it takes no focus: it is announced instead, and Escape closes it. --}}
        aria-live="polite"
        x-on:keydown.escape.window="open && notNow()"
        data-testid="push-ask"
        {{-- Above the bar of waiting votes while it shows, as the toasts are (it sets the room it takes). --}}
        {{-- Over the open post's panel (z-50), under the toasts (z-70). --}}
        class="fixed inset-x-3 bottom-[var(--rg-toast-bottom,1rem)] z-[55] mx-auto max-w-md rounded-rgCard border border-rg-border bg-rg-card p-4 shadow-rgPopover sm:inset-x-auto sm:end-4"
    >
        <div class="flex items-start gap-3">
            <x-ui.icon name="bell" class="mt-0.5 size-5 shrink-0 text-rg-accent" />
            <div class="min-w-0 flex-1">
                <p id="rg-push-ask-title" class="text-sm font-semibold text-rg-text" x-text="done ? texts.done : texts[variant].title"></p>
                <p class="mt-1 text-sm text-rg-text2" x-show="! done" x-text="texts[variant].body"></p>
                <ol class="mt-2 list-decimal space-y-1 ps-4 text-sm text-rg-text2" x-show="how" x-cloak>
                    <li>{{ __('push.ask.ios_share') }}</li>
                    <li>{{ __('push.ask.ios_open') }}</li>
                </ol>
            </div>
            <button type="button" class="shrink-0 text-rg-muted hover:text-rg-text" x-on:click="notNow()" aria-label="{{ __('push.ask.close') }}">
                <x-ui.icon name="x" class="size-4" />
            </button>
        </div>
        <div class="mt-3 flex justify-end gap-2" x-show="! done">
            <template x-if="! how">
                <x-ui.button variant="secondary" size="sm" x-on:click="notNow()" data-testid="push-ask-not-now">{{ __('push.ask.not_now') }}</x-ui.button>
            </template>
            <template x-if="variant !== 'ios'">
                <x-ui.button size="sm" x-on:click="notify()" x-bind:disabled="busy" data-testid="push-ask-notify">{{ __('push.ask.notify') }}</x-ui.button>
            </template>
            <template x-if="variant === 'ios' && ! how">
                <x-ui.button size="sm" x-on:click="showHow()">{{ __('push.ask.how') }}</x-ui.button>
            </template>
            <template x-if="how">
                <x-ui.button size="sm" x-on:click="notNow()">{{ __('push.ask.got_it') }}</x-ui.button>
            </template>
        </div>
    </div>
@endif
