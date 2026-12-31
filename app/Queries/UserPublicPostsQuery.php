<?php

namespace App\Queries;

use App\Contracts\Persistence\StablePaginationBoundary;
use App\Models\Post;
use App\Models\User;
use App\Support\Engagement\EngagementOnSite;
use Illuminate\Pagination\LengthAwarePaginator;

final class UserPublicPostsQuery implements StablePaginationBoundary
{
    /**
     * Every post on the page is the profile's own, so its author is the profile's member as given — not read again for
     * the cards — and what the cards draw of them (avatar, level) is loaded onto that member once, where the profile's
     * header finds it too.
     *
     * @return LengthAwarePaginator<int, Post>
     */
    public function forProfile(User $user, int $perPage = 12): LengthAwarePaginator
    {
        $posts = Post::query()
            ->published()
            ->where('user_id', $user->id)
            ->with(['imageAsset.variants', 'tags', 'category'])
            ->latest('published_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        if ($posts->isNotEmpty()) {
            $user->loadMissing(['avatarAsset.variants', ...app(EngagementOnSite::class)->levelRelations()]);
            $posts->getCollection()->each(fn (Post $post) => $post->setRelation('user', $user));
        }

        return $posts;
    }
}
