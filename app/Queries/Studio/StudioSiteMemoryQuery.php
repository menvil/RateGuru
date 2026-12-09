<?php

namespace App\Queries\Studio;

use App\Enums\CommentStatus;
use App\Enums\StudioActionStatus;
use App\Enums\StudioActionType;
use App\Enums\StudioPlanStatus;
use App\Models\Comment;
use App\Models\Post;
use App\Models\StudioAction;
use App\Models\StudioDiscussionNode;
use App\Models\StudioPlan;
use App\Support\StudioAi\StudioRepetition;
use App\Support\StudioAi\StudioSiteMemory;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * What the site already says, for the generation not to say it again
 * (StudioSiteMemory): the titles and comments of its latest posts — the
 * published posts, and the Studio plans whose comments are not all posted
 * yet (drafts, approved and running) — the newest POSTS of them together,
 * newest first, each by when it was made. A comment is ranked by when its
 * text was last written: a published comment by when it was made, a plan's
 * comment by when it was last saved, since a plan's comment is written
 * again in place. A comment hidden by moderation or deleted is no part of
 * it — nor the plan's comment it was published from — and a plan being
 * written for is left out of what it is held against.
 */
final class StudioSiteMemoryQuery
{
    /** How many of the latest posts the site remembers. */
    public const POSTS = 100;

    /**
     * How many comments are read at a time, newest first, until enough say
     * more than one word for the model to be told the newest of them
     * (StudioSiteMemory::COMMENTS_TOLD), or none is left.
     */
    public const BATCH = 500;

    /**
     * @param  int|null  $exceptPostId  a boost's post: the comments already under it go to its request as the thread, their writers' names taken out, never a second time here
     */
    public function recall(?int $exceptPlanId = null, ?int $exceptPostId = null): StudioSiteMemory
    {
        $posts = Post::query()
            ->published()
            ->when($exceptPostId !== null, fn ($query) => $query->whereKeyNot($exceptPostId))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::POSTS)
            ->get(['id', 'title', 'created_at']);

        $plans = StudioPlan::query()
            ->whereIn('status', [StudioPlanStatus::Draft, StudioPlanStatus::Approved, StudioPlanStatus::Running])
            ->when($exceptPlanId !== null, fn ($query) => $query->whereKeyNot($exceptPlanId))
            ->orderByDesc('created_at')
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
            ...($postIds === [] ? [] : self::newest(
                Comment::query()->whereIn('post_id', $postIds)->where('status', CommentStatus::Visible),
                'created_at',
            )),
            ...($planIds === [] ? [] : self::newest(
                StudioDiscussionNode::query()->whereIn('studio_plan_id', $planIds)->whereKeyNot(self::published($planIds)),
                'updated_at',
            )),
        ])->sortByDesc(fn (array $entry): int => $entry[0]);

        return new StudioSiteMemory(
            titles: $latest->pluck('title')->filter(fn (string $title): bool => trim($title) !== '')->values()->all(),
            comments: $comments->pluck(1)->filter(fn (string $body): bool => trim($body) !== '')->values()->all(),
        );
    }

    /**
     * A source's comments, newest first by the time given, read BATCH at a
     * time until COMMENTS_TOLD different ones say more than one word, or
     * none is left.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return list<array{0: int, 1: string}> when each was written, and its text
     */
    private static function newest(Builder $query, string $time): array
    {
        $read = [];
        $told = [];

        for ($offset = 0; ; $offset += self::BATCH) {
            $batch = (clone $query)->orderByDesc($time)->orderByDesc('id')->offset($offset)->limit(self::BATCH)->get(['id', 'body', $time]);

            foreach ($batch as $row) {
                $at = $row->getAttribute($time);
                $body = (string) $row->getAttribute('body');
                $read[] = [$at instanceof DateTimeInterface ? $at->getTimestamp() : 0, $body];

                if (count(StudioRepetition::words($body)) >= StudioSiteMemory::LEAST_WORDS_TOLD) {
                    $told[trim($body)] = true;
                }
            }

            if (count($told) >= StudioSiteMemory::COMMENTS_TOLD || $batch->count() < self::BATCH) {
                return $read;
            }
        }
    }

    /**
     * The plans' comments already published: their text is the published
     * comment's now, remembered as that one is, or not at all once it is
     * hidden or deleted.
     *
     * @param  list<int>  $planIds
     * @return list<int>
     */
    private static function published(array $planIds): array
    {
        return StudioAction::query()
            ->whereIn('studio_plan_id', $planIds)
            ->whereIn('type', [StudioActionType::CreateComment, StudioActionType::CreateReply])
            ->where('status', StudioActionStatus::Done)
            ->get(['id', 'payload'])
            ->map(fn (StudioAction $action): mixed => $action->payload['discussion_node_id'] ?? null)
            ->filter(fn (mixed $id): bool => is_int($id))
            ->values()
            ->all();
    }
}
