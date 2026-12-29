{{--
    The votes waiting for an account (docs/architecture/guest-votes.md), counted
    at the bottom of the page: on a phone across it, its lines two at most;
    wider screens centred under the feed — beside the sidebar on a desktop — as
    wide as its words, up to 720 pixels, so none of them is cut short. A guest's opens the sign-in
    dialog, which lists them above its own sign-in; an unconfirmed account's
    says where the link to confirm its address went.
--}}
<div data-testid="waiting-votes-bar-root">
    @if ($count > 0)
        {{-- Above the cookie notice while it lies at the bottom of the screen too: lifted by its height until it is closed. --}}
        {{-- And the page's messages above the bar while it shows, so neither covers the other: the room it takes
             at the bottom of the screen is told to the toast list (`--rg-toast-bottom` in layouts.app). --}}
        <div
            x-data="{
                confirm: false,
                lift: 0,
                measure() {
                    const notice = document.querySelector('[data-testid=cookie-notice]');
                    const box = notice ? notice.getBoundingClientRect() : null;
                    this.lift = box && box.height > 0 ? Math.ceil(window.innerHeight - box.top) : 0;
                    this.$nextTick(() => this.room());
                },
                room() {
                    {{-- From the bar's own box, not where it is drawn: it is still coming up from the bottom when it first shows. --}}
                    const bar = this.$refs.bar;
                    if (! bar) return;
                    const bottom = parseFloat(getComputedStyle(bar).bottom) || 0;
                    document.documentElement.style.setProperty('--rg-toast-bottom', Math.ceil(bottom + bar.offsetHeight + 8) + 'px');
                },
                start() {
                    this.onResize = () => this.measure();
                    window.addEventListener('resize', this.onResize);
                    if (window.ResizeObserver && this.$refs.bar) {
                        this.observer = new ResizeObserver(() => this.room());
                        this.observer.observe(this.$refs.bar);
                    }
                    this.measure();
                },
                destroy() {
                    window.removeEventListener('resize', this.onResize);
                    this.observer?.disconnect();
                    document.documentElement.style.removeProperty('--rg-toast-bottom');
                },
            }"
            x-init="start()"
            x-on:rg-cookie-notice-closed.window="lift = 0; $nextTick(() => room())"
        >
            <div
                x-ref="bar"
                role="button"
                tabindex="0"
                data-testid="waiting-votes-bar"
                data-waiting-votes="{{ $count }}"
                x-bind:style="lift > 0 ? { bottom: `calc(${lift}px + 8px)` } : {}"
                @if ($confirming)
                    x-on:click="confirm = true"
                    x-on:keydown.enter.prevent="confirm = true"
                    x-on:keydown.space.prevent="confirm = true"
                @else
                    x-on:click="$dispatch('open-auth-modal', { mode: @js($mode), trigger: 'waiting_votes' })"
                    x-on:keydown.enter.prevent="$dispatch('open-auth-modal', { mode: @js($mode), trigger: 'waiting_votes' })"
                    x-on:keydown.space.prevent="$dispatch('open-auth-modal', { mode: @js($mode), trigger: 'waiting_votes' })"
                @endif
                class="fixed inset-x-2.5 bottom-[calc(12px+env(safe-area-inset-bottom,0px))] z-40 flex cursor-pointer motion-safe:animate-[rg-sheet-up_0.3s_ease-out] items-center gap-2.5 rounded-rgCard border bg-rg-card py-2 ps-3 pe-2 text-rg-text shadow-rgPopover focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent sm:inset-x-auto sm:start-1/2 sm:w-max sm:min-w-[420px] sm:max-w-[min(720px,calc(100vw-2rem))] ltr:sm:-translate-x-1/2 rtl:sm:translate-x-1/2 lg:start-[calc(50%+120px)] lg:max-w-[min(720px,calc(100vw-240px-2rem))] {{ $confirming ? 'border-rg-warn/60' : 'border-rg-accentBorder' }}"
            >
                @if ($thumbnails !== [])
                    <span class="flex shrink-0" aria-hidden="true">
                        @foreach ($thumbnails as $thumbnail)
                            <span class="{{ $loop->first ? '' : '-ms-2.5' }} block size-[26px] overflow-hidden rounded-full border-2 border-rg-card bg-rg-card2">
                                @if ($thumbnail !== null)
                                    <img src="{{ $thumbnail }}" alt="" class="size-full object-cover" loading="lazy" decoding="async">
                                @endif
                            </span>
                        @endforeach
                    </span>
                @else
                    <x-ui.icon name="ballot" class="size-5 shrink-0 text-rg-accent" />
                @endif

                <span class="flex min-w-0 flex-1 flex-col">
                    @if ($confirming)
                        <b class="text-[13.5px] font-semibold text-rg-warn" data-testid="waiting-votes-bar-title">{{ trans_choice('ui.waiting_votes.bar_email', $count, ['count' => \App\Support\Locale\LocalNumber::format($count)]) }}</b>
                        <small class="line-clamp-2 text-xs text-rg-muted sm:line-clamp-none">{{ __('ui.waiting_votes.bar_email_hint', ['email' => $email]) }}</small>
                    @else
                        <b class="text-[13.5px] font-semibold" data-testid="waiting-votes-bar-title">{{ trans_choice('ui.waiting_votes.bar_waiting', $count, ['count' => \App\Support\Locale\LocalNumber::format($count)]) }}</b>
                        <small class="line-clamp-2 text-xs text-rg-muted sm:line-clamp-none">{{ trans_choice('ui.waiting_votes.bar_sign_in', $count) }}</small>
                    @endif
                </span>

                <span class="{{ $confirming ? 'bg-rg-card2 text-rg-text' : 'bg-rg-accent text-rg-onAccent' }} inline-flex h-[34px] shrink-0 items-center rounded-rgControl px-3 text-[13px] font-semibold" aria-hidden="true">
                    {{ $confirming ? __('ui.waiting_votes.bar_details') : trans_choice('ui.waiting_votes.bar_count', $count) }}
                </span>
            </div>

            @if ($confirming)
                <x-ui.modal state="confirm" size="sm" trap-focus autofocus close-on-escape :title="__('ui.waiting_votes.confirm_title')" data-testid="waiting-votes-confirm">
                    <p class="leading-relaxed">{{ trans_choice('ui.waiting_votes.confirm_text', $count, ['count' => \App\Support\Locale\LocalNumber::format($count), 'email' => $email]) }}</p>

                    <x-slot:footer>
                        <form method="POST" action="{{ route('verification.send') }}" data-submit-once>
                            @csrf
                            <x-ui.button type="submit" variant="secondary" data-testid="waiting-votes-resend">{{ __('auth.verify_email.resend') }}</x-ui.button>
                        </form>
                        <x-ui.button type="button" x-on:click="confirm = false">{{ __('ui.waiting_votes.ok') }}</x-ui.button>
                    </x-slot:footer>
                </x-ui.modal>
            @endif
        </div>
    @endif
</div>
