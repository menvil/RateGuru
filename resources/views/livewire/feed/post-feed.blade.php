<div>
    {{-- A page turned takes the place of the one before; an endless feed only grows, so nothing of it is hidden while
         it asks for more. --}}
    @unless($endless)
        <div wire:loading class="grid gap-4 transition-opacity duration-200 sm:gap-5" data-testid="post-feed-loading">
            @include('livewire.feed.partials.card-skeleton')
        </div>
    @endunless

    <div @unless($endless) wire:loading.remove @endunless class="grid gap-4 transition-opacity duration-200 sm:gap-5">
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
        @elseif($endless)
            @include('livewire.feed.partials.endless')
        @else
            @include('livewire.feed.partials.cards', ['opensTheFeed' => true])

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
