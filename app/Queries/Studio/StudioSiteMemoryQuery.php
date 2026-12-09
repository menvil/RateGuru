<?php

namespace App\Queries\Studio;

use App\Enums\CommentStatus;
use App\Enums\StudioPlanStatus;
use App\Models\Comment;
use App\Models\Post;
use App\Models\StudioDiscussionNode;
use App\Models\StudioPlan;
use App\Support\StudioAi\StudioSiteMemory;

/**
 * What the site already says, for the generation not to say it again
 * (StudioSiteMemory): the titles and comments of its latest posts — the
 * published posts, and the Studio plans whose comments are not all posted
 * yet (drafts, approved and running) — the newest POSTS of them together,
 * newest first. A comment hidden by moderation or deleted is no part of it,
 * and a plan being written for is left out of what it is held against.
 */
final class StudioSiteMemoryQuery
{
    /** How many of the latest posts the site remembers. */
    public const POSTS = 100;

    /**
     * The most comments read, newest first, of those posts: enough to find
     * the newest the model is told (StudioSiteMemory::COMMENTS_TOLD).
     */
    public const MOST_COMMENTS = 1000;

    public function recall(?int $exceptPlanId = null): StudioSiteMemory
    {
        $posts = Post::query()
            ->published()
            ->orderByDesc('id')
            ->limit(self::POSTS)
            ->get(['id', 'title', 'created_at']);

        $plans = StudioPlan::query()
            ->whereIn('status', [StudioPlanStatus::Draft, StudioPlanStatus::Approved, StudioPlanStatus::Running])
            ->when($exceptPlanId !== null, fn ($query) => $query->whereKeyNot($exceptPlanId))
            ->orderByDesc('id')
            ->limit(self::POSTS)
            ->get(['id', 'title', 'created_at']);

        // The newest of both, by when each was made.
        $latest = collect([
            ...$posts->map(fn (Post $post): array => ['kind' => 'post', 'id' => (int) $post->id, 'at' => $post->created_at?->getTimestamp() ?? 0, 'title' => (string) $post->title]),
            ...$plans->map(fn (StudioPlan $plan): array => ['kind' => 'plan', 'id' => (int) $plan->id, 'at' => $plan->created_at?->getTimestamp() ?? 0, 'title' => (string) $plan->title]),
        ])->sortByDesc(fn (array $entry): array => [$entry['at'], $entry['id']])->take(self::POSTS)->values();

        $postIds = $latest->where('kind', 'post')->pluck('id')->all();
        $planIds = $latest->where('kind', 'plan')->pluck('id')->all();

        $comments = collect([
            ...($postIds === [] ? [] : Comment::query()->whereIn('post_id', $postIds)->where('status', CommentStatus::Visible)->orderByDesc('id')->limit(self::MOST_COMMENTS)->get(['id', 'body', 'created_at'])
                ->map(fn (Comment $comment): array => [$comment->created_at?->getTimestamp() ?? 0, (string) $comment->body])->all()),
            ...($planIds === [] ? [] : StudioDiscussionNode::query()->whereIn('studio_plan_id', $planIds)->orderByDesc('id')->limit(self::MOST_COMMENTS)->get(['id', 'body', 'created_at'])
                ->map(fn (StudioDiscussionNode $node): array => [$node->created_at?->getTimestamp() ?? 0, (string) $node->body])->all()),
        ])->sortByDesc(fn (array $entry): int => $entry[0])->take(self::MOST_COMMENTS);

        return new StudioSiteMemory(
            titles: $latest->pluck('title')->filter(fn (string $title): bool => trim($title) !== '')->values()->all(),
            comments: $comments->pluck(1)->filter(fn (string $body): bool => trim($body) !== '')->values()->all(),
        );
    }
}
