{{--
    The endless feed (docs/architecture/performance.md, "The endless feed"): the page's posts, and those the feed goes
    on with put after them as the visitor nears the last (rgEndlessFeed, resources/js/endless-feed.js). Cards far from
    the screen wait in boxes of their height, and come back as the visitor nears them (resources/js/feed-window.js).

    The page's numbered links stay in it, out of sight once the script runs: crawlers follow them to every post, and
    without the script they are the way on.
--}}
<div
    x-data="rgEndlessFeed"
    x-on:post-deleted.window="take($event.detail.postId)"
    x-on:post-moderated.window="$event.detail.action === 'hidden' && take($event.detail.postId)"
    x-on:post-comments-counted.window="count($event.detail)"
    x-on:feed-started-over.window="startOver()"
    {{-- The post open in the panel, as the cards hear it: a card put back after it was far from the screen shows it too. --}}
    x-on:post-selected.window="selection = $event.detail.postId"
    x-on:clear-selected-post.window="selection = null"
    class="grid min-w-0 gap-4 sm:gap-5"
    data-testid="endless-feed"
>
    <div x-ref="posts" class="grid min-w-0 gap-4 sm:gap-5">
        @include('livewire.feed.partials.cards', ['opensTheFeed' => true])
    </div>

    @if($paginator->hasPages())
        <div x-show="false" class="mt-2" data-testid="endless-feed-pages">
            {{ $paginator->links() }}
        </div>
    @endif

    <div x-ref="end" x-cloak class="min-w-0" data-testid="endless-feed-end">
        <div x-show="loading" aria-hidden="true">
            @include('livewire.feed.partials.card-skeleton')
        </div>
        {{-- What nearing the end does by itself, for whoever stopped before it, and to try again after a failure. --}}
        <button
            type="button"
            x-show="$wire.hasMore && ! loading"
            x-on:click="more(true)"
            class="{{ \App\Support\View\ButtonLook::classes('secondary', 'md', fullWidth: true) }}"
            data-testid="endless-feed-more"
        >{{ __('ui.feed.show_more') }}</button>
        <p x-show="! $wire.hasMore && $wire.shown.length > @js($paginator->perPage())" class="py-2 text-center text-sm text-rg-muted" data-testid="endless-feed-over">{{ __('ui.feed.all_seen') }}</p>
        <p role="status" class="sr-only" x-text="loading ? @js(__('ui.feed.loading_more')) : ''"></p>
    </div>
</div>
