<?php

namespace App\Queries\Posts;

use App\Enums\PostStatus;
use App\Models\Post;
use Illuminate\Database\Eloquent\Builder;

final class PublishedPostDetailsQuery
{
    /** What a post's page and panel draw of it. */
    private const array RELATIONS = ['user', 'tags', 'category', 'imageAsset.variants', 'user.avatarAsset.variants'];

    public function find(int $postId): ?Post
    {
        return $this->query()->find($postId);
    }

    public function findOrFail(int $postId): Post
    {
        return $this->query()->findOrFail($postId);
    }

    /**
     * The post as find() would give it, from a copy the request has already read — the route's — rather than
     * reading the same row again: what the page draws is loaded onto it. Null for a post find() would not give.
     */
    public function loadedOnto(Post $post): ?Post
    {
        if (! $post->exists || $post->trashed() || $post->status !== PostStatus::Published) {
            return null;
        }

        return $post->loadMissing([...self::RELATIONS, ...Post::authorLevelRelations()]);
    }

    /** Whether the post is one its own page would show, without loading it. */
    public function isPublished(int $postId): bool
    {
        return Post::query()->published()->whereKey($postId)->exists();
    }

    /** @return Builder<Post> */
    private function query(): Builder
    {
        return Post::query()
            ->published()
            ->with(self::RELATIONS)
            ->withAuthorLevels();
    }
}
