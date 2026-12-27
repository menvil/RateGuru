{{-- A feed's cards: the first of the feed's own ($opensTheFeed) with its picture fetched at once, those an endless feed
     goes on with (PostFeed::more()) as they come near. --}}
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
        :eager-image="$opensTheFeed && $loop->first"
        wire:key="{{ $post->id }}"
    />
@endforeach
