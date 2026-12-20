{{--
    The notice that the site measures visits, on the home page only and only
    until it is dismissed (MeasurementChoice::NOTICE_COOKIE). It is there to
    be found, not to be noticed: muted text, a quiet OK, nothing dimmed
    behind it, one line where it fits and two where it does not, never a
    tall box, and it covers neither the photos nor any link.

    Two places, one shown at a time:
    - "floating", fixed to the screen. On a screen wide enough to leave a
      margin beside the page (120rem, 1920px, and up) it sits in that
      margin's bottom corner, as wide as the margin allows up to one line.
      On a phone turned sideways — its photos no wider than the screen is
      tall — it stands in the room beside the feed. Otherwise it is one slim
      line at the bottom of a phone, or a small card in the bottom corner of
      a tablet. Hidden on a narrower desktop, where the sidebar holds it.
    - "sidebar", in the sidebar's flow right above its page links, on a
      desktop narrower than that: it takes the sidebar's empty room and,
      being in the flow, never lies over a link.

    Floating, it lies over a post open over the feed (z-50) but under the
    header's z-[60], where the sign-in dialog is: on a phone that dialog comes
    up from the bottom, and the notice must not cover its buttons.

    OK in either closes both; OK, or Settings — which opens the switch on the
    Cookies page — remembers it for a year. Never on a game: nothing comes
    between a visitor and the game.
--}}
@props(['place' => 'floating'])
@use('App\Support\Privacy\MeasurementChoice')

@php($inSidebar = $place === 'sidebar')

<div
    x-data="{
        shown: true,
        room: null,
        observer: null,
        remember() { document.cookie = '{{ MeasurementChoice::NOTICE_COOKIE }}=1; Max-Age={{ MeasurementChoice::LIFETIME_MINUTES * 60 }}; Path=/; SameSite=Lax'; },
        close() { this.remember(); this.shown = false; this.$dispatch('rg-cookie-notice-closed'); },
        measure() {
            const feed = document.querySelector('[data-feed-column]');
            if (! feed || window.matchMedia('(min-width: 1024px)').matches) { this.room = null; return; }
            const box = feed.getBoundingClientRect();
            const room = document.documentElement.dir === 'rtl' ? document.documentElement.clientWidth - box.right : box.left;
            this.room = room >= 180 ? Math.floor(room) : null;
        },
        // A page left by wire:navigate keeps nothing of this notice alive: its listeners go with it.
        destroy() { this.observer?.disconnect(); },
    }"
    @unless ($inSidebar)
        x-init="
            measure();
            const feed = document.querySelector('[data-feed-column]');
            if (feed && window.ResizeObserver) { observer = new ResizeObserver(() => measure()); observer.observe(feed); }
        "
        x-on:resize.window="measure()"
        x-bind:style="room !== null ? { insetInlineStart: '6px', insetInlineEnd: 'auto', width: (room - 12) + 'px', maxWidth: 'none', paddingInlineStart: '6px', paddingInlineEnd: '3px' } : {}"
    @endunless
    x-show="shown"
    x-on:rg-cookie-notice-closed.window="shown = false"
    @class([
        'border border-rg-border bg-rg-card',
        'mb-3 hidden rounded-[9px] py-1.5 ps-2.5 pe-1.5 lg:block min-[120rem]:hidden' => $inSidebar,
        'fixed start-1.5 bottom-1.5 z-[59] max-w-[calc(100%-0.75rem)] rounded-[9px] bg-rg-card/95 py-1.5 ps-2 pe-1 sm:bottom-4 sm:start-4 sm:max-w-[440px] sm:rounded-[10px] sm:ps-3 sm:pe-2 lg:hidden min-[120rem]:block min-[120rem]:max-w-[min(440px,calc(50vw-752px))]' => ! $inSidebar,
    ])
    role="region"
    aria-label="{{ __('ui.nav.cookies') }}"
    data-testid="{{ $inSidebar ? 'cookie-notice-sidebar' : 'cookie-notice' }}"
>
    {{-- OK closes the text's last line rather than standing beside it: the
         text keeps the whole width, which is what holds it to one line or
         two, and the box is only as wide as that. Settings and OK wrap
         together, so OK never stands alone on a line. In the narrow room
         beside a sideways phone's feed the type is a size smaller, for the
         same two lines. --}}
    <p class="text-xs leading-5 text-rg-muted" x-bind:class="room !== null && 'text-[11px]!'">
        @if ($inSidebar)
            <span>{{ __('ui.cookie_notice.short') }}</span>
        @else
            <span class="sm:hidden min-[120rem]:inline" x-bind:class="room !== null && 'inline!'">{{ __('ui.cookie_notice.short') }}</span>
            <span class="hidden sm:inline min-[120rem]:hidden" x-bind:class="room !== null && 'hidden!'">{{ __('ui.cookie_notice.text') }}</span>
        @endif
        <span class="whitespace-nowrap"><a href="{{ route('pages.cookies') }}#cookie-settings" x-on:click="remember()" class="text-rg-text2 underline underline-offset-2 hover:text-rg-text" data-testid="{{ $inSidebar ? 'cookie-notice-sidebar-settings' : 'cookie-notice-settings' }}">{{ __('ui.cookie_notice.settings') }}</a>
        <button
            type="button"
            class="ms-0.5 inline-flex h-6 items-center rounded-[7px] border border-transparent bg-rg-accent px-2 align-middle text-xs font-semibold text-rg-onAccent transition-colors hover:bg-rg-accentHover focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent focus-visible:ring-offset-2 focus-visible:ring-offset-rg-card"
            x-bind:class="room !== null && 'text-[11px]!'"
            x-on:click="close()"
            data-testid="{{ $inSidebar ? 'cookie-notice-sidebar-ok' : 'cookie-notice-ok' }}"
        >{{ __('ui.cookie_notice.ok') }}</button></span>
    </p>
</div>
