{{--
    A new level's or a medal's moment (EngagementMoment): a small card over the
    page, once — the level and its name, the medal and its picture, or how many
    medals came together — with Close and the way to what it says.
--}}
<div>
    {{-- Shown: the notice is claimed now, not when the page was fetched ahead of a click. --}}
    @if ($due)
        <div x-init="$wire.claim()" hidden></div>
    @endif

    @if ($notices !== [])
        {{-- Gone before the page is kept for Back, and from a page the browser keeps whole: a moment shown once is never
             shown again from history. --}}
        <div
            x-data
            x-on:livewire:navigating.window="$el.remove()"
            x-on:pageshow.window="$event.persisted && $el.remove()"
            class="pointer-events-none fixed inset-x-0 bottom-0 z-50 flex justify-center px-4 pb-[max(1rem,env(safe-area-inset-bottom))] sm:bottom-auto sm:top-20"
            role="dialog"
            aria-modal="false"
            aria-labelledby="engagement-moment-title"
            data-testid="engagement-moment"
        >
            <div class="pointer-events-auto w-full max-w-sm rounded-rgCard border border-rg-accentBorder bg-rg-card p-5 text-center shadow-rgPopover">
                @if ($kind === 'level')
                    <p class="mx-auto mb-3 inline-flex size-12 items-center justify-center rounded-full bg-rg-accentSoft text-lg font-bold text-rg-accent" aria-hidden="true">{{ $what['level'] }}</p>
                    <h2 id="engagement-moment-title" class="text-lg font-bold text-rg-text">{{ __('engagement.moment.title') }}</h2>
                    <p class="mt-1 text-sm text-rg-text2">{{ __('engagement.moment.body', ['level' => $what['level'], 'name' => $levelName]) }}</p>
                @elseif ($kind === 'medal' && $medal !== null)
                    <div class="mb-3 flex justify-center">@include('engagement.medal-art', ['art' => $medal['art'], 'artAvif' => $medal['artAvif'] ?? null, 'tier' => $medal['tier'], 'size' => 72, 'alt' => $medal['name']])</div>
                    <h2 id="engagement-moment-title" class="text-lg font-bold text-rg-text">{{ __('engagement.moment.medal_title') }}</h2>
                    <p class="mt-1 text-sm font-semibold text-rg-text">{{ $medal['name'].($medal['tierName'] !== null ? ' · '.$medal['tierName'] : '') }}</p>
                    <p class="mt-1 text-xs text-rg-muted">{{ $medal['description'] }}</p>
                @else
                    <h2 id="engagement-moment-title" class="text-lg font-bold text-rg-text">{{ __('engagement.moment.medals_title') }}</h2>
                    <p class="mt-1 text-sm text-rg-text2">{{ __('engagement.medals_earned', ['count' => \App\Support\Locale\LocalNumber::format((int) ($what['count'] ?? 0))]) }}</p>
                @endif
                <div class="mt-4 flex flex-wrap justify-center gap-2">
                    <x-ui.button variant="secondary" size="sm" wire:click="seen">{{ __('engagement.moment.close') }}</x-ui.button>
                    <x-ui.button size="sm" wire:click="follow">{{ $kind === 'level' ? __('engagement.moment.see_journey') : __('engagement.moment.see_medals') }}</x-ui.button>
                </div>
            </div>
        </div>
    @endif
</div>
