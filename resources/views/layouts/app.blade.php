<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ app(\App\Support\Locale\LocaleManager::class)->direction() }}" data-theme="{{ $appliedTheme }}" data-theme-preference="{{ $themePreference }}" data-theme-source="{{ $themeSource }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        {{-- Pictures come from a host of their own: its connection opens while the page is still being read. --}}
        @if (($mediaUrl = $projectSettings->mediaUrl()) !== null)
            <link rel="preconnect" href="{{ $mediaUrl }}">
        @endif
        {{-- And so do its scripts, styles and fonts. --}}
        @if (($builtFilesHost = app(\App\Support\Assets\BuiltFiles::class)->host()) !== null)
            <link rel="preconnect" href="{{ $builtFilesHost }}" crossorigin>
        @endif
        @auth
            {{-- The zone Engagement counts the member's days in; the page sends their browser's when it differs (resources/js/timezone.js). --}}
            <meta name="rg-timezone" content="{{ auth()->user()->timezone ?? '' }}">
            {{-- What the page connects with to hear of a new notice as it happens (resources/js/live-updates.js), while that is switched on. --}}
            @if ($liveUpdates = app(\App\Support\LiveUpdates\LiveUpdates::class)->pageFor(auth()->user()))
                <meta name="rg-live-updates" content="{{ json_encode($liveUpdates) }}">
            @endif
        @endauth
        {{-- What the page says of a request that failed (resources/js/failed-requests.js); while debugging, Livewire shows the failure itself. --}}
        <meta name="rg-failed-request" content="{{ json_encode(array_filter([
            'expired' => __('ui.errors.expired_confirm'),
            'limited' => __('ui.rate_limit.default'),
            'unavailable' => __('ui.errors.unavailable_description'),
            'failed' => config('app.debug') ? null : __('ui.errors.failed_toast'),
        ])) }}">
        @include('layouts.partials.google-sign-in')
        @if ($trafficArrival = app(\App\Support\Traffic\Capture\TrafficArrival::class)->pending())
            <meta name="rg-arrival" content="{{ $trafficArrival }}">
        @endif
        {{-- An arriving page measures what its visitor sees and does while that is switched on (traffic.js). --}}
        @if (app(\App\Support\Traffic\Capture\TrafficArrival::class)->arrived() && \App\Models\TrafficSetting::captureFlags()['presence'])
            @include('layouts.partials.presence-meta')
        @endif

        @php
            // A Livewire page's ->title(), or a view's section; a section comes back escaped, so it is unescaped first and the tab reads "Tom & Jerry", not "Tom &amp; Jerry". Every title ends with the site's name (PageMeta).
            $pageTitle = \App\Support\Seo\PageMeta::title(filled($title ?? null) ? (string) $title : html_entity_decode(strip_tags($__env->yieldContent('title')), ENT_QUOTES | ENT_HTML5), $projectSettings);
            // A page's description given by its component or a section; a page that writes its own meta (a post's, a game's) gives neither.
            $pageDescription = \App\Support\Seo\PageMeta::description(filled($metaDescription ?? null) ? (string) $metaDescription : html_entity_decode(strip_tags($__env->yieldContent('description')), ENT_QUOTES | ENT_HTML5));
        @endphp
        <title>{{ $pageTitle }}</title>
        @if ($pageDescription !== null && $pageDescription !== '')
            <meta name="description" content="{{ $pageDescription }}">
        @endif
        {{-- Its address in search results and its card where it is shared: the site's, unless the page names its own (a post's, a game's). --}}
        @sectionMissing('own-share-meta')
            @include('layouts.partials.share-meta', ['shareTitle' => $pageTitle, 'shareDescription' => $pageDescription])
        @endif

        @include('layouts.partials.favicons')

        @stack('meta')

        <script>{!! file_get_contents(resource_path('js/theme-bootstrap.js')) !!}</script>

        {{-- The site's styles, written into the page so it is drawn without waiting for a file of its own
             (App\Support\Assets\InlineStyles); then its bundle, Livewire and Alpine in it; Livewire starts once the
             scripts below have run. --}}
        @inlineStyles('resources/css/app.css')
        @vite('resources/js/app.js')
        {{-- What only some pages draw, after the site's own styles so it joins their layers: a game's (game.css), pushed
             once by whatever shows a game and written into the page as the site's are, so a page wire:navigate
             brings in has it before Livewire draws that page. --}}
        @stack('page-styles')

        @php
            // The offers to turn notifications on and to install the site, at the foot of the page
            // (layouts.partials.push-ask, app-install), read once for both.
            $pushAsking = \App\Models\PushSetting::askingFor(auth()->user());
            $appInstalling = \App\Models\PushSetting::installingFor(auth()->user());
        @endphp
        {{-- What only some pages run: the offers' and the notification settings' push.js, a game's rounds
             (page-scripts). In the head, so a page wire:navigate brings in has them before Alpine draws it. --}}
        @if ($pushAsking !== null || $appInstalling !== null || request()->routeIs('push.settings', 'profile.edit'))
            @vite('resources/js/push.js')
        @endif
        @stack('page-scripts')

        @livewireStyles
    </head>
    <body class="min-h-screen bg-rg-bg font-sans text-rg-text antialiased">
        @php
            $searchClearUrl = route('feed', request()->except(['search', 'page']));
            // A focused page — a game — draws its own bar: it leaves out the
            // header, the navigation, the search and the post panel, and keeps
            // the sign-in dialog and the toasts.
            $focused = (bool) ($focused ?? false);
            // That the site measures visits: on the home page only, until it is
            // dismissed. The sidebar holds it on a narrower desktop.
            $cookieNoticeDue = request()->routeIs('feed', \App\Livewire\Feed\FeedPage::SFW_ROUTE) && ! \App\Support\Privacy\MeasurementChoice::noticeSeen(request());
        @endphp
        <div
            class="min-h-screen"
            x-data="{ mobileNavOpen: false, mobileSearchOpen: @js(filled(request('search'))) }"
        >
            @unless ($focused)
            {{-- z-[60]: must sit above the post-detail overlay (z-50), or the header's own
                 dropdowns (user menu, notifications, search suggestions) open invisibly
                 behind the open panel — they cannot escape the header's stacking context. --}}
            <header class="sticky top-0 z-[60] border-b border-rg-border bg-rg-topbar" data-app-header data-testid="app-header">
                {{-- The optional controls (data-header-fit, the higher the more important)
                     are shown as far as the row has room, by resources/js/header-fit.js,
                     inlined below the header; their breakpoint classes lay the row out
                     until it has run. The language and theme switchers are always shown
                     from the desktop width (data-header-fit-always), where the menu that
                     also holds them is gone. The brand's full size comes before all of
                     them: it is made smaller only once they are all put away. On a phone
                     the gaps and the row's ends are tight, for the brand's sake. --}}
                <div class="rg-app-header-layout mx-auto flex h-[60px] w-full max-w-[1440px] items-center gap-1 px-2 sm:gap-2 sm:px-4" data-header-fit-row>
                    <button
                        type="button"
                        class="rg-tap grid size-9 shrink-0 cursor-pointer place-items-center rounded-rgControl border border-rg-border2 bg-rg-card text-rg-text2 transition hover:text-rg-text focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent lg:hidden"
                        aria-label="{{ __('ui.nav.open_menu') }}"
                        data-testid="mobile-nav-trigger"
                        x-on:click="mobileNavOpen = true"
                    >
                        <x-ui.icon name="menu" class="size-5" />
                    </button>

                    {{-- The brand, and beside it which posts the site shows: the mode reads
                         as the site's own state, on the brand's baseline and the row's gap away
                         from it at every width. The mode is one of the row's optional controls;
                         below the desktop width the drawer also holds it, from there on only here. --}}
                    <div class="flex min-w-0 shrink items-baseline gap-1 sm:gap-2" data-testid="site-brand-group">
                        {{-- Drawn at 22px, the drawer's size too, wherever its whole name fits beside
                             the controls that are always shown; where it does not, the fit steps it
                             down to the largest size that does, no lower than 15px. The breakpoint
                             sizes stand until the fit has run, and without JavaScript. --}}
                        <a href="{{ url('/') }}" class="min-w-0 shrink rounded-rgControl px-1 py-1 text-[17px] font-extrabold tracking-tight text-rg-text transition-colors hover:text-rg-accent focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent focus-visible:ring-offset-2 focus-visible:ring-offset-rg-bg sm:px-2 sm:text-[22px]" data-testid="site-brand" data-header-fit-brand-size="22" data-header-fit-brand-min-size="15">
                            {{-- As wide as the name and no wider, at the start of the line: the name
                                 reads its own way (x-brand-wordmark), and a box of the column's width
                                 would put a Latin name at its left on a page read right to left. --}}
                            <x-brand-wordmark class="block w-fit max-w-full truncate" data-header-fit-brand />
                        </a>

                        <div class="hidden sm:block" data-testid="header-content-mode" data-header-fit="7" data-header-fit-display="block" data-header-fit-always="(min-width: 1024px)">
                            <x-content-mode-switcher />
                        </div>
                    </div>

                    <x-ui.search-form
                        :action="route('feed')"
                        :value="request('search')"
                        :clear-url="$searchClearUrl"
                        clear-test-id="desktop-search-clear"
                        auto-submit
                        data-testid="app-header-search"
                        data-header-fit-search="240"
                        x-data
                        class="relative hidden w-full max-w-[520px] justify-self-center lg:block"
                    />

                    <button
                        type="button"
                        class="rg-tap ms-auto grid size-9 shrink-0 cursor-pointer place-items-center rounded-rgControl border border-rg-border2 bg-rg-card text-rg-text2 transition hover:text-rg-text focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent lg:hidden"
                        aria-label="{{ __('ui.feed.search_label') }}"
                        aria-controls="mobile-search-row"
                        data-testid="mobile-search-trigger"
                        x-on:click="mobileSearchOpen = ! mobileSearchOpen"
                        x-bind:aria-expanded="mobileSearchOpen"
                    >
                        <x-ui.icon name="search" class="size-4" />
                    </button>

                    @auth
                        <div
                            x-data="{ open: false }"
                            @keydown.escape.window="open = false"
                            @post-uploaded.window="open = false"
                            class="flex shrink-0 items-center justify-end gap-2 max-[359px]:gap-1 lg:gap-3 lg:justify-self-end"
                            data-testid="header-auth-actions"
                        >
                            @if($projectSettings->featureFlag('allow_user_uploads'))
                            {{-- Its words are shown where the row has room: the name is said either
                                 way. Without them it is square (rg-header-icon-button). --}}
                            <x-ui.button
                                class="rg-header-icon-button"
                                data-testid="open-upload-button"
                                aria-label="{{ $projectSettings->uploadCtaLabel() }}"
                                x-on:click="open = true; $dispatch('upload-modal-opened')"
                                elevated
                            >
                                <x-ui.icon name="upload" class="size-4" />
                                <span class="hidden sm:inline" data-header-fit="4" data-header-fit-display="inline"><bdi>{{ $projectSettings->uploadCtaLabel() }}</bdi></span>
                            </x-ui.button>
                            @endif

                            {{-- Its list is asked for when it is opened, not on every page (NotificationBell::$listShown). --}}
                            <livewire:notifications.notification-bell :list-shown="false" />

                            {{-- Below the desktop width the drawer also holds both; from there on only here, where a guest has them too. --}}
                            @if (app(\App\Support\Locale\LocaleManager::class)->offersChoice())
                                <div class="hidden lg:block" data-header-fit="3" data-header-fit-display="block" data-header-fit-always="(min-width: 1024px)">
                                    <x-locale-switcher />
                                </div>
                            @endif

                            <div class="hidden lg:block" data-testid="desktop-header-theme" data-header-fit="2" data-header-fit-display="block" data-header-fit-always="(min-width: 1024px)">
                                <x-theme-switcher :preference="$themePreference" />
                            </div>

                            <div
                                x-data="{ userMenuOpen: false }"
                                class="relative"
                                @click.outside="userMenuOpen = false"
                                @keydown.escape.window="userMenuOpen = false"
                                @close-header-user-menu.window="userMenuOpen = false"
                            >
                                <button
                                    type="button"
                                    data-testid="header-user-menu-trigger"
                                    aria-label="{{ __('ui.a11y.open_user_menu') }}"
                                    aria-haspopup="true"
                                    :aria-expanded="userMenuOpen"
                                    @click="$dispatch('close-notification-menu'); userMenuOpen = ! userMenuOpen"
                                    class="rg-tap inline-flex size-9 shrink-0 cursor-pointer items-center justify-center rounded-full transition hover:ring-2 hover:ring-rg-accent/40 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent focus-visible:ring-offset-2 focus-visible:ring-offset-rg-bg"
                                >
                                    <x-ui.avatar
                                        :src="auth()->user()->resolved_avatar_url"
                                        :srcset="auth()->user()->resolved_avatar_srcset"
                                        :avif-srcset="auth()->user()->resolved_avatar_avif_srcset"
                                        :name="auth()->user()->name ?: auth()->user()->username"
                                        color="purple"
                                        size="lg"
                                        loading="eager"
                                    />
                                </button>

                                <div
                                    x-cloak
                                    x-show="userMenuOpen"
                                    x-transition:enter="transition ease-out duration-150"
                                    x-transition:enter-start="opacity-0 scale-95"
                                    x-transition:enter-end="opacity-100 scale-100"
                                    x-transition:leave="transition ease-in duration-100"
                                    x-transition:leave-start="opacity-100 scale-100"
                                    x-transition:leave-end="opacity-0 scale-95"
                                    data-testid="header-user-menu"
                                    class="absolute inset-e-0 z-50 mt-2 w-52 ltr:origin-top-right rtl:origin-top-left rounded-rgCard border border-rg-border bg-rg-card p-1 text-sm text-rg-text shadow-rgPopover ring-1 ring-rg-borderSoft"
                                    style="display: none;"
                                >
                                    <a
                                        href="{{ $profileHref }}"
                                        data-testid="header-profile-link"
                                        class="flex items-center gap-2 rounded-rgSm px-3 py-2 text-sm font-medium text-rg-text2 transition hover:bg-rg-card2 hover:text-rg-text"
                                    >
                                        {{ __('ui.nav.profile') }}
                                    </a>

                                    @if(app(\App\Support\Engagement\EngagementOnSite::class)->isForMember(auth()->user()))
                                    <a
                                        href="{{ route('account.journey') }}"
                                        data-testid="nav-guru-journey"
                                        class="flex items-center gap-2 rounded-rgSm px-3 py-2 text-sm font-medium text-rg-text2 transition hover:bg-rg-card2 hover:text-rg-text"
                                    >
                                        {{ __('engagement.journey.title') }}
                                    </a>
                                    @endif

                                    @if($projectSettings->featureFlag('show_saved_posts'))
                                    <a
                                        href="{{ route('saved-posts.index') }}"
                                        data-testid="nav-saved-posts"
                                        class="flex items-center gap-2 rounded-rgSm px-3 py-2 text-sm font-medium text-rg-text2 transition hover:bg-rg-card2 hover:text-rg-text"
                                    >
                                        {{ __('saved_posts.saved_posts') }}
                                    </a>
                                    @endif

                                    <a
                                        href="{{ route('posts.recently-deleted') }}"
                                        data-testid="nav-recently-deleted"
                                        class="flex items-center gap-2 rounded-rgSm px-3 py-2 text-sm font-medium text-rg-text2 transition hover:bg-rg-card2 hover:text-rg-text"
                                    >
                                        {{ __('ui.recently_deleted.title') }}
                                    </a>

                                    <div class="my-1 border-t border-rg-border"></div>

                                    <form method="POST" action="{{ route('logout') }}">
                                        @csrf
                                        <button
                                            type="submit"
                                            class="flex w-full cursor-pointer items-center gap-2 rounded-rgSm px-3 py-2 text-start text-sm font-medium text-rg-text2 transition hover:bg-rg-card2 hover:text-rg-text"
                                        >
                                            {{ __('ui.nav.log_out') }}
                                        </button>
                                    </form>
                                </div>
                            </div>

                            @if($projectSettings->featureFlag('allow_user_uploads'))
                            {{-- Fixed over the page, so no item of this row: a box around it would
                                 be one, empty, and still take a gap from the brand. --}}
                            <x-ui.modal :title="$projectSettings->uploadCtaLabel()" title-dir="auto" size="lg" data-testid="upload-modal" allow-overflow>
                                {{-- Drawn the first time it is opened, not on every page (UploadPostForm::$opened). --}}
                                <livewire:feed.upload-post-form :opened="false" />
                            </x-ui.modal>
                            @endif
                        </div>
                    @else
                        <div
                            class="flex shrink-0 items-center justify-end gap-2 max-[359px]:gap-1 lg:justify-self-end"
                            data-testid="header-guest-actions"
                        >
                            @if($projectSettings->featureFlag('allow_user_uploads'))
                                {{-- The most important of a guest's optional controls, and its words one
                                     of their own: the narrowest phones put it away for the brand's
                                     full size. It leads only to the sign-up dialog, which Log in
                                     reaches as well. Without its words it is square
                                     (rg-header-icon-button). --}}
                                <x-ui.button
                                    class="rg-header-icon-button"
                                    data-testid="guest-upload-button"
                                    data-auth-trigger="upload"
                                    data-header-fit="8"
                                    data-header-fit-display="inline-flex"
                                    x-on:click="rgOpenAuthModal($event, 'register', {{ \Illuminate\Support\Js::from(route('register')) }})"
                                    elevated
                                    aria-label="{{ $projectSettings->uploadCtaLabel() }}"
                                >
                                    <x-ui.icon name="upload" class="size-4" />
                                    <span class="hidden lg:inline" data-header-fit="4" data-header-fit-display="inline"><bdi>{{ $projectSettings->uploadCtaLabel() }}</bdi></span>
                                </x-ui.button>
                            @endif

                            @if (Route::has('register'))
                                {{-- Real links on purpose: without JavaScript, in a new tab, or on a page
                                     that has no dialog, they lead to the standalone pages. A plain click
                                     opens the dialog instead.

                                     Log in is always shown. Sign up comes after the upload button among
                                     the rest, shown wherever the row has room beside the brand at its
                                     full size — a narrow phone may have room for Log in alone. The
                                     sign-in dialog and page both offer the way to sign up. --}}
                                <a
                                    href="{{ route('register') }}"
                                    data-testid="header-register-link"
                                    data-auth-trigger="header_signup"
                                    data-header-fit="6"
                                    data-header-fit-display="inline-flex"
                                    x-on:click="rgOpenAuthModal($event, 'register')"
                                    class="hidden sm:inline-flex h-[38px] cursor-pointer items-center justify-center gap-2 rounded-rgControl bg-rg-accent px-4 text-[13px] font-semibold text-rg-onAccent transition-colors hover:bg-rg-accentHover focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent focus-visible:ring-offset-2 focus-visible:ring-offset-rg-bg"
                                >
                                    {{ __('ui.nav.sign_up') }}
                                </a>
                            @endif

                            <a
                                href="{{ route('login') }}"
                                data-testid="header-login-link"
                                data-auth-trigger="header_login"
                                x-on:click="rgOpenAuthModal($event, 'login')"
                                class="inline-flex h-[38px] cursor-pointer items-center justify-center gap-2 rounded-rgControl border border-rg-border2 bg-rg-card px-4 text-[13px] font-semibold text-rg-text2 transition-colors hover:bg-rg-card2 hover:text-rg-text focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent focus-visible:ring-offset-2 focus-visible:ring-offset-rg-bg"
                            >
                                {{ __('ui.nav.log_in') }}
                            </a>

                            {{-- Below the desktop width the drawer also holds both; from there on only here. --}}
                            @if (app(\App\Support\Locale\LocaleManager::class)->offersChoice())
                                <div class="hidden lg:block" data-header-fit="3" data-header-fit-display="block" data-header-fit-always="(min-width: 1024px)">
                                    <x-locale-switcher />
                                </div>
                            @endif

                            <div class="hidden lg:block" data-testid="desktop-header-theme" data-header-fit="2" data-header-fit-display="block" data-header-fit-always="(min-width: 1024px)">
                                <x-theme-switcher :preference="$themePreference" />
                            </div>
                        </div>
                    @endauth
                </div>

                {{-- Mobile search row --}}
                <div
                    x-cloak
                    x-show="mobileSearchOpen"
                    x-on:keydown.escape.window="mobileSearchOpen = false"
                    class="border-t border-rg-border px-3 py-2 sm:px-4 lg:hidden"
                    id="mobile-search-row"
                    data-testid="mobile-search-row"
                >
                    <x-ui.search-form
                        :action="route('feed')"
                        :value="request('search')"
                        :clear-url="$searchClearUrl"
                        clear-test-id="mobile-search-clear"
                        submit-test-id="mobile-search-submit"
                        show-submit
                        focus-when-open
                        class="flex items-center gap-2"
                    />
                </div>
            </header>
            <script>{!! file_get_contents(resource_path('js/header-fit.js')) !!}</script>
            @endunless

            <div @class(['mx-auto grid w-full max-w-[1440px]', 'lg:grid-cols-[240px_minmax(0,1fr)]' => ! $focused])>
                @unless ($focused)
                    @include('layouts.partials.app-sidebar')
                @endunless

                <div class="min-w-0">
                    @isset($header)
                        <section class="border-b border-rg-border bg-rg-surface">
                            <div class="px-4 py-6 sm:px-6 lg:px-8">
                                {{ $header }}
                            </div>
                        </section>
                    @endisset

                    <x-account-restriction-notice />
                    <x-account-confirmation-notice />

                    <main
                        class="{{ $focused ? 'px-0 py-0' : ($isFeedRoute ? 'px-2 py-4 sm:px-6 sm:py-6 lg:px-6' : 'px-4 py-10 sm:px-6 lg:px-8') }}"
                        data-testid="app-main"
                    >
                        {{ $slot ?? '' }}
                        @yield('content')
                    </main>
                </div>
            </div>

            {{-- What opens over the page comes after what the page shows, though it is drawn closed: a browser reads the
                 page in the order it is written, so the first picture is asked for that much sooner
                 (docs/architecture/performance.md, "The content before the dialogs"). Each stands above the page by its
                 own z-index, not by its place here. --}}
            @guest
                {{-- The one sign-in dialog, a game's sign-up step included. As high as the header (z-[60]) and after it,
                     so above it, the page and the post panel; below the menu (z-[65]) and the toasts (z-[70]). --}}
                <div class="relative z-[60]">
                    <x-auth.modal />
                </div>
            @endguest

            @unless ($focused)
            {{-- Mobile navigation drawer --}}
            <div
                x-cloak
                x-show="mobileNavOpen"
                x-on:keydown.escape.window="mobileNavOpen = false"
                {{-- z-[65]: above the z-[60] header (its top row — brand, locale switcher,
                     close button — sits in the header's band), below z-[70] toasts. --}}
                class="fixed inset-0 z-[65] lg:hidden"
                role="dialog"
                aria-modal="true"
                aria-label="{{ __('ui.nav.open_menu') }}"
                data-testid="mobile-nav-drawer"
            >
                <div
                    class="fixed inset-0 bg-rg-overlay backdrop-blur-sm"
                    x-on:click="mobileNavOpen = false"
                    x-transition:enter="transition ease-out duration-150"
                    x-transition:enter-start="opacity-0"
                    x-transition:enter-end="opacity-100"
                    x-transition:leave="transition ease-in duration-100"
                    x-transition:leave-start="opacity-100"
                    x-transition:leave-end="opacity-0"
                ></div>

                {{-- A modal dialog: the focus stays in it while it is open, the page under
                     it does not scroll, and the focus goes back to the menu button after. --}}
                <div
                    class="fixed inset-y-0 inset-s-0 flex w-[85vw] flex-col overflow-y-auto border-e border-rg-border bg-rg-sidebar px-3 py-4 max-[389px]:w-[92vw] max-[359px]:w-full max-[359px]:px-2"
                    data-testid="mobile-nav-panel"
                    x-trap.noscroll="mobileNavOpen"
                    x-transition:enter="transition ease-out duration-200"
                    x-transition:enter-start="ltr:-translate-x-full rtl:translate-x-full"
                    x-transition:enter-end="translate-x-0"
                    x-transition:leave="transition ease-in duration-150"
                    x-transition:leave-start="translate-x-0"
                    x-transition:leave-end="ltr:-translate-x-full rtl:translate-x-full"
                >
                    {{-- One row: the brand, then the site's settings for this visitor — which posts
                         it shows, its language, its theme — and the close button, each the close
                         button's height and still 40px to the finger, 8px apart so no two of those
                         40px overlap (6px below 360px, for the brand). The brand is drawn at the
                         header's full size, 22px, where its whole name fits beside them; where it
                         does not, a pixel smaller at a time, no lower than 15px, each time the
                         drawer opens. --}}
                    <div
                        class="mb-4 flex items-center gap-2 max-[359px]:gap-1.5"
                        data-testid="mobile-nav-settings"
                        x-data="{
                            fitBrand(framesLeft = 10) {
                                const brand = this.$refs.brand;

                                // Not drawn yet while the drawer is still being shown: a few frames
                                // later. Never while it is closed or hidden, as from the desktop width.
                                if (brand.getBoundingClientRect().width === 0) {
                                    if (mobileNavOpen && framesLeft > 0) {
                                        requestAnimationFrame(() => this.fitBrand(framesLeft - 1));
                                    }

                                    return;
                                }

                                let size = 22;

                                for (; size > 15; size--) {
                                    brand.style.fontSize = size + 'px';

                                    if (window.rgBrandDrawnWhole(brand)) break;
                                }

                                brand.style.fontSize = size + 'px';
                                this.$el.dataset.brandFitted = String(size);
                            },
                        }"
                        x-effect="if (mobileNavOpen) $nextTick(() => fitBrand())"
                        x-on:resize.window.debounce.100ms="if (mobileNavOpen) fitBrand()"
                    >
                        <a
                            href="{{ url('/') }}"
                            x-ref="brand"
                            class="me-auto min-w-0 truncate text-[22px] font-extrabold tracking-tight text-rg-text transition-colors hover:text-rg-accent focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent"
                            data-testid="mobile-nav-brand"
                        >
                            <x-brand-wordmark />
                        </a>
                        <div class="shrink-0" data-testid="mobile-nav-content-mode">
                            <x-content-mode-switcher layout="compact" />
                        </div>
                        <x-locale-switcher compact align="start" />
                        <div class="shrink-0" data-testid="mobile-nav-theme">
                            <x-theme-switcher :preference="$themePreference" layout="compact" />
                        </div>
                        <button
                            type="button"
                            class="rg-tap grid size-8 shrink-0 cursor-pointer place-items-center rounded-rgSm border border-rg-border2 bg-rg-card2 text-rg-text2 transition hover:text-rg-text focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent"
                            aria-label="{{ __('ui.nav.close_menu') }}"
                            data-testid="mobile-nav-close"
                            x-on:click="mobileNavOpen = false"
                        >
                            <x-ui.icon name="x" class="size-4" />
                        </button>
                    </div>

                    <x-ui.search-form
                        :action="route('feed')"
                        :value="request('search')"
                        :clear-url="$searchClearUrl"
                        clear-test-id="mobile-nav-search-clear"
                        submit-test-id="mobile-nav-search-submit"
                        show-submit
                        class="mb-4 flex items-center gap-2"
                        data-testid="mobile-nav-search"
                    />

                    @include('layouts.partials.app-sidebar-content')
                </div>
            </div>
            @endunless

            @php
                $hasPostCards = request()->routeIs(...\App\Support\View\AppLayoutData::ROUTES_WITH_POST_CARDS);
            @endphp

            {{-- The feed in its split view draws a selected post itself (its detail column, and
                 its own overlay on a phone); every other page with post cards — a profile, the
                 saved posts — has only this one, whatever the view mode. --}}
            @if($hasPostCards && ($projectSettings->featureFlag('post_detail_overlay_mode', false) || ! request()->routeIs('feed', \App\Livewire\Feed\FeedPage::SFW_ROUTE)))
                {{-- Global post detail overlay: shared across the feed, profile, and saved-posts
                     pages so clicking a post always opens the same sliding panel. The backdrop
                     has no Livewire-driven content, so plain window-event Alpine state is safe
                     and reliable here. The sliding <aside> is rendered by PostDrawer itself
                     (asOverlay=true) — see that view for why its content needs a different,
                     Blade-driven approach. --}}
                <div
                    x-data="{ open: false }"
                    x-cloak
                    x-on:select-post.window="open = true"
                    x-on:request-close-overlay.window="open = false"
                    {{-- Deletion (see PostDrawer::deleteSelectedPost) closes via clear-selected-post
                         directly, bypassing request-close-overlay, so the backdrop needs its own
                         listener here too or it stays visible/dimmed after the panel is gone. --}}
                    x-on:clear-selected-post.window="open = false"
                    data-testid="post-detail-overlay-backdrop-root"
                    class="pointer-events-none fixed inset-x-0 top-[60px] bottom-0 z-40"
                >
                    {{-- Bounded to the site's own max-w-[1440px] mx-auto container (not the
                         raw viewport) so the outer margins stay undimmed on wide screens —
                         otherwise there was no visible line between "outside the site" and
                         "dimmed site content," and the panel looked like it was sliding in
                         from the bare browser edge instead of the site's edge. --}}
                    <div class="relative mx-auto h-full w-full max-w-[1440px]">
                        {{-- border-e marks the site's edge with a hard, always-crisp line for the
                             entire time the backdrop is up (not just at rest) — the color contrast
                             between dimmed/undimmed alone was too soft to read as a fixed boundary
                             during the ~200ms slide, making the panel feel like it came from
                             somewhere off in the margin rather than from this exact line. --}}
                        <div
                            x-show="open"
                            x-on:click="$dispatch('request-close-overlay')"
                            x-transition:enter="motion-safe:transition-opacity motion-reduce:transition-none ease-out duration-200"
                            x-transition:enter-start="opacity-0"
                            x-transition:enter-end="opacity-100"
                            x-transition:leave="motion-safe:transition-opacity motion-reduce:transition-none ease-in duration-200"
                            x-transition:leave-start="opacity-100"
                            x-transition:leave-end="opacity-0"
                            class="pointer-events-auto absolute inset-0 border-e border-rg-border2 bg-rg-overlay"
                            data-testid="post-detail-overlay-backdrop"
                            aria-hidden="true"
                        ></div>
                    </div>
                </div>

                <livewire:feed.post-drawer wire:key="global-post-detail-overlay-drawer" :as-overlay="true" />
            @endif
        </div>

        {{-- The votes waiting for an account, counted at the bottom of the page (docs/architecture/guest-votes.md);
             a game's own page has its own steps instead. --}}
        @if (! $focused && app(\App\Support\Votes\WaitingVoters::class)->waits(auth()->user()))
            <livewire:votes.waiting-votes-bar />
        @endif

        {{-- Sizes and units, opened by a question's "Change" (docs/rating/configurable-voting.md, "Regional
             scales"): drawn empty, reading nothing, until it is opened. --}}
        @unless ($focused)
            <livewire:rating.sizes-and-units layout="dialog" />
        @endunless

        {{-- A new level's or a medal's moment, once, while members see Engagement (EngagementMoment); a game's own
             page keeps its steps clear of it. --}}
        @if (! $focused && app(\App\Support\Engagement\EngagementOnSite::class)->isForMember(auth()->user()))
            <livewire:engagement.engagement-moment />
        @endif

        {{-- The page's one report dialog, opened by any report button on it (x-reports.report-button). --}}
        @auth
            <livewire:reports.report-modal variant="dialog" wire:key="page-report-dialog" />
        @endauth

        {{-- The page's one share dialog and one picture viewer, opened from any post card on it. --}}
        @if ($hasPostCards)
            <livewire:posts.post-share-dialog wire:key="page-share-dialog" />
            <livewire:posts.post-viewer wire:key="page-post-viewer" />
        @endif

        @if ($cookieNoticeDue)
            <x-cookie-notice />
        @endif

        {{-- Global toast notifications --}}
        @php
            $leftToasts = array_values(array_filter(
                [session('toast'), session(\App\Support\Votes\CountWaitingVotesOnSignIn::TOAST)],
                fn ($toast) => is_array($toast) && filled($toast['message'] ?? null),
            ));
        @endphp
        <div
            x-data="{ toasts: [] }"
            x-on:toast.window="
                const toast = { id: Date.now() + Math.random(), message: $event.detail.message };
                toasts.push(toast);
                setTimeout(() => toasts = toasts.filter(t => t.id !== toast.id), $event.detail.duration ?? 5000);
            "
            @if ($leftToasts !== [])
                {{-- The messages the previous request left for this page: its own, and what became of the votes that waited for the account. --}}
                x-init="$nextTick(() => {{ \Illuminate\Support\Js::from($leftToasts) }}.forEach((toast) => $dispatch('toast', toast)))"
            @endif
            {{-- Above the bar of waiting votes while it shows (livewire.votes.waiting-votes-bar sets the room it takes). --}}
            class="pointer-events-none fixed inset-x-0 bottom-[var(--rg-toast-bottom,1rem)] z-[70] flex flex-col items-center gap-2 px-4"
            data-testid="toast-container"
            aria-live="polite"
        >
            <template x-for="toast in toasts" :key="toast.id">
                <div
                    x-transition:enter="transition ease-out duration-200"
                    x-transition:enter-start="opacity-0 translate-y-2"
                    x-transition:enter-end="opacity-100 translate-y-0"
                    class="pointer-events-auto max-w-md rounded-rgCard border border-rg-border bg-rg-card px-4 py-2.5 text-center text-sm font-medium text-rg-text shadow-rgPopover"
                    x-text="toast.message"
                ></div>
            </template>
        </div>

        @include('layouts.partials.push-ask', ['asking' => $pushAsking])
        @include('layouts.partials.app-install', ['installing' => $appInstalling])

        @livewireScriptConfig
    </body>
</html>
