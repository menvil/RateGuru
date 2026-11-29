{{--
    The notice that the site measures visits, on the home page only and only
    until it is dismissed (MeasurementChoice::NOTICE_COOKIE): always low and
    wide, in the bottom left corner — one slim line on a phone; on a desktop
    over the foot of the sidebar, its page links, never the feed's pictures,
    with the shorter text while the sidebar is narrow; nothing dimmed behind
    it. OK, or Settings — which opens the switch on the
    Cookies page — remembers it for a year. Never on a game: nothing comes
    between a visitor and the game.
--}}
@use('App\Support\Privacy\MeasurementChoice')

<div
    x-data="{
        shown: true,
        remember() { document.cookie = '{{ MeasurementChoice::NOTICE_COOKIE }}=1; Max-Age={{ MeasurementChoice::LIFETIME_MINUTES * 60 }}; Path=/; SameSite=Lax'; },
    }"
    x-show="shown"
    class="fixed inset-x-2 bottom-2 z-[60] flex items-center gap-2 rounded-[9px] border border-rg-border2 bg-rg-card/95 py-1.5 ps-3 pe-1.5 shadow-rgPopover sm:inset-x-auto sm:bottom-4 sm:start-4 sm:max-w-[330px] sm:rounded-[10px] sm:py-2 sm:ps-3 sm:pe-2 lg:max-w-[max(240px,min(440px,calc(50vw-324px)))] lg:gap-1.5 lg:ps-2.5 lg:pe-1.5"
    role="region"
    aria-label="{{ __('ui.cookie_notice.label') }}"
    data-testid="cookie-notice"
>
    <p class="min-w-0 flex-1 text-xs leading-snug text-rg-text2">
        <span class="sm:hidden lg:inline xl:hidden">{{ __('ui.cookie_notice.short') }}</span>
        <span class="hidden sm:inline lg:hidden xl:inline">{{ __('ui.cookie_notice.text') }}</span>
        <a href="{{ route('pages.cookies') }}#cookie-settings" x-on:click="remember()" class="font-semibold text-rg-accent2 underline underline-offset-2 hover:text-rg-accent" data-testid="cookie-notice-settings">{{ __('ui.cookie_notice.settings') }}</a>
    </p>
    <button
        type="button"
        class="h-7 shrink-0 rounded-[7px] bg-rg-accent px-3 text-xs font-semibold text-white transition-colors hover:bg-rg-accentHover focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent focus-visible:ring-offset-2 focus-visible:ring-offset-rg-card"
        x-on:click="remember(); shown = false"
        data-testid="cookie-notice-ok"
    >{{ __('ui.cookie_notice.ok') }}</button>
</div>
