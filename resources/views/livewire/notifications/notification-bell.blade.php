<div>
    @if(auth()->check())
        <div
            {{-- A live update turns the badge (resources/js/live-updates.js); the list follows at once while it is read, and else when it is next opened or looked at. Never without news: drawing it is a request, and a request is the member's visit. A list drawn a while ago is drawn anew as it is opened, for the times it says. The news is told apart from the drawn list by when each was counted, so a request that failed is made again. --}}
            x-data="{
                open: false,
                news: 0,
                told({ unread, at, newest, older }) {
                    const listed = this.$root.dataset.newest;
                    if (older || unread !== this.$wire.unread || (newest ?? listed) !== listed) {
                        this.news = at;
                    }
                    this.$wire.unread = unread;
                    this.follow();
                },
                look() {
                    if (! this.$wire.listShown) {
                        this.$wire.showList();
                    } else if (Math.abs(Date.now() - Number(this.$root.dataset.countedAt) / 1000) > 60000) {
                        this.$wire.$refresh();
                    } else {
                        this.follow();
                    }
                },
                follow() {
                    if (this.open && this.news > Number(this.$root.dataset.countedAt) && ! document.hidden) {
                        this.$wire.$refresh();
                    }
                },
            }"
            @rg-unread-notices.window="told($event.detail)"
            @visibilitychange.document="follow()"
            data-testid="notification-bell"
            data-unread="{{ $unread }}"
            data-newest="{{ $newest }}"
            data-counted-at="{{ $countedAt }}"
            class="relative inline-flex items-center"
            @keydown.escape.window="open = false"
            @close-notification-menu.window="open = false"
            @click.outside="open = false"
        >
            <button
                type="button"
                aria-label="{{ __('ui.notifications.title') }}"
                aria-controls="notifications-dropdown"
                :aria-expanded="open"
                @click="$dispatch('close-header-user-menu'); open = ! open; if (open) { look() }"
                class="relative grid size-9 cursor-pointer place-items-center rounded-rgControl border border-rg-border bg-rg-card text-rg-text2 transition hover:bg-rg-card2 hover:text-rg-text focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent"
            >
                <x-ui.icon name="bell" class="size-4" data-testid="notification-bell-icon" />

                <span
                    data-testid="notification-unread-count"
                    x-show="$wire.unread > 0"
                    x-text="$wire.unread"
                    @style(['display: none' => $unread === 0])
                    class="absolute -inset-e-1 -top-1 inline-flex min-w-5 items-center justify-center rounded-rgPill bg-rg-accent px-1.5 py-0.5 text-[11px] font-bold text-rg-onAccent"
                >{{ $unread }}</span>
            </button>

            <div
                x-show="open"
                x-cloak
                id="notifications-dropdown"
                data-testid="notifications-dropdown"
                class="fixed inset-x-4 top-[68px] z-40 overflow-hidden rounded-rgCard border border-rg-border bg-rg-card shadow-rgPopover sm:absolute sm:inset-x-auto sm:inset-e-0 sm:top-11 sm:w-72 sm:max-w-[calc(100vw-2rem)]"
            >
                <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1 border-b border-rg-border px-4 py-3">
                    <span class="text-sm font-semibold text-rg-text">{{ __('ui.notifications.title') }}</span>

                    @if($listShown)
                        <button
                            type="button"
                            wire:click="markAllAsRead"
                            wire:loading.attr="disabled"
                            wire:target="markAllAsRead"
                            x-show="$wire.unread > 0"
                            @style(['display: none' => $unread === 0])
                            data-testid="mark-all-notifications-read"
                            class="rg-tap cursor-pointer rounded-rgSm text-xs font-semibold text-rg-accent2 transition hover:text-rg-accent focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent"
                        >{{ __('ui.notifications.mark_all_as_read') }}</button>
                    @endif
                </div>

                <div class="max-h-80 overflow-y-auto break-words">
                    @unless($listShown)
                        {{-- Asked for the first time the bell is opened (NotificationBell::$listShown). --}}
                        <div class="space-y-2 px-4 py-3" data-testid="notifications-loading">
                            <x-ui.skeleton shape="block" height="h-10" />
                            <x-ui.skeleton shape="block" height="h-10" />
                        </div>
                    @else
                    @forelse($this->notifications as $notification)
                        @php($address = \App\Queries\Notifications\BellNoticesQuery::address($notification, $member))
                        <div
                            data-testid="notification-item"
                            class="block border-b border-rg-border px-4 py-3 text-sm transition last:border-b-0 hover:bg-rg-card2 {{ $notification->read_at ? 'opacity-60' : '' }}"
                        >
                            {{-- An unread one is read by being opened (OpenNoticeController). One that leads nowhere is only read. --}}
                            @if($address !== null)
                                <a href="{{ $notification->read_at === null ? route('notifications.open', $notification->id) : $address }}" data-testid="notification-link" class="block break-words font-medium text-rg-text">
                                    {{ \App\Support\Notifications\NotificationMessage::html($notification) }}
                                </a>
                            @else
                                <p class="break-words font-medium text-rg-text">
                                    {{ \App\Support\Notifications\NotificationMessage::html($notification) }}
                                </p>
                            @endif

                            <time class="mt-1 block text-xs text-rg-muted">
                                {{ $notification->created_at->diffForHumans(['options' => \Carbon\CarbonInterface::JUST_NOW]) }}
                            </time>

                            @if($notification->read_at === null)
                                <button
                                    type="button"
                                    wire:click.prevent="markAsRead('{{ $notification->id }}', '{{ \App\Queries\Notifications\BellNoticesQuery::stamp($notification) }}')"
                                    data-testid="mark-notification-read"
                                    class="mt-2 cursor-pointer text-xs font-semibold text-rg-accent2 transition hover:text-rg-accent"
                                >
                                    {{ __('ui.notifications.mark_as_read') }}
                                </button>
                            @endif
                        </div>
                    @empty
                        <div class="px-4 py-6 text-center text-sm text-rg-muted">
                            {{ __('ui.notifications.empty') }}
                        </div>
                    @endforelse
                    @endunless
                </div>

                <a
                    href="{{ route('profile.edit') }}#notifications"
                    {{-- On that page itself the link only scrolls: the list goes out of its way. --}}
                    x-on:click="open = false"
                    data-testid="notification-settings-link"
                    class="block border-t border-rg-border px-4 py-3 text-xs font-semibold text-rg-muted transition hover:bg-rg-card2 hover:text-rg-text focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-rg-accent"
                >{{ __('ui.notifications.choices.open') }}</a>
            </div>
        </div>
    @endif
</div>
