@inject('postCardSettings', \App\Support\Settings\ProjectSettingsManager::class)
@inject('postImagePresenter', \App\Support\Media\PostImagePresenter::class)
{{-- Its votes upright at its side, or in its bottom row beside comments and sharing, the post across the card's
     whole width, as under a post on its page — as Project settings say (feed_votes_under_post). --}}
@php
    $votesUnder = $postCardSettings->featureEnabled('feed_votes_under_post');
    $cardVotes = $post->exists ? [
        'postId' => $post->id,
        'available' => true,
        'upvotes' => (int) $post->upvotes_count,
        'downvotes' => (int) $post->downvotes_count,
        'currentVote' => $viewerState['vote'] ?? null,
        'canVote' => $viewerState['canVote'] ?? false,
        'waiting' => $viewerState['waiting'] ?? false,
    ] : null;
@endphp
{{-- The list's key goes on the card itself, so a redrawn list keeps each card with its post. --}}
<x-ui.card
    {{ $attributes->only('wire:key') }}
    variant="{{ $selected ? 'selected-post' : 'post' }}"
    data-testid="post-card"
    data-post-id="{{ $post->id }}"
    {{-- Its votes kept by the card itself (rgCardVoting, card-voting.js): no component of their own. --}}
    x-data="{ {{ $post->exists ? '...rgCardVoting('.$post->id.'),' : '' }} postMenuOpen: false, deleteOpen: false, postVoteError: '', menuId: $id('post-actions-menu'), selected: {{ $selected ? 'true' : 'false' }} }"
    {{-- The card of the post open in the drawer is marked as the selection
         happens, without the list being drawn again for it. --}}
    x-on:post-selected.window="selected = $event.detail.postId === {{ $post->exists ? $post->id : 'null' }}"
    x-on:clear-selected-post.window="selected = false"
    x-bind:class="{ 'border-rg-accent shadow-rgSelected': selected, 'border-rg-border': ! selected }"
    x-on:post-vote-error.window="if ($event.detail.postId === {{ $post->exists ? $post->id : 'null' }}) postVoteError = $event.detail.message"
    x-on:post-voted.window="if ($event.detail.postId === {{ $post->exists ? $post->id : 'null' }}) postVoteError = ''"
    x-on:keydown.escape.window="postMenuOpen = false"
    x-on:dropdown-opened.window="if ($event.detail !== menuId) postMenuOpen = false"
    {{-- A click anywhere on the card opens the post, its title's link's
         too — Enter on that link is a click on it. The controls inside keep
         their own clicks (.stop). The card holds links and buttons, so it is
         no button itself: the title's link is the one control that opens the
         post, which a click anywhere also gives the focus, for the drawer to
         give it back to on closing. --}}
    wire:click="$dispatch('select-post', { postId: {{ $post->exists ? $post->id : 'null' }} })"
    x-on:click="$refs.openPost?.focus({ preventScroll: true })"
    {{-- The ring the card showed while it took the focus, now while its title's link has it. --}}
    class="grid cursor-pointer {{ $votesUnder ? 'grid-cols-1' : 'grid-cols-[32px_minmax(0,1fr)]' }} gap-3 overflow-hidden transition-colors hover:border-rg-border2 hover:bg-rg-cardHover has-[[data-post-card-open]:focus-visible]:ring-2 has-[[data-post-card-open]:focus-visible]:ring-rg-accent has-[[data-post-card-open]:focus-visible]:ring-offset-2 has-[[data-post-card-open]:focus-visible]:ring-offset-rg-bg"
>
    @unless($votesUnder)
        @if($cardVotes !== null)
            @include('livewire.voting.partials.card-arrows', $cardVotes)
        @else
            <div data-testid="post-card-voting" class="w-8 pt-1.5" wire:click.stop wire:keydown.stop>
                <x-ui.vote-rail :score="$post->score" active="none" />
            </div>
        @endif
    @endunless

    <div class="min-w-0">
        {{-- The author as under a post on its own page: the same size of picture beside the name. --}}
        <div class="flex min-w-0 items-start gap-3">
            @if($post->user?->public_username)
                <a href="{{ route('profile.show', $post->user->public_username) }}" wire:navigate x-on:click.stop class="shrink-0 rounded-full focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent">
                    <x-ui.avatar :src="$post->user?->resolved_avatar_url" :srcset="$post->user?->resolved_avatar_srcset" :avif-srcset="$post->user?->resolved_avatar_avif_srcset" :name="$post->user->resolved_display_name" size="lg" />
                </a>
            @else
                <x-ui.avatar :src="$post->user?->resolved_avatar_url" :srcset="$post->user?->resolved_avatar_srcset" :avif-srcset="$post->user?->resolved_avatar_avif_srcset" :name="$post->user?->resolved_display_name ?? __('ui.user.unknown')" size="lg" />
            @endif
            <div class="min-w-0 flex-1">
                @if($post->user?->public_username)
                    <span class="flex min-w-0 items-center gap-1.5">
                        <a href="{{ route('profile.show', $post->user->public_username) }}" wire:navigate x-on:click.stop {{ \App\Support\Locale\WrittenText::dir($post->user->resolved_display_name) }} class="block w-fit max-w-full truncate text-[13px] font-semibold text-rg-text hover:underline focus-visible:outline-none">{{ $post->user->resolved_display_name }}</a>
                        <x-user.level :user="$post->user" />
                    </span>
                @else
                    <span {{ \App\Support\Locale\WrittenText::dir($post->user?->resolved_display_name ?? __('ui.user.unknown')) }} class="block w-fit max-w-full truncate text-[13px] font-semibold text-rg-text">{{ $post->user?->resolved_display_name ?? __('ui.user.unknown') }}</span>
                @endif
                <span class="block truncate text-xs text-rg-muted">
                    @if($post->user?->public_username)
                        <bdi>{{ '@' . $post->user->public_username }}</bdi>
                    @endif
                    @if($post->published_at)
                        {{ $post->user?->public_username ? ' · ' : '' }}{{ $post->published_at->diffForHumans() }}
                    @endif
                </span>
            </div>
        </div>

        <h3 data-testid="post-card-title" {{ \App\Support\Locale\WrittenText::dir($post->title) }} class="mt-3 break-words text-base font-bold leading-snug text-rg-text">
            @if($post->exists)
                {{-- The one control that opens the post: its own address, for search engines and a new tab — which a
                     modified click opens alone — while a plain click, or Enter on it, opens its panel as a click
                     anywhere on the card does. Said, not only shown: a screen reader moving among the posts hears
                     which one is open. --}}
                <a
                    href="{{ route('posts.show', $post) }}"
                    x-ref="openPost"
                    data-post-card-open
                    data-testid="post-card-link"
                    {{ \App\Support\Locale\WrittenText::dir($post->title) }}
                    @if ($selected) aria-current="true" @endif
                    x-bind:aria-current="selected ? 'true' : null"
                    class="focus-visible:outline-none"
                    x-on:click="if ($event.metaKey || $event.ctrlKey || $event.shiftKey || $event.altKey) { $event.stopPropagation() } else { $event.preventDefault() }"
                >{{ $post->title }}</a>
            @else
                {{ $post->title }}
            @endif
        </h3>

        @if($post->truncated_description)
            <p {{ \App\Support\Locale\WrittenText::dir($post->truncated_description) }} class="mt-2 break-words text-[13px] leading-snug text-rg-muted">{{ $post->truncated_description }}</p>
        @endif

        @if($post->category)
            <div class="mt-2">
                <x-posts.category-link :category="$post->category" test-id="post-card-category" />
            </div>
        @endif

        @php
            // A video plays without its poster's file too: it still shows.
            $feedImageVideo = $postImagePresenter->video($post, \App\Enums\PostImageContext::Feed);
        @endphp
        @if($post->public_image_url || $feedImageVideo)
            @php
                $feedImage = $postImagePresenter->responsive($post, \App\Enums\PostImageContext::Feed);
                // A page that shows a picture not known to be safe is labelled adult; a card without one labels nothing.
                \App\Support\Seo\AdultContent::drawn(request(), $post);
            @endphp
            <div class="mt-3">
                <x-media.post-image
                    :post="$post"
                    :src="$feedImage?->src"
                    :srcset="$feedImage?->srcset"
                    :avif-srcset="$feedImage?->avifSrcset"
                    :sizes="$feedImage?->sizes"
                    :width="$feedImage?->width"
                    :height="$feedImage?->height"
                    :video="$feedImageVideo"
                    context="feed"
                    {{-- The title read off the card, so the viewer shows it at once without carrying it twice. --}}
                    open-fullscreen="$dispatch('open-post-viewer', { postId: {{ $post->id }}, title: $el.closest('[data-post-id]')?.querySelector('[data-testid=post-card-title]')?.textContent.trim() })"
                    testid="post-card-image-open"
                    :loading="$eagerImage ? null : 'lazy'"
                />
            </div>
        @else
            <div class="mt-3">
                <x-ui.image-placeholder :label="__('ui.post.image_alt_fallback')" ratio="feed" />
            </div>
        @endif

        @if($post->tags->isNotEmpty())
            <div class="mt-3">
                <x-posts.tag-links :tags="$post->tags" test-id="post-card-tags" />
            </div>
        @endif

        <div class="mt-3 space-y-2.5" wire:click.stop wire:keydown.stop>
            @if($post->exists)
                @foreach($ratingGroups as $ratingGroup)
                    @include('livewire.voting.partials.card-question', [
                        'postId' => $post->id,
                        'drawn' => true,
                        'ownPost' => auth()->check() && (int) $post->user_id === (int) auth()->id(),
                        'group' => $ratingGroup,
                        'groupKey' => $ratingGroup->key,
                        'selectedOptionId' => $ratingVotingState[$ratingGroup->key]['selected_option_id'] ?? null,
                        'waiting' => $ratingVotingState[$ratingGroup->key]['waiting'] ?? false,
                        'canVote' => $viewerState['canVote'] ?? false,
                        'distribution' => $ratingVotingState[$ratingGroup->key]['distribution'] ?? [],
                        'options' => $ratingVotingState[$ratingGroup->key]['options'] ?? null,
                        'reading' => $ratingVotingState[$ratingGroup->key]['reading'] ?? [],
                        'scale' => $ratingVotingState[$ratingGroup->key]['scale'] ?? null,
                        'error' => '',
                    ])
                @endforeach
            @endif
        </div>

        <footer class="mt-3.5 flex flex-wrap items-center justify-between gap-3 border-t border-rg-border pt-2.5" wire:click.stop wire:keydown.stop>
            <div class="flex flex-wrap items-center gap-4">
                @if($votesUnder)
                    @if($cardVotes !== null)
                        @include('livewire.voting.partials.card-arrows', $cardVotes)
                    @else
                        <div data-testid="post-card-voting" class="shrink-0">
                            <x-ui.vote-rail :score="$post->score" active="none" orientation="horizontal" />
                        </div>
                    @endif
                @endif
                @if($postCardSettings->featureEnabled('show_comments'))
                <x-ui.action-button
                    icon="comment"
                    wire:click="$dispatch('select-post', { postId: {{ $post->exists ? $post->id : 'null' }}, focus: 'comments' })"
                >
                    <span data-comments-count>{{ $post->comments_count ?? 0 }}</span>
                </x-ui.action-button>
                <span class="sr-only" data-comments-label>{{ trans_choice('ui.comments.count', $post->comments_count ?? 0, ['count' => $post->comments_count ?? 0]) }}</span>
                @endif
                @if($postCardSettings->featureEnabled('show_share_buttons'))
                @if($post->exists)
                    <x-ui.action-button icon="share" x-on:click="$dispatch('open-share', { postId: {{ $post->id }} })" data-testid="post-card-share">{{ __('sharing.share') }}</x-ui.action-button>
                @else
                    <x-ui.action-button icon="share" data-testid="post-card-share">{{ __('sharing.share') }}</x-ui.action-button>
                @endif
                @endif
                @if($postCardSettings->featureEnabled('show_saved_posts'))
                @auth
                    @if($post->exists)
                        <livewire:posts.save-post-button
                            :post-id="$post->id"
                            :preloaded-saved="$viewerState['saved'] ?? null"
                            :key="'post-card-save-'.$post->id"
                        />
                    @endif
                @endauth
                @endif
            </div>

            @if($post->exists && ($canReportPost || $canDeletePost || $canModeratePost))
                {{-- The footer keeps its keys from the card, Escape included, so
                     the menu hears Escape here. --}}
                <div class="relative ms-auto" x-on:keydown.escape="postMenuOpen = false">
                    <button
                        type="button"
                        data-menu-toggle
                        x-on:click="postMenuOpen = ! postMenuOpen; if (postMenuOpen) $dispatch('dropdown-opened', menuId)"
                        aria-label="{{ __('ui.a11y.post_actions') }}"
                        data-testid="post-actions-menu-{{ $post->id }}"
                        class="cursor-pointer rounded-rgSm p-1 text-rg-muted transition hover:bg-rg-card2 hover:text-rg-text focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent"
                    >
                        <x-ui.icon name="more" class="size-4" />
                    </button>

                    <div
                        x-cloak
                        x-show="postMenuOpen"
                        x-on:click.outside="postMenuOpen = false"
                        class="absolute bottom-full inset-e-0 z-20 mb-2 w-44 rounded-rgControl border border-rg-border bg-rg-card2 p-1 shadow-rgDropdown"
                    >
                        @if($canReportPost)
                            <div data-testid="post-card-report">
                                <x-reports.report-button type="post" :id="$post->id" closes="postMenuOpen" />
                            </div>
                        @endif

                        @if($canDeletePost)
                            <button
                                type="button"
                                data-testid="post-card-delete"
                                x-on:click="postMenuOpen = false; deleteOpen = true"
                                class="flex w-full cursor-pointer items-center rounded-rgSm px-3 py-1.5 text-start text-sm font-semibold text-rg-dangerText transition hover:bg-rg-dangerSoft focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-dangerText"
                            >
                                {{ __('ui.post.delete') }}
                            </button>
                        @endif

                        @if($canModeratePost)
                            {{-- Drawn only for those who may moderate: for anyone else it shows nothing, at a component's cost per card. --}}
                            <livewire:moderation.inline-post-moderation
                                :post-id="$post->id"
                                :post="$post"
                                variant="menu"
                                :key="'post-card-moderation-'.$post->id"
                            />
                        @endif

                    </div>
                </div>

                <x-ui.modal title="{{ __('ui.post.delete_confirm_title') }}" :title-key="$post->id" state="deleteOpen" size="sm" close-on-escape>
                    <div class="space-y-4">
                        <p class="text-sm leading-6 text-rg-muted">{{ __('ui.post.delete_confirm_description', ['days' => \App\Support\Posts\PostRetention::days()]) }}</p>

                        <div class="flex justify-end gap-2">
                            <x-ui.button type="button" variant="ghost" x-on:click="deleteOpen = false">{{ __('ui.actions.cancel') }}</x-ui.button>
                            <x-ui.button
                                type="button"
                                variant="danger"
                                wire:click="$dispatch('delete-post', { postId: {{ $post->id }} })"
                                x-on:click="deleteOpen = false"
                            >
                                {{ __('ui.actions.delete') }}
                            </x-ui.button>
                        </div>
                    </div>
                </x-ui.modal>
            @endif

            {{-- Share and the full-screen picture open the page's one dialog
                 for them (livewire:posts.post-share-dialog, livewire:posts.post-viewer). --}}
        </footer>

        <p
            x-cloak
            x-show="postVoteError"
            x-text="postVoteError"
            data-testid="post-card-vote-error"
            class="mt-2 text-xs font-medium text-rg-danger"
        ></p>

    </div>
</x-ui.card>
