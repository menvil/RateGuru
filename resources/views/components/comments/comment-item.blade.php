@if($isTombstone)
    {{-- Structural tombstone: a removed parent that still anchors surviving
         replies. Renders only a neutral placeholder — no body, identity,
         avatar, votes or actions may reach the HTML in any form. --}}
    <article
        id="comment-{{ $comment->id }}"
        data-testid="comment-tombstone"
        class="grid grid-cols-[32px_minmax(0,1fr)] gap-2.5 text-[13px]"
    >
        <div aria-hidden="true"></div>
        <p class="italic leading-5 text-rg-muted">
            {{ $comment->isAuthorDeleted() ? __('ui.comments.tombstone_deleted') : __('ui.comments.tombstone_hidden') }}
        </p>
    </article>
@else
{{-- Focusable by script alone (tabindex -1): "Show more replies" hands the focus to the first reply it brings. --}}
<article
    id="comment-{{ $comment->id }}"
    tabindex="-1"
    data-testid="comment-item"
    class="grid grid-cols-[32px_minmax(0,1fr)] gap-2.5 rounded-rgSm text-[13px] focus:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent"
    x-data="{ actionsOpen: false, menuId: $id('comment-actions-menu') }"
    x-on:keydown.escape.window="actionsOpen = false"
    x-on:dropdown-opened.window="if ($event.detail !== menuId) actionsOpen = false"
