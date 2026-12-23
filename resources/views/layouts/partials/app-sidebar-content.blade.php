<nav class="space-y-1" aria-label="{{ __('ui.a11y.primary_nav') }}">
    @foreach ($navItems as $item)
        @if ($item['href'] === '#')
            <span
                aria-disabled="true"
                class="flex h-10 cursor-not-allowed items-center gap-3 rounded-rgControl border border-transparent px-3.5 text-[13.5px] font-semibold text-rg-text2 opacity-70"
            >
                <x-ui.icon :name="$item['icon']" class="size-4" />
                {{ $item['label'] }}
            </span>
        @else
            <a
                href="{{ $item['href'] }}"
                @if($item['testid']) data-testid="{{ $item['testid'] }}" @endif
                @if($item['active']) aria-current="page" @endif
                class="{{ $item['active'] ? 'border-rg-accentBorder bg-rg-accentSoft text-rg-text' : 'border-transparent text-rg-text2 hover:bg-rg-card hover:text-rg-text' }} flex h-10 items-center gap-3 rounded-rgControl border px-3.5 text-[13.5px] font-semibold transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent"
            >
                <x-ui.icon :name="$item['icon']" class="size-4" />
                {{ $item['label'] }}
            </a>
        @endif
    @endforeach
</nav>

<div class="mt-7">
    <p class="px-3 text-[11px] font-bold uppercase tracking-[0.12em] text-rg-muted">{{ __('ui.feed.categories_heading') }}</p>
    <div class="mt-3 space-y-1">
        @foreach ($categories as $category)
            <a
                href="{{ $category['href'] }}"
                @if($category['active']) aria-current="page" @endif
                class="{{ $category['active'] ? 'border-rg-accentBorder bg-rg-accentSoft text-rg-text' : 'border-transparent text-rg-text2 hover:bg-rg-card hover:text-rg-text' }} block rounded-rgControl border px-3.5 py-2 text-[13.5px] font-medium transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent"
            >
                <bdi>{{ $category['label'] }}</bdi>
            </a>
        @endforeach
    </div>
</div>

{{-- Only tags on published posts; with none, the section is left out rather than filled with made-up ones. --}}
@if ($topTags !== [])
    <div class="mt-7">
        <p class="px-3 text-[11px] font-bold uppercase tracking-[0.12em] text-rg-muted">{{ __('ui.nav.top_tags_heading') }}</p>
        <div class="mt-3 flex flex-wrap gap-2 px-3">
            @foreach ($topTags as $tag)
                <a
                    href="{{ $tag['href'] }}"
                    @if($tag['active']) aria-current="page" @endif
                    {{-- Read its own way, as a post's tag links are, so the "#" stays in front of the name. --}}
                    dir="auto"
                    class="{{ $tag['active'] ? 'border-rg-accentBorder bg-rg-accentSoft text-rg-text' : 'border-rg-border bg-rg-card text-rg-text2 hover:border-rg-accent hover:text-rg-text' }} rounded-rgPill border px-2.5 py-1 text-xs font-semibold transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent"
                >
                    {{ $tag['label'] }}
                </a>
            @endforeach
        </div>
    </div>
@endif

@if ($cookieNotice ?? false)
    {{-- The cookie notice, on a narrower desktop, stands right above the page
         links, in the flow: it takes the sidebar's empty room and never lies
         over a link. Its holder keeps the auto margin that pushes the links
         down, so they stay at the foot once the notice is closed. Sticky: on
         a screen too short for the whole sidebar it waits at the foot of the
         visible part, until scrolling brings it to its place. Only the
         desktop sidebar passes it; the phone menu does not. --}}
    <div class="sticky bottom-0 z-10 mt-auto">
        <x-cookie-notice place="sidebar" />
    </div>
@endif

<div @class(['border-t border-rg-border pt-4 flex flex-wrap gap-x-3 gap-y-2 px-3 text-xs text-rg-muted', 'mt-auto' => ! ($cookieNotice ?? false)])>
    <a href="{{ route('pages.about') }}" class="transition hover:text-rg-text focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent">{{ __('ui.nav.about') }}</a>
    <a href="{{ route('pages.terms') }}" class="transition hover:text-rg-text focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent">{{ __('ui.nav.terms') }}</a>
    <a href="{{ route('pages.privacy') }}" class="transition hover:text-rg-text focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent">{{ __('ui.nav.privacy') }}</a>
    <a href="{{ route('pages.cookies') }}" class="transition hover:text-rg-text focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent">{{ __('ui.nav.cookies') }}</a>
    {{-- A member chooses there what their bell tells them; a guest, only what this device gets. --}}
    @if(auth()->check() || \App\Models\PushSetting::offeredTo(null))
        <a href="{{ route('push.settings') }}" data-testid="sidebar-push-settings" class="transition hover:text-rg-text focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent">{{ __('push.menu') }}</a>
    @endif
    <a href="{{ route('pages.guidelines') }}" class="transition hover:text-rg-text focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent">{{ __('ui.nav.guidelines') }}</a>
    <a href="{{ route('pages.copyright') }}" class="transition hover:text-rg-text focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent">{{ __('ui.nav.copyright') }}</a>
    <a href="{{ route('pages.contact') }}" class="transition hover:text-rg-text focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent">{{ __('ui.nav.contact') }}</a>
    {{-- The SFW feed by an ordinary link, which crawlers follow (FeedPage::SFW_ROUTE). --}}
    <a href="{{ route(\App\Livewire\Feed\FeedPage::SFW_ROUTE) }}" data-testid="sidebar-sfw-feed" class="transition hover:text-rg-text focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent">{{ __('seo.sfw_feed.title') }}</a>
</div>
