@use('App\Support\Locale\LocalNumber')
<div data-testid="profile-page" class="mx-auto w-full max-w-4xl">
    @if ($structuredData !== null)
        @push('meta')
            <script type="application/ld+json">{!! $structuredData !!}</script>
        @endpush
    @endif

    {{-- Profile Header --}}
    <section
        data-testid="profile-header"
        data-screenshot="profile-header"
        class="rounded-rgCard border border-rg-border bg-rg-card p-5 sm:p-6"
    >
        <div class="flex flex-col gap-5 sm:flex-row sm:items-start sm:justify-between">
            <div class="flex min-w-0 items-center gap-4">
                <div data-testid="profile-avatar">
                    <x-ui.avatar
                        :src="$profileUser->resolved_avatar_url"
                        :srcset="$profileUser->resolved_avatar_srcset"
                        :avif-srcset="$profileUser->resolved_avatar_avif_srcset"
                        :name="$this->displayName"
                        size="xl"
                        loading="eager"
                    />
                </div>

                <div data-testid="profile-identity" class="min-w-0">
                    <h1 {{ \App\Support\Locale\WrittenText::dir($this->displayName) }} class="w-fit max-w-full truncate text-2xl font-semibold text-rg-text">{{ $this->displayName }}</h1>
                    <p class="mt-0.5 flex min-w-0 flex-wrap items-center gap-1.5 text-sm text-rg-muted"><bdi class="min-w-0 break-all">{{ '@' . $profileUser->username }}</bdi> <x-user.level :user="$profileUser" /></p>

                    @if($profileUser->bio)
                        <p {{ \App\Support\Locale\WrittenText::dir($profileUser->bio) }} class="mt-2 max-w-md text-sm leading-relaxed text-rg-text2" data-testid="profile-bio">{{ $profileUser->bio }}</p>
                    @endif

                    @if($profileUser->profile_website_url)
                        <a
                            href="{{ $profileUser->profile_website_url }}"
                            target="_blank"
                            rel="ugc nofollow noopener noreferrer"
                            dir="ltr"
                            class="mt-1 inline-flex items-center gap-1 text-xs text-rg-accent hover:underline"
                            data-testid="profile-website"
                        >
                            {{ $profileUser->profile_website_url }}
                        </a>
                    @endif
                </div>
            </div>

            <div class="flex shrink-0 items-center gap-2">
                @if($this->isOwner)
                    <a
                        href="{{ route('profile.edit') }}"
                        data-testid="edit-profile-link"
                        class="inline-flex h-8 cursor-pointer items-center justify-center gap-2 rounded-rgControl border border-rg-border2 bg-rg-card px-3 text-xs font-semibold text-rg-text2 transition-colors hover:bg-rg-card2 hover:text-rg-text focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent focus-visible:ring-offset-2 focus-visible:ring-offset-rg-bg"
                    >
                        {{ __('profile.edit_profile') }}
                    </a>
                @endif

                @if($this->canSeeFollowButton)
                    <livewire:follows.follow-button :author="$profileUser" />
                @endif

                @if($this->canSeeReportUserPlaceholder)
                    <div data-testid="report-user-button" x-data="{ reportOpen: false }">
                        <x-ui.button
                            type="button"
                            variant="ghost"
                            size="sm"
                            x-on:click="reportOpen = true"
                        >
                            {{ __('ui.user.report') }}
                        </x-ui.button>
                        <x-ui.modal :title="__('ui.user.report_title')" state="reportOpen" size="md" close-on-escape>
                            <livewire:reports.report-modal
                                reportable-type="user"
                                :reportable-id="$profileUser->id"
                                variant="inline"
                                :key="'profile-report-user-'.$profileUser->id"
                            />
                        </x-ui.modal>
                    </div>
                @endif
            </div>
        </div>

        {{-- Stats Row --}}
        <div data-testid="profile-stats" class="mt-6 flex flex-wrap gap-4">
            <div class="text-center">
                <div class="text-lg font-bold text-rg-text">{{ LocalNumber::format($this->stats->publicPostsCount) }}</div>
                <div class="text-xs font-medium text-rg-muted">{{ __('profile.posts') }}</div>
            </div>
            <div class="text-center" data-testid="followers-count">
                <div class="text-lg font-bold text-rg-text">{{ LocalNumber::format($this->stats->followersCount) }}</div>
                <div class="text-xs font-medium text-rg-muted">{{ __('follows.followers') }}</div>
            </div>
            <div class="text-center" data-testid="following-count">
                <div class="text-lg font-bold text-rg-text">{{ LocalNumber::format($this->stats->followingCount) }}</div>
                <div class="text-xs font-medium text-rg-muted">{{ __('follows.following_count') }}</div>
            </div>
            @if($this->isOwner && $this->stats->savedPostsCount !== null)
                <div class="text-center" data-testid="saved-count">
                    <div class="text-lg font-bold text-rg-text">{{ LocalNumber::format($this->stats->savedPostsCount) }}</div>
                    <div class="text-xs font-medium text-rg-muted">{{ __('profile.saved') }}</div>
                </div>
            @endif
        </div>
    </section>

    {{-- Profile Tabs --}}
    <div data-testid="profile-tabs" class="mt-6">
        <div class="flex items-center justify-between border-b border-rg-border">
            <div class="flex overflow-x-auto">
            <button
                wire:click="setTab('posts')"
                data-testid="profile-tab-posts"
                class="shrink-0 border-b-2 px-4 py-2 text-sm font-medium transition-colors focus-visible:outline-none {{ $tab === 'posts' ? 'border-rg-accent text-rg-accent' : 'border-transparent text-rg-muted hover:text-rg-text' }}"
            >
                {{ __('profile.posts') }}
            </button>

            @if($this->canSeeActivity)
            <button
                wire:click="setTab('activity')"
                data-testid="profile-tab-activity"
                class="shrink-0 border-b-2 px-4 py-2 text-sm font-medium transition-colors focus-visible:outline-none {{ $tab === 'activity' ? 'border-rg-accent text-rg-accent' : 'border-transparent text-rg-muted hover:text-rg-text' }}"
            >
                {{ __('profile.activity') }}
            </button>
            @endif

            @if($this->offersMedalsTab)
                <button
                    wire:click="setTab('medals')"
                    data-testid="profile-tab-medals"
                    class="shrink-0 border-b-2 px-4 py-2 text-sm font-medium transition-colors focus-visible:outline-none {{ $tab === 'medals' ? 'border-rg-accent text-rg-accent' : 'border-transparent text-rg-muted hover:text-rg-text' }}"
                >
                    {{ __('engagement.medals.title') }}
                </button>
            @endif

            @if($this->offersSavedTab)
                <button
                    wire:click="setTab('saved')"
                    data-testid="profile-tab-saved"
                    class="shrink-0 border-b-2 px-4 py-2 text-sm font-medium transition-colors focus-visible:outline-none {{ $tab === 'saved' ? 'border-rg-accent text-rg-accent' : 'border-transparent text-rg-muted hover:text-rg-text' }}"
                >
                    {{ __('profile.saved') }}
                </button>
            @endif
            </div>
        </div>

        {{-- Tab Content --}}
        <div class="mt-6" data-testid="profile-tab-content">
            @if($tab === 'posts')
                <div data-testid="profile-posts-tab">
                    {{-- The owner's video posts still being processed: not out yet, so not
                         among the posts, but not lost from view. One that fails leaves here,
                         and its author hears of it in their notifications. --}}
                    @if((int) $this->getPage() === 1 && $this->processingVideos->isNotEmpty())
                        <ul class="mb-4 space-y-2" data-testid="profile-processing-videos" aria-label="{{ __('profile.processing_videos') }}">
                            @foreach($this->processingVideos as $draft)
                                <li class="flex items-center gap-3 rounded-rgCard border border-rg-border bg-rg-card px-4 py-3" wire:key="profile-processing-{{ $draft->id }}">
                                    <div class="min-w-0 flex-1">
                                        <p {{ \App\Support\Locale\WrittenText::dir($draft->title) }} class="truncate text-sm font-semibold text-rg-text">{{ $draft->title }}</p>
                                    </div>
                                    <x-ui.badge variant="accent" size="sm">{{ __('profile.processing_video') }}</x-ui.badge>
                                </li>
                            @endforeach
                        </ul>
                    @endif

                    @if($this->posts->isEmpty())
                        <x-ui.empty-state
                            :title="__('profile.no_posts')"
                            :description="__('profile.no_posts_description')"
                        />
                    @else
                        <div data-testid="profile-posts-grid" class="space-y-4">
                            @foreach($this->posts as $post)
                                <x-feed.post-card
                                    :post="$post"
                                    :rating-groups="$ratingGroups"
                                    :viewer-state="$viewerStates[$post->id] ?? []"
                                    :rating-voting-state="$ratingVotingStates[$post->id] ?? []"
                                    :eager-image="$loop->first"
                                    wire:key="profile-post-{{ $post->id }}"
                                />
                            @endforeach
                        </div>

                        <div class="mt-6">
                            {{ $this->posts->links() }}
                        </div>
                    @endif
                </div>

            @elseif($tab === 'activity')
                <div data-testid="profile-activity-tab">
                    @if(! $this->canSeeActivity)
                        <div data-testid="profile-activity-private" class="py-8 text-center text-sm text-rg-muted">
                            {{ __('profile.activity_private') }}
                        </div>
                    @elseif($this->ratingActivity->isEmpty())
                        <x-ui.empty-state
                            :title="__('profile.no_activity')"
                            description=""
                        />
                    @else
                        <div class="space-y-3">
                            @foreach($this->ratingActivity as $vote)
                                <div class="rounded-rgCard border border-rg-border bg-rg-card p-4" data-testid="profile-activity-item">
                                    <div class="flex items-start justify-between gap-4">
                                        <div class="min-w-0">
                                            <p {{ \App\Support\Locale\WrittenText::dir($vote->post?->title) }} class="truncate text-sm font-medium text-rg-text">{{ $vote->post->title ?? '—' }}</p>
                                            @if($vote->group && $vote->option)
                                                <p class="mt-1 text-xs text-rg-muted">
                                                    <bdi>{{ $vote->group->translatedLabel() }}</bdi>:
                                                    <span class="font-medium text-rg-text2"><bdi>{{ $vote->option->translatedLabel() }}</bdi></span>
                                                </p>
                                            @endif
                                        </div>
                                        <time class="shrink-0 text-xs text-rg-muted">{{ $vote->created_at->diffForHumans() }}</time>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </div>

            @elseif($tab === 'medals' && $this->offersMedalsTab)
                <div data-testid="profile-medals-tab" class="space-y-6">
                    @foreach($this->medalShowcase as $collection)
                        <section aria-label="{{ $collection['name'] }}">
                            <div class="mb-3 flex items-baseline justify-between gap-3">
                                <h2 class="text-base font-semibold text-rg-text">{{ $collection['name'] }}</h2>
                                <p class="text-xs text-rg-muted">{{ __('engagement.medals.earned_of', ['earned' => LocalNumber::format($collection['earned']), 'total' => LocalNumber::format($collection['total'])]) }}</p>
                            </div>
                            <ul class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                                @foreach($collection['medals'] as $medal)
                                    <li data-testid="profile-medal" @class(['opacity-60' => ! $medal['earned'] && ! $medal['silhouette']])>
                                        @php
                                            $label = $medal['silhouette'] ? __('engagement.medals.hidden') : $medal['name'];
                                        @endphp
                                        @if($medal['silhouette'])
                                            <div class="flex h-full flex-col items-center gap-2 rounded-xl border border-rg-border bg-rg-card p-3 text-center">
                                                @include('engagement.medal-art', ['art' => null, 'tier' => 0, 'size' => 56, 'alt' => $label, 'silhouette' => true])
                                                <p class="text-xs font-semibold text-rg-text2">{{ $label }}</p>
                                                <p class="text-[11px] text-rg-muted">{{ __('engagement.medals.hidden_hint') }}</p>
                                            </div>
                                        @else
                                            <a @if($medal['linked']) href="{{ route('medals.show', $medal['key']) }}" wire:navigate @endif class="flex h-full flex-col items-center gap-2 rounded-xl border border-rg-border bg-rg-card p-3 text-center {{ $medal['linked'] ? 'hover:bg-rg-card2' : '' }}">
                                                @include('engagement.medal-art', ['art' => $medal['art'], 'artAvif' => $medal['artAvif'] ?? null, 'tier' => $medal['tier'], 'size' => 56, 'alt' => $label, 'grey' => ! $medal['earned']])
                                                <p class="text-xs font-semibold text-rg-text">{{ $label }}</p>
                                                <p class="text-[11px] text-rg-muted">
                                                    {{ $medal['earned'] ? ($medal['tierName'] ?? __('engagement.medals.earned')) : __('engagement.medals.not_yet') }}
                                                    · {{ __('engagement.medals.rarity_short', ['share' => LocalNumber::decimal($medal['rarity'], 1)]) }}
                                                </p>
                                            </a>
                                        @endif
                                    </li>
                                @endforeach
                            </ul>
                        </section>
                    @endforeach
                </div>
            @elseif($tab === 'saved' && $this->isOwner)
                <div data-testid="profile-saved-tab">
                    @if($this->savedPosts?->isEmpty())
                        <x-ui.empty-state
                            :title="__('profile.saved')"
                            description=""
                        />
                    @elseif($this->savedPosts)
                        <div class="space-y-4" data-testid="profile-saved-posts-grid">
                            @foreach($this->savedPosts as $post)
                                <x-feed.post-card
                                    :post="$post"
                                    :rating-groups="$ratingGroups"
                                    :viewer-state="$viewerStates[$post->id] ?? []"
                                    :rating-voting-state="$ratingVotingStates[$post->id] ?? []"
                                    :eager-image="$loop->first"
                                    wire:key="profile-saved-post-{{ $post->id }}"
                                />
                            @endforeach
                        </div>
                        <div class="mt-6">
                            {{ $this->savedPosts->links() }}
                        </div>
                    @endif
                </div>
            @endif
        </div>
    </div>

    {{-- The list's one voting, which its cards hand their votes to (docs/architecture/performance.md, "One voting per list"). --}}
    <livewire:voting.card-voting :key="'card-voting'" />
</div>
