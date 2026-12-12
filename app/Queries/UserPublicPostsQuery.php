<?php

namespace App\Queries;

use App\Contracts\Persistence\StablePaginationBoundary;
use App\Models\Post;
use App\Models\User;
use App\Support\Engagement\EngagementOnSite;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

final class UserPublicPostsQuery implements StablePaginationBoundary
{
    public function forProfile(User $user, int $perPage = 12): LengthAwarePaginator
    {
        return Post::query()
            ->published()
            ->where('user_id', $user->id)
            ->with(['user.avatarAsset.variants', 'imageAsset.variants', 'tags', 'category'])
            // Authors' levels, where members see them (EngagementOnSite).
            ->when(app(EngagementOnSite::class)->isOn(), fn (Builder $query) => $query->with('user.engagementProfile'))
            ->latest('published_at')
            ->orderByDesc('id')
            ->paginate($perPage);
    }
}
