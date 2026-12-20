{{--
    The offer to install the site (docs/architecture/push.md, "Installing the
    app"), at the asking window's good moments and never beside it: the
    browser's own Install where it has one — Chrome, Edge — and how to add the
    site in Safari on an iPhone, an iPad or a Mac. resources/js/push.js
    decides when. Drawn only where installing is offered, from the cache, as
    the layout read it ($installing, which also brings push.js into the head).
--}}
@if ($installing !== null)
    <div
        x-data="rgAppInstall(@js($installing))"
        x-cloak
        x-show="open"
        x-transition.opacity
        role="dialog"
        aria-modal="false"
        aria-labelledby="rg-app-install-title"
        {{-- Not modal, so it takes no focus: it is announced instead, and Escape closes it. --}}
        aria-live="polite"
        x-on:keydown.escape.window="open && notNow()"
        data-testid="app-install"
        {{-- Read before Alpine starts: the browser's own Install is kept for the offer only on these devices. --}}
        data-platforms="{{ implode(',', $installing['platforms']) }}"
        {{-- Where the asking window sits: over the open post's panel (z-50), under the toasts (z-70). --}}
        class="fixed inset-x-3 bottom-[var(--rg-toast-bottom,1rem)] z-[55] mx-auto max-w-md rounded-rgCard border border-rg-border bg-rg-card p-4 shadow-rgPopover sm:inset-x-auto sm:end-4"
    >
        <div class="flex items-start gap-3">
            <x-ui.icon name="home" class="mt-0.5 size-5 shrink-0 text-rg-accent" />
            <div class="min-w-0 flex-1">
                <p id="rg-app-install-title" class="text-sm font-semibold text-rg-text">
                    <span x-show="! done">{{ __('push.install.title') }}</span>
                    <span x-show="done" x-cloak>{{ __('push.install.done') }}</span>
                </p>
                <p class="mt-1 text-sm text-rg-text2" x-show="! done && variant === 'prompt'">{{ __('push.install.body') }}</p>
                <p class="mt-1 text-sm text-rg-text2" x-show="! done && variant === 'ios'" x-cloak>{{ __('push.install.ios_body') }}</p>
                <p class="mt-1 text-sm text-rg-text2" x-show="! done && variant === 'mac'" x-cloak>{{ __('push.install.mac_body') }}</p>
                <ol class="mt-2 list-decimal space-y-1 ps-4 text-sm text-rg-text2" x-show="how && variant === 'ios'" x-cloak>
                    <li>{{ __('push.ask.ios_share') }}</li>
                    <li>{{ __('push.install.ios_open') }}</li>
                </ol>
                <p class="mt-2 text-sm text-rg-text2" x-show="how && variant === 'mac'" x-cloak>{{ __('push.install.mac_steps') }}</p>
            </div>
            <button type="button" class="shrink-0 text-rg-muted hover:text-rg-text" x-on:click="notNow()" aria-label="{{ __('push.ask.close') }}">
                <x-ui.icon name="x" class="size-4" />
            </button>
        </div>
        <div class="mt-3 flex justify-end gap-2" x-show="! done">
            <template x-if="! how">
                <x-ui.button variant="secondary" size="sm" x-on:click="notNow()">{{ __('push.ask.not_now') }}</x-ui.button>
            </template>
            <template x-if="variant === 'prompt'">
                <x-ui.button size="sm" x-on:click="install()" x-bind:disabled="busy" data-testid="app-install-button">{{ __('push.install.install') }}</x-ui.button>
            </template>
            <template x-if="variant !== 'prompt' && ! how">
                <x-ui.button size="sm" x-on:click="showHow()">{{ __('push.ask.how') }}</x-ui.button>
            </template>
            <template x-if="how">
                <x-ui.button size="sm" x-on:click="notNow()">{{ __('push.ask.got_it') }}</x-ui.button>
            </template>
        </div>
    </div>
@endif
