{{--
    The notice that the site measures visits, on the home page only and only
    until it is dismissed (MeasurementChoice::NOTICE_COOKIE). It is there to
    be found, not to be noticed: muted text, a quiet OK, nothing dimmed
    behind it, and it takes room the photos do not use whenever there is
    some. On a screen wide enough to leave a margin beside the page it sits
    in the margin's bottom corner, clear of the page; on a narrower desktop
    it covers the foot of the sidebar, its page links; on a narrower screen
    with room beside the feed — a phone turned sideways, its photos no wider
    than the screen is tall — it stands in that room. Without any, it is one
    slim line at the bottom of a phone, or a small card in the bottom corner
    of a tablet. OK, or Settings — which opens the switch on the Cookies
    page — remembers it for a year. Never on a game: nothing comes between a
    visitor and the game.
--}}
@use('App\Support\Privacy\MeasurementChoice')

<div
    x-data="{
        shown: true,
        room: null,
        remember() { document.cookie = '{{ MeasurementChoice::NOTICE_COOKIE }}=1; Max-Age={{ MeasurementChoice::LIFETIME_MINUTES * 60 }}; Path=/; SameSite=Lax'; },
        measure() {
            const feed = document.querySelector('[data-feed-column]');
            if (! feed || window.matchMedia('(min-width: 1024px)').matches) { this.room = null; return; }
            const box = feed.getBoundingClientRect();
            const room = document.documentElement.dir === 'rtl' ? document.documentElement.clientWidth - box.right : box.left;
            this.room = room >= 180 ? Math.floor(room) : null;
        },
    }"
    x-init="
        measure();
        window.addEventListener('resize', () => measure());
        const feed = document.querySelector('[data-feed-column]');
        if (feed && window.ResizeObserver) { new ResizeObserver(() => measure()).observe(feed); }
    "
    x-show="shown"
    x-bind:class="room !== null && 'flex-col items-stretch'"
    x-bind:style="room !== null ? { insetInlineStart: '12px', insetInlineEnd: 'auto', width: (room - 24) + 'px', maxWidth: 'none', padding: '10px' } : {}"
    class="fixed inset-x-2 bottom-2 z-[60] flex items-center gap-2 rounded-[9px] border border-rg-border bg-rg-card/95 py-1.5 ps-3 pe-1.5 sm:inset-x-auto sm:bottom-4 sm:start-4 sm:max-w-[330px] sm:rounded-[10px] sm:py-2 sm:ps-3 sm:pe-2 lg:start-[max(1rem,calc((100%-1440px)/2+1rem))] lg:bottom-5 lg:w-[208px] lg:max-w-none lg:flex-col lg:items-stretch lg:p-2.5 min-[120rem]:start-4 min-[120rem]:bottom-4"
    role="region"
    aria-label="{{ __('ui.nav.cookies') }}"
    data-testid="cookie-notice"
>
    <p class="min-w-0 flex-1 text-xs leading-snug text-rg-muted">
        <span class="sm:hidden">{{ __('ui.cookie_notice.short') }}</span>
        <span class="hidden sm:inline">{{ __('ui.cookie_notice.text') }}</span>
        <a href="{{ route('pages.cookies') }}#cookie-settings" x-on:click="remember()" class="text-rg-text2 underline underline-offset-2 hover:text-rg-text" data-testid="cookie-notice-settings">{{ __('ui.cookie_notice.settings') }}</a>
    </p>
    <button
        type="button"
        x-bind:class="room !== null && 'self-end'"
        class="h-7 shrink-0 rounded-[7px] border border-rg-border2 px-3 text-xs font-medium text-rg-text2 transition-colors hover:bg-rg-cardHover hover:text-rg-text focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent focus-visible:ring-offset-2 focus-visible:ring-offset-rg-card lg:self-end"
        x-on:click="remember(); shown = false"
        data-testid="cookie-notice-ok"
    >{{ __('ui.cookie_notice.ok') }}</button>
</div>
