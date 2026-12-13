{{--
    A new level's moment (LevelMoment): a small card over the page, once — the
    level and its name, Close and See your journey. Nothing when there is none.
--}}
<div>
    {{-- Shown: the notice is claimed now, not when the page was fetched ahead of a click. --}}
    @if ($pending !== null)
        <div x-init="$wire.claim()" hidden></div>
    @endif

    @if ($notificationId !== null)
        {{-- Gone before the page is kept for Back, and from a page the browser keeps whole: a moment shown once is never
             shown again from history. --}}
        <div
            x-data
            x-on:livewire:navigating.window="$el.remove()"
            x-on:pageshow.window="$event.persisted && $el.remove()"
            class="pointer-events-none fixed inset-x-0 bottom-0 z-50 flex justify-center px-4 pb-[max(1rem,env(safe-area-inset-bottom))] sm:bottom-auto sm:top-20"
            role="dialog"
            aria-modal="false"
            aria-labelledby="level-moment-title"
            data-testid="level-moment"
        >
            <div class="pointer-events-auto w-full max-w-sm rounded-rgCard border border-rg-accentBorder bg-rg-card p-5 text-center shadow-rgPopover">
                <p class="mx-auto mb-3 inline-flex size-12 items-center justify-center rounded-full bg-rg-accentSoft text-lg font-bold text-rg-accent" aria-hidden="true">{{ $level }}</p>
                <h2 id="level-moment-title" class="text-lg font-bold text-rg-text">{{ __('engagement.moment.title') }}</h2>
                <p class="mt-1 text-sm text-rg-text2">{{ __('engagement.moment.body', ['level' => $level, 'name' => $name]) }}</p>
                <div class="mt-4 flex flex-wrap justify-center gap-2">
                    <x-ui.button variant="secondary" size="sm" wire:click="seen">{{ __('engagement.moment.close') }}</x-ui.button>
                    <x-ui.button size="sm" wire:click="journey">{{ __('engagement.moment.see_journey') }}</x-ui.button>
                </div>
            </div>
        </div>
    @endif
</div>
