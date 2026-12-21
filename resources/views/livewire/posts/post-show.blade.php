@inject('postImagePresenter', \App\Support\Media\PostImagePresenter::class)
@section('title', $pageTitle)
{{-- Its own canonical address and share card below, so the layout writes none. --}}
@section('own-share-meta', '1')

@push('meta')
    <link rel="canonical" href="{{ canonical_post_url($post) }}">
    {{-- Search engines keep a post out of SafeSearch unless it is known to be safe: nudity, or not rated yet. The
         layout labels the page (AdultContent), as it does any page showing such a picture. --}}
    @php \App\Support\Seo\AdultContent::drawn(request(), $post); @endphp
    <script type="application/ld+json">{!! \App\Support\Seo\PostStructuredData::json($post, $ogTitle, $ogImage->url) !!}</script>
    <meta property="og:type" content="article">
    <meta property="og:title" content="{{ $ogTitle }}">
    <meta property="og:site_name" content="{{ $ogSiteName }}">
    <meta property="og:locale" content="{{ $ogLocale }}">
    <meta property="og:description" content="{{ $ogDescription }}">
    {{-- The card's link is the plain address, like a share: whoever opens it reads the site in their own language. --}}
    <meta property="og:url" content="{{ app(\App\Support\Urls\PostUrl::class)->shareable($post) }}">
    <meta property="og:image" content="{{ $ogImage->url }}">
    @if($ogImage->secureUrl() !== null)
        <meta property="og:image:secure_url" content="{{ $ogImage->secureUrl() }}">
    @endif
    @if($ogImage->mimeType !== null)
        <meta property="og:image:type" content="{{ $ogImage->mimeType }}">
    @endif
    @if($ogImage->width !== null)
        <meta property="og:image:width" content="{{ $ogImage->width }}">
    @endif
    @if($ogImage->height !== null)
        <meta property="og:image:height" content="{{ $ogImage->height }}">
    @endif
    <meta property="og:image:alt" content="{{ $ogImage->alt }}">
    <meta name="description" content="{{ $searchDescription }}">
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="{{ $ogTitle }}">
    <meta name="twitter:description" content="{{ $ogDescription }}">
    <meta name="twitter:image" content="{{ $ogImage->url }}">
    <meta name="twitter:image:src" content="{{ $ogImage->url }}">
    <meta name="twitter:image:alt" content="{{ $ogImage->alt }}">
@endpush

<div
    data-testid="post-show"
    {{-- The post this page shows, for the sign-in dialog to name when it opens here (resources/js/auth-modal.js). --}}
    data-rg-post="{{ $post->id }}"
    x-data="{
        imageOpen: false,
        shareOpen: false,
        menuOpen: false,
        deleteOpen: false,
        scrollToComments() {
            const comments = this.$refs.postComments;
            if (comments) {
                comments.scrollIntoView({ behavior: 'smooth', block: 'start' });
            }
        }
    }"
    class="mx-auto w-full max-w-[820px] min-w-0 overflow-hidden"
>
    {{-- Inside the layout's own <main>: one a page. --}}
    <div class="min-w-0" data-testid="post-show-page">
        <article class="rounded-rgCard border border-rg-border bg-rg-card p-5">
            <section class="flex min-w-0 items-start justify-between gap-3" data-testid="post-show-meta">
                <div class="flex min-w-0 items-start gap-3">
                    @if($post->user?->public_username)
                        <a href="{{ route('profile.show', $post->user->public_username) }}" wire:navigate class="shrink-0 rounded-full focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent">
                            <x-ui.avatar :src="$post->user?->resolved_avatar_url" :srcset="$post->user?->resolved_avatar_srcset" :avif-srcset="$post->user?->resolved_avatar_avif_srcset" :name="$post->user->resolved_display_name" size="lg" />
                        </a>
                    @else
                        <x-ui.avatar :src="$post->user?->resolved_avatar_url" :srcset="$post->user?->resolved_avatar_srcset" :avif-srcset="$post->user?->resolved_avatar_avif_srcset" :name="$post->user?->resolved_display_name ?? __('ui.user.unknown')" size="lg" />
                    @endif

                    <div class="min-w-0">
                        @if($post->user?->public_username)
                            <span class="flex min-w-0 items-center gap-1.5">
                                <a href="{{ route('profile.show', $post->user->public_username) }}" wire:navigate {{ \App\Support\Locale\WrittenText::dir($post->user->resolved_display_name) }} class="block w-fit max-w-full truncate text-sm font-semibold text-rg-text hover:underline focus-visible:outline-none">{{ $post->user->resolved_display_name }}</a>
                                <x-user.level :user="$post->user" />
                            </span>
                        @else
                            <div {{ \App\Support\Locale\WrittenText::dir($post->user?->resolved_display_name ?? __('ui.user.unknown')) }} class="w-fit max-w-full truncate text-sm font-semibold text-rg-text">{{ $post->user?->resolved_display_name ?? __('ui.user.unknown') }}</div>
                        @endif

                        <div class="truncate text-xs text-rg-muted">
                            @if($post->user?->public_username)
                                <bdi>{{ '@' . $post->user->public_username }}</bdi>
                            @endif
                            @if($post->published_at)
                                {{ $post->user?->public_username ? ' · ' : '' }}{{ $post->published_at->diffForHumans() }}
                            @endif
                        </div>
                    </div>
                </div>

                <div class="flex shrink-0 items-center gap-2">
                    @if($post->user && $this->canSeeFollowButton)
                        <div data-testid="post-author-follow">
                            <livewire:follows.follow-button :author="$post->user" variant="compact" />
                        </div>
                    @endif
                </div>
            </section>

            <section class="mt-4">
                <h1 {{ \App\Support\Locale\WrittenText::dir($post->title) }} class="break-words text-base font-bold leading-snug text-rg-text">{{ $post->title }}</h1>

                @if($post->description)
                    <p {{ \App\Support\Locale\WrittenText::dir($post->description) }} class="mt-2 break-words text-[13px] leading-snug text-rg-muted">{{ $post->description }}</p>
                @endif
            </section>

            <div class="mt-4" data-testid="post-show-hero">
            @php
                // A video plays without its poster's file too: it still shows.
                $standaloneImageVideo = $postImagePresenter->video($post, \App\Enums\PostImageContext::Standalone);
            @endphp
            @if($post->public_image_url || $standaloneImageVideo)
                @php
                    $standaloneImage = $postImagePresenter->responsive($post, \App\Enums\PostImageContext::Standalone);
                @endphp
                <x-media.post-image
                    :post="$post"
                    :src="$standaloneImage?->src"
                    :srcset="$standaloneImage?->srcset"
                    :avif-srcset="$standaloneImage?->avifSrcset"
                    :sizes="$standaloneImage?->sizes"
                    :width="$standaloneImage?->width"
                    :height="$standaloneImage?->height"
                    :video="$standaloneImageVideo"
                    context="standalone"
                    open-fullscreen="imageOpen = true"
                    testid="post-show-image-open"
                />
            @else
                <x-ui.image-placeholder :label="__('ui.post.image_preview')" ratio="video" />
            @endif
            </div>

            @if($post->tags->isNotEmpty())
                <div class="mt-3">
                    <x-posts.tag-links :tags="$post->tags" test-id="post-show-tags" />
                </div>
            @endif

            @if($activeRatingGroups->isNotEmpty())
            <section class="mt-5 space-y-5" data-testid="post-show-rating-controls">
                @foreach($activeRatingGroups as $ratingGroup)
                    <div wire:click.stop wire:keydown.stop @class(['rg-post-ask' => in_array($ratingGroup->key, $askGroups, true)]) @if (in_array($ratingGroup->key, $askGroups, true)) data-testid="post-show-ask-{{ $ratingGroup->key }}" x-init="$el.scrollIntoView({ block: 'center' })" @endif>
                        <livewire:voting.rating-voting
                            :post="$post"
                            :group-key="$ratingGroup->key"
                            :group="$ratingGroup"
                            :variant="$ratingGroup->options->count() <= 2 ? 'default' : 'compact'"
                            :key="'post-show-rating-'.$ratingGroup->key.'-'.$post->id"
                        />
                    </div>
                @endforeach
            </section>
            @endif

            <footer class="mt-5 flex flex-wrap items-center justify-between gap-3 border-t border-rg-border pt-4" data-testid="post-show-footer">
                <div class="flex flex-wrap items-center gap-4">
                    <div data-testid="post-show-voting" @class(['rg-post-ask' => $askVote]) @if ($askVote && $askGroups === []) x-init="$el.scrollIntoView({ block: 'center' })" @endif>
                        <livewire:posts.post-voting
                            :post-id="$post->id"
                            :post="$post"
                            variant="pill"
                            :key="'post-show-voting-'.$post->id"
                        />
                    </div>

                    @if($projectSettings->featureEnabled('show_comments'))
                        <x-ui.action-button icon="comment" x-on:click="scrollToComments()" data-testid="post-show-comments-scroll">
                            {{ $post->comments_count ?? 0 }}
                        </x-ui.action-button>
                    @endif

                    @if($projectSettings->featureEnabled('show_share_buttons'))
                        <x-ui.action-button icon="share" x-on:click="shareOpen = true" data-testid="post-show-share-btn">{{ __('sharing.share') }}</x-ui.action-button>
                    @endif

                    @if($projectSettings->featureEnabled('show_saved_posts'))
                        @auth
                            <livewire:posts.save-post-button
                                :post-id="$post->id"
                                :key="'post-show-save-'.$post->id"
                            />
                        @endauth
                    @endif
                </div>

                @if($canReportPost || $canDeletePost || $canModeratePost)
                    {{-- Its keys stop here, so the menu hears Escape here. --}}
                    <div class="relative" wire:click.stop wire:keydown.stop x-on:keydown.escape="menuOpen = false">
                        <button
                            type="button"
                            data-menu-toggle
                            x-on:click="menuOpen = ! menuOpen"
                            class="cursor-pointer rounded-rgSm p-1 text-rg-muted transition hover:bg-rg-card2 hover:text-rg-text focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent"
                            aria-label="{{ __('ui.a11y.post_actions') }}"
                            data-testid="post-show-actions-menu"
                        >
                            <x-ui.icon name="more" class="size-4" />
                        </button>

                        <div
                            x-cloak
                            x-show="menuOpen"
                            x-on:click.outside="menuOpen = false"
                            class="absolute inset-e-0 top-full z-20 mt-2 w-44 rounded-rgControl border border-rg-border bg-rg-card2 p-1 shadow-rgDropdown"
                        >
                            @if($canReportPost)
                                <div>
                                    <x-reports.report-button type="post" :id="$post->id" closes="menuOpen" />
                                </div>
                            @endif

                            @if($canDeletePost)
                                <button
                                    type="button"
                                    x-on:click="menuOpen = false; deleteOpen = true"
                                    class="flex w-full cursor-pointer items-center rounded-rgSm px-3 py-1.5 text-start text-sm font-semibold text-rg-dangerText transition hover:bg-rg-dangerSoft focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-dangerText"
                                >
                                    {{ __('ui.post.delete') }}
                                </button>
                            @endif

                            <livewire:moderation.inline-post-moderation
                                :post-id="$post->id"
                                :post="$post"
                                variant="menu"
                                :key="'post-show-moderation-'.$post->id"
                            />
                        </div>
                    </div>
                @endif
            </footer>

            {{-- The post's source is for moderators only (the admin's post viewer), never shown here. --}}
            @if($post->category)
                <section class="mt-4 flex flex-wrap items-center gap-2">
                    <x-posts.category-link :category="$post->category" test-id="post-show-category" />
                </section>
            @endif

            @if($projectSettings->featureEnabled('show_share_buttons'))
                <x-ui.modal title="{{ __('sharing.share_this_post') }}" state="shareOpen" size="lg" close-on-escape>
                    <x-sharing.share-buttons :post="$post" />
                </x-ui.modal>
            @endif

            @php
                // A video plays without its poster's file too: it still shows.
                $fullscreenImageVideo = $postImagePresenter->video($post, \App\Enums\PostImageContext::Fullscreen);
            @endphp
            @if($post->public_image_url || $fullscreenImageVideo)
                @php
                    $fullscreenImage = $postImagePresenter->responsive($post, \App\Enums\PostImageContext::Fullscreen);
                @endphp
                <x-ui.modal :title="$post->title" title-dir="auto" state="imageOpen" size="fullscreen" below-header close-on-escape>
                    <x-media.post-image
                        :post="$post"
                        :src="$fullscreenImage?->src"
                        :srcset="$fullscreenImage?->srcset"
                        :avif-srcset="$fullscreenImage?->avifSrcset"
                        :sizes="$fullscreenImage?->sizes"
                        :width="$fullscreenImage?->width"
                        :height="$fullscreenImage?->height"
                        :video="$fullscreenImageVideo"
                        context="fullscreen"
                        image-testid="post-fullscreen-image"
                        loading="lazy"
                    />
                </x-ui.modal>
            @endif

            @if($canDeletePost)
                <x-ui.modal title="{{ __('ui.post.delete_confirm_title') }}" state="deleteOpen" size="sm" close-on-escape>
                    <div class="space-y-4">
                        <p class="text-sm leading-6 text-rg-muted">{{ __('ui.post.delete_confirm_description', ['days' => \App\Support\Posts\PostRetention::days()]) }}</p>

                        @if($deleteError)
                            <p class="text-sm text-rg-dangerText">{{ $deleteError }}</p>
                        @endif

                        <div class="flex justify-end gap-2">
                            <x-ui.button type="button" variant="ghost" x-on:click="deleteOpen = false">{{ __('ui.actions.cancel') }}</x-ui.button>
                            <x-ui.button
                                type="button"
                                variant="danger"
                                wire:click="deletePost"
                                wire:loading.attr="disabled"
                                wire:target="deletePost"
                            >
                                {{ __('ui.actions.delete') }}
                            </x-ui.button>
                        </div>
                    </div>
                </x-ui.modal>
            @endif
        </article>

        {{-- Comments switched off hide the thread here too, as on the feed and in the drawer. --}}
        @if($projectSettings->featureEnabled('show_comments'))
            <section class="mt-8 scroll-mt-24" data-testid="post-show-comments" x-ref="postComments">
                <livewire:comments.comments-section
                    :post-id="$post->id"
                    :show-header="true"
                    :key="'comments-'.$post->id"
                />
            </section>
        @endif
    </div>
</div>
