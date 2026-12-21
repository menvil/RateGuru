<div>
    <div wire:loading class="grid gap-4 transition-opacity duration-200 sm:gap-5" data-testid="post-feed-loading">
        <x-ui.card variant="post">
            <x-ui.skeleton shape="block" height="h-48" />
            <x-ui.skeleton shape="line" width="w-3/4" class="mt-3" />
            <x-ui.skeleton shape="line" width="w-1/2" class="mt-2" />
        </x-ui.card>
    </div>

    <div wire:loading.remove class="grid gap-4 transition-opacity duration-200 sm:gap-5">
        @if($posts->isEmpty())
            {{-- A search that found nothing says so, in the authors' feed too. --}}
            @if(filled($search))
                <x-ui.empty-state
                    :title="__('ui.feed.no_results_title')"
                    :description="\App\Support\Locale\IsolatedTranslation::line('ui.feed.no_results_description', ['search' => $search])"
                    class="-mx-2 w-[calc(100%+1rem)] rounded-none! sm:mx-0 sm:w-full sm:rounded-rgCard!"
                    data-testid="feed-empty-state"
                />
            @elseif($followingOnly)
                <x-ui.empty-state
                    :title="__('ui.feed.following_empty_title')"
                    :description="__('ui.feed.following_empty_description')"
                    class="-mx-2 w-[calc(100%+1rem)] rounded-none! sm:mx-0 sm:w-full sm:rounded-rgCard!"
                    data-testid="feed-empty-state"
                />
            @else
                <x-ui.empty-state
                    :title="__('ui.feed.no_posts_title')"
                    :description="__('ui.feed.no_posts_description')"
                    class="-mx-2 w-[calc(100%+1rem)] rounded-none! sm:mx-0 sm:w-full sm:rounded-rgCard!"
                    data-testid="feed-empty-state"
                />
            @endif
        @else
            @foreach($posts as $post)
                <x-feed.post-card
                    :post="$post"
                    :selected="$selectedPostId === $post->id"
                    :rating-groups="$ratingGroups"
                    :rating-voting-state="$ratingVotingStates[$post->id] ?? []"
                    :viewer-state="$viewerStates[$post->id] ?? []"
                    :can-delete-post="$deletePermissions[$post->id] ?? false"
                    :can-report-post="$reportPermissions[$post->id] ?? false"
                    :can-moderate-post="$moderationPermissions[$post->id] ?? false"
                    :eager-image="$loop->first"
                    wire:key="{{ $post->id }}"
                />
            @endforeach

            @if($paginator->hasPages())
                <div class="mt-2">
                    {{ $paginator->links() }}
                </div>
            @endif
        @endif
    </div>

    {{-- The list's one voting, which its cards hand their votes to (docs/architecture/performance.md, "One voting per list"). --}}
    <livewire:voting.card-voting :key="'card-voting'" />
</div>
