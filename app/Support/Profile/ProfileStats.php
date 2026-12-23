<?php

namespace App\Support\Profile;

use App\Models\Post;
use App\Models\PostSave;
use App\Models\User;
use App\Support\Settings\ProjectSettingsManager;

final class ProfileStats
{
    /**
     * A count the page already has — its tab's list paginated over the same
     * posts — is taken as it is rather than asked for again.
     */
    public function forUser(User $profileUser, ?User $viewer = null, ?int $publicPostsCount = null, ?int $savedPostsCount = null): ProfileStatsData
    {
        $isOwner = $viewer !== null && $viewer->id === $profileUser->id;

        $publicPostsCount ??= Post::query()
            ->published()
            ->where('user_id', $profileUser->id)
            ->count();

        // Both in one read when the member was read without them — as a Livewire request reads its profile again.
        if ($profileUser->getAttribute('follower_relations_count') === null || $profileUser->getAttribute('following_relations_count') === null) {
            $profileUser->loadCount(['followerRelations', 'followingRelations']);
        }

        $followersCount = $profileUser->follower_relations_count;
        $followingCount = $profileUser->following_relations_count;

        $savedPostsCount = $isOwner && app(ProjectSettingsManager::class)->featureEnabled('show_saved_posts')
            // What the Saved tab lists: a saved post since hidden or deleted
            // by its author is not counted as one the owner can open.
            ? $savedPostsCount ?? PostSave::query()->where('user_id', $profileUser->id)->whereHas('post', fn ($post) => $post->published())->count()
            : null;

        return new ProfileStatsData(
            publicPostsCount: $publicPostsCount,
            followersCount: $followersCount,
            followingCount: $followingCount,
            savedPostsCount: $savedPostsCount,
        );
    }
}