>
    @if($comment->user?->public_username)
        <a href="{{ route('profile.show', $comment->user->public_username) }}" wire:navigate class="shrink-0 self-start rounded-full focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent">
            <x-ui.avatar :src="$comment->user?->resolved_avatar_url" :srcset="$comment->user?->resolved_avatar_srcset" :avif-srcset="$comment->user?->resolved_avatar_avif_srcset" :name="$comment->user->resolved_display_name" size="md" />
        </a>
    @else
        <x-ui.avatar :src="$comment->user?->resolved_avatar_url" :srcset="$comment->user?->resolved_avatar_srcset" :avif-srcset="$comment->user?->resolved_avatar_avif_srcset" :name="$comment->user?->resolved_display_name ?? __('ui.user.unknown')" size="md" />
    @endif

    <div class="min-w-0">
        <div class="flex min-w-0 items-start justify-between gap-2">
            <p class="min-w-0">
                @if($comment->user?->public_username)
                    <a href="{{ route('profile.show', $comment->user->public_username) }}" wire:navigate class="font-semibold text-rg-text hover:underline focus-visible:outline-none">
                        <bdi>{{ $comment->user->resolved_display_name }}</bdi>
                    </a>
                    <x-user.level :user="$comment->user" />
                @else
                    {{-- The deleted author's label in the page's language, as on post cards. --}}
                    <span class="font-semibold text-rg-text"><bdi>{{ $comment->user?->resolved_display_name ?? __('ui.user.unknown') }}</bdi></span>
                @endif

                @if ($comment->created_at)
                    <time datetime="{{ $comment->created_at->toIso8601String() }}" class="text-xs text-rg-muted">
                        {{ $comment->created_at->diffForHumans() }}
                    </time>
                @endif
            </p>

            @if($hasMenuActions)
                {{-- Escape closes the open menu and goes no further: the drawer
                     the comments may sit in closes on Escape too. A click
                     outside the button and its menu closes it as well. --}}
                <div class="relative -mt-1 inline-flex shrink-0" x-on:keydown.escape="if (actionsOpen) { actionsOpen = false; $event.stopPropagation() }" x-on:click.outside="actionsOpen = false">
                    <button
                        type="button"
                        aria-label="{{ __('ui.a11y.comment_actions') }}"
                        aria-controls="comment-actions-{{ $comment->id }}"
                        x-bind:aria-expanded="actionsOpen"
                        data-menu-toggle
                        x-on:click="actionsOpen = ! actionsOpen; if (actionsOpen) $dispatch('dropdown-opened', menuId)"
                        class="cursor-pointer rounded-rgSm p-1 text-rg-muted transition hover:bg-rg-card2 hover:text-rg-text focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent"
                    >
                        <x-ui.icon name="more" class="size-4" />
                    </button>

                    {{-- Drawn into the page only while open: a thread has a menu
                         for every comment, and almost none is ever opened. The
                         markup stays in the template, ready, and its actions
                         call the section as they did. --}}
                    <template x-if="actionsOpen">
                    <div
                        id="comment-actions-{{ $comment->id }}"
                        x-show="actionsOpen"
                        class="absolute inset-e-0 top-full z-20 mt-2 w-40 rounded-rgControl border border-rg-border bg-rg-card2 p-1 shadow-rgDropdown"
                    >
                        @if($canReport)
                            <div data-testid="comment-report">
                                <x-reports.report-button type="comment" :id="$comment->id" closes="actionsOpen" />
                            </div>
                        @endif

                        @if ($canHide)
                            <button
                                type="button"
                                wire:click="hideComment({{ $comment->id }})"
                                wire:confirm="{{ __('ui.comments.hide_confirm') }}"
                                x-on:click="actionsOpen = false"
                                class="block w-full cursor-pointer rounded-rgSm px-3 py-1.5 text-start text-sm font-semibold text-rg-muted transition hover:bg-rg-dangerSoft hover:text-rg-dangerText"
                            >
                                {{ __('ui.comments.hide') }}
                            </button>
                        @endif

                        @if ($canDelete)
                            <button
                                type="button"
                                wire:click="deleteComment({{ $comment->id }})"
                                wire:confirm="{{ __('ui.comments.delete_confirm') }}"
                                x-on:click="actionsOpen = false"
                                class="block w-full cursor-pointer rounded-rgSm px-3 py-1.5 text-start text-sm font-semibold text-rg-muted transition hover:bg-rg-dangerSoft hover:text-rg-dangerText"
                            >
                                {{ __('ui.comments.delete') }}
                            </button>
                        @endif
                    </div>
                    </template>
                </div>
            @endif
        </div>

        <p {{ \App\Support\Locale\WrittenText::dir($comment->body) }} class="mt-1 break-words leading-5 text-rg-text2">{{ $comment->body }}</p>

        <div class="mt-2 flex items-center gap-3.5 text-[12.5px] text-rg-muted">
            @if($comment->exists)
                <livewire:comments.comment-voting
                    :comment-id="$comment->id"
                    :has-preloaded-state="$votingState !== null"
                    :preloaded-score="$votingState['score'] ?? 0"
                    :preloaded-vote="$votingState['vote'] ?? null"
                    :preloaded-own="$votingState['own'] ?? false"
                    :preloaded-may-vote="$votingState['mayVote'] ?? false"
                    :key="'comment-voting-'.$comment->id"
                />
            @else
                <div class="flex items-center gap-1.5">
                    <button
                        type="button"
                        aria-label="{{ __('ui.a11y.vote_up') }}"
                        class="cursor-pointer bg-transparent p-0.5 text-rg-muted transition hover:text-rg-good focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent"
                    >
                        <x-ui.icon name="arrow-up" class="size-3.5" />
                    </button>
                    <span class="text-[12.5px] font-semibold text-rg-text2">0</span>
                    <button
                        type="button"
                        aria-label="{{ __('ui.a11y.vote_down') }}"
                        class="cursor-pointer bg-transparent p-0.5 text-rg-muted transition hover:text-rg-accent2 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent"
                    >
                        <x-ui.icon name="arrow-down" class="size-3.5" />
                    </button>
                </div>
            @endif

            @auth
                @if($canReply)
                    <button
                        type="button"
                        x-on:click="reply({{ $comment->id }}, $el)"
                        data-testid="comment-reply"
                        class="flex cursor-pointer items-center gap-1 bg-transparent p-0 text-[12.5px] text-rg-muted transition hover:text-rg-text focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent"
                    >
                        <x-ui.icon name="reply" class="size-[13px]" />
                        {{ __('ui.comments.reply') }}
                    </button>
                @endif
            @endauth
        </div>
    </div>
</article>
@endif
