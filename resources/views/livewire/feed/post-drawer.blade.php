@inject('projectSettings', \App\Support\Settings\ProjectSettingsManager::class)
<div
    @if($asOverlay)
        data-testid="{{ $mobileOnly ? 'mobile-post-detail-overlay' : 'post-detail-overlay-host' }}"
        x-data="{ returnFocusEl: null }"
        @class([
            'pointer-events-none fixed inset-x-0 top-[60px] bottom-0 z-50',
            'lg:hidden' => $mobileOnly,
        ])
    @endif
>
@if($asOverlay)
{{-- The <aside> is always mounted (not gated by @if($isOpen)) and its open/closed
     state is expressed purely as a class driven by $isOpen. This is deliberate: when
     an element is conditionally added/removed from the DOM via Livewire's morph, there
     is no prior painted state for the browser to transition FROM, so getting a slide-in
     to actually animate requires fighting the morph/paint timing by hand (a
     requestAnimationFrame-based version and an Alpine x-transition-based version were
     both tried here and both failed to reliably animate — the browser kept collapsing
     the "off-screen" and "in place" states into a single paint and skipping the
     transition, invisible at 200ms but obvious once the duration was turned up to
     debug it). Keeping the node permanently in the DOM sidesteps the problem entirely:
     Livewire's morph just updates the class ATTRIBUTE VALUE on an already-painted
     element, which is a completely ordinary style change and a CSS transition fires
     for it the same as it would for any other class swap — no JS timing tricks needed.
     `inert` plus pointer-events-none keep it non-interactive and untabbable while
     closed. --}}
    <div class="relative mx-auto h-full w-full max-w-[1440px] overflow-hidden">
        <aside
            {{-- open: whether the panel is out — every listener below answers only an open
                 panel, so an Escape or a close meant for another panel changes nothing here.
                 close() slides it away, gives the page its scroll back, and the focus to
                 what opened it. --}}
            x-data="{
                open: @js((bool) $isOpen),
                close() {
                    this.open = false
                    this.$el.classList.remove('translate-x-0', 'pointer-events-auto', 'shadow-rgPopover')
                    this.$el.classList.add('ltr:translate-x-full', 'rtl:-translate-x-full', 'pointer-events-none', 'shadow-none')
                    this.$el.setAttribute('inert', '')
                    document.documentElement.classList.remove('overflow-hidden')
                    this.returnFocusEl?.focus()
                    this.returnFocusEl = null
                },
                {{-- The phone's panel is hidden from the desktop breakpoint up: a window widened
                     with it open must not keep the page from scrolling. Heard while the panel is
                     in the page only: a page left with it open does not answer for it later. --}}
                stopHearingTheWidth: null,
                init() {
                    if (! @js($mobileOnly)) return

                    const desktop = window.matchMedia('(min-width: 1024px)')
                    const widened = (event) => {
                        if (event.matches && this.open) {
                            this.close()
                            this.$wire.closeOverlay()
                            this.$dispatch('clear-selected-post')
                        }
                    }

                    desktop.addEventListener('change', widened)
                    this.stopHearingTheWidth = () => desktop.removeEventListener('change', widened)
                },
                destroy() {
                    this.stopHearingTheWidth?.()
                },
            }"
            {{-- A dialog, so the focus stays in it while it is out. --}}
            x-trap.noautofocus="open"
            {{-- Open is flipped client-side the moment the (browser-level) select-post
                 event fires, without waiting for the server round trip. When the open
                 class only arrived with the Livewire morph, the same rendering update
                 that revealed the panel also inserted the whole post content, and the
                 browser collapsed before/after into a single paint — the slide-IN never
                 animated (slide-OUT always worked, because closing is a class-only
                 morph). Flipping the class here, frames before the morph lands, gives
                 the transition its own clean start; the morph then re-renders the same
                 open-state classes as a no-op. --}}
            x-on:select-post.window="
                if (@js($mobileOnly) && window.innerWidth >= 1024) return;
                $el.classList.remove('ltr:translate-x-full', 'rtl:-translate-x-full', 'pointer-events-none', 'shadow-none');
                $el.classList.add('translate-x-0', 'pointer-events-auto', 'shadow-rgPopover');
                $el.removeAttribute('inert');
                open = true;
                {{-- The mobile overlay hears no selection from the server (PostDrawer::getListeners()):
                     it is told here, so a desktop never loads the post into it. --}}
                if (@js($mobileOnly)) $wire.setSelectedPost($event.detail.postId, $event.detail.focus ?? null);
            "
            x-on:post-selected.window="
                if (@js($mobileOnly) && window.innerWidth >= 1024) return;
                document.documentElement.classList.add('overflow-hidden');
                {{-- In the feed both the page and this drawer answer a selection
                     with post-selected; the second may come in a response of its
                     own, after the panel took the focus, and must not make the
                     panel what the focus goes back to. --}}
                if (! $el.contains(document.activeElement)) returnFocusEl = document.activeElement;
                $nextTick(() => $el.focus());
                if (! $event.detail.focus) return;
                $nextTick(() => {
                    setTimeout(() => {
                        requestAnimationFrame(() => {
                            const selector = $event.detail.focus === 'comments' ? '[data-testid=\'drawer-comments-slot\']' : null;
                            const targetEl = selector ? $el.querySelector(selector) : null;
                            if (targetEl) {
                                $el.scrollTo({ top: targetEl.offsetTop - 12, behavior: 'smooth' });
                                window.rgWriteComment(targetEl);
                            }
                        });
                    }, 80);
                });
            "
            x-on:request-close-overlay.window="
                if (! open) return;
                close();
                $wire.closeOverlay();
                $dispatch('clear-selected-post');
            "
            {{-- Deletion closes via clear-selected-post directly (no request-close-overlay),
                 since the post is already gone server-side — this still shares the same
                 close styling/transition. Without this listener, deleting a post left the
                 scroll lock stuck, because request-close-overlay (the only other place that
                 removed 'overflow-hidden') never fired. --}}
            x-on:clear-selected-post.window="if (open) close()"
            x-on:post-comments-requested.window="
                if (! open) return;
                const comments = $el.querySelector('[data-testid=\'drawer-comments-slot\']');
                if (! comments) return;
                $el.scrollTo({ top: comments.offsetTop - 12, behavior: 'smooth' });
                window.rgWriteComment(comments);
            "
            {{-- A dialog over the panel takes Escape first (ui/modal close-on-escape). --}}
            x-on:keydown.escape.window="if (open) $dispatch('request-close-overlay')"
            role="dialog"
            aria-modal="true"
            tabindex="-1"
            @if($post)
                aria-labelledby="post-drawer-title"
            @else
                aria-label="{{ __('ui.a11y.post_detail_dialog') }}"
            @endif
            @unless($isOpen) inert @endunless
            data-testid="post-detail-overlay"
            @class([
                {{-- transition-[translate,...]: Tailwind v4's translate-x-* utilities set the
                     native CSS `translate` property (not `transform`), so `translate` is what
                     must be listed in transition-property for the slide to animate. --}}
                'absolute inset-e-0 top-0 bottom-0 w-full overflow-y-auto border-s border-rg-border bg-rg-card px-2 py-3 transition-[translate,box-shadow] duration-200 ease-out motion-reduce:transition-none sm:px-4 sm:py-5 lg:px-6 focus:outline-none',
                'rg-desktop-post-detail-overlay' => ! $mobileOnly,
                'pointer-events-auto translate-x-0 shadow-rgPopover' => $isOpen,
                {{-- shadow-none while closed: the panel parks with its inner edge flush against
                     the site's end border (the right one on a page read left to right, where it
                     slides in from the right; the left one on a page read right to left), so a
                     persistent shadow's blur would bleed into the visible page as a permanent
                     smudge along the site edge. The shadow is part of the transition so it fades
                     in/out with the slide. --}}
                'pointer-events-none ltr:translate-x-full rtl:-translate-x-full shadow-none' => ! $isOpen,
            ])
        >
            @if(! $mobileOnly || $post || $postId)
                @include('livewire.feed.post-drawer-content')
            @endif
        </aside>
    </div>
@else
    @include('livewire.feed.post-drawer-content')
@endif
</div>
