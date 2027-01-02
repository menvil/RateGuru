<?php

namespace App\Actions\Studio;

use App\Data\Studio\SavedStudioDiscussion;
use App\Data\Studio\StudioDiscussionData;
use App\Data\Studio\StudioDiscussionNodeData;
use App\Enums\StudioPlanPublicationMode;
use App\Exceptions\Studio\CannotManageStudioPlanException;
use App\Models\Post;
use App\Models\StudioPlan;
use App\Models\User;
use App\Support\Studio\StudioBoostThread;
use App\Support\Studio\StudioDiscussionValidationRules;
use App\Support\Studio\StudioThreadTimeline;
use App\Support\StudioAi\StudioRandom;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * Re-time, on a boost's Discussion step (docs/architecture/studio-plans.md,
 * "Comments for a published post"): every comment of the plan placed again
 * from its start, around the comments already under its post — which never
 * move — each reply after what it answers (StudioThreadTimeline), and saved
 * through SaveStudioDiscussionTreeAction, its checks, locks and version and
 * all, the votes on a comment moving with it. Nothing else of a comment
 * changes: its Persona, text and what it answers stay.
 *
 * Nothing is moved before what it answers to fit: a thread that would run
 * past the latest moment the plan leaves is refused whole, and so is a reply
 * to a comment the post no longer shows — written nowhere.
 */
final class RetimeStudioBoostDiscussionAction
{
    public function __construct(
        private readonly SaveStudioDiscussionTreeAction $save,
    ) {}

    /**
     * @param  int  $expectedLockVersion  the plan's lock_version as the editor was drawn from it
     *
     * @throws CannotManageStudioPlanException when the administrator may not, or the plan is gone, past its Draft or changed meanwhile
     * @throws ValidationException keyed as the editor's fields — `nodes` for a thread that does not fit
     */
    public function handle(User $admin, StudioPlan $plan, int $expectedLockVersion, ?StudioRandom $random = null): SavedStudioDiscussion
    {
        if (! $admin->can('manage-studio-plans')) {
            throw CannotManageStudioPlanException::becauseUserIsNotAllowed();
        }

        $current = StudioPlan::query()->whereKey($plan->getKey())->first() ?? throw CannotManageStudioPlanException::becausePlanIsGone();
        $post = $current->isBoost() && $current->target_post_id !== null ? Post::query()->find($current->target_post_id) : null;

        if ($post === null || ! $post->canReceiveComments()) {
            throw ValidationException::withMessages(['nodes' => 'Only comments for a post still published are re-timed around the comments already under it.']);
        }

        $thread = StudioBoostThread::forPlan($post, $current);
        $nodes = StudioDiscussionData::of($current)->nodes;
        $slots = [];

        // The comments on the post first, by their moment, then the replies: each after what it answers.
        foreach ([false, true] as $replies) {
            foreach (self::byMoment($nodes) as $index => $node) {
                if ($node->isReply() !== $replies) {
                    continue;
                }

                $answers = match (true) {
                    $node->parentId !== null => 'n'.$node->parentId,
                    $node->replyToCommentId !== null => $thread->comment($node->replyToCommentId)['alias']
                        ?? throw ValidationException::withMessages(["nodes.{$index}.replyToCommentId" => 'A reply answers a comment the post no longer shows. Reply to another one, or delete the reply.']),
                    default => null,
                };

                $slots[] = ['key' => 'n'.$node->id, 'parent' => $answers, 'persona' => (int) $node->personaUserId];
            }
        }

        $offsets = StudioThreadTimeline::place(
            $current->publication_mode === StudioPlanPublicationMode::AtDate && $current->publish_at !== null ? $current->publish_at->utc() : CarbonImmutable::now('UTC'),
            $thread->anchors(),
            $slots,
            $random ?? new StudioRandom,
            max(0, (int) config('content_studio.boost.spread_seconds', 21600)),
            StudioDiscussionValidationRules::latestOffsetFor($current->publication_mode, $current->publish_at),
        );

        if (count($offsets) < count($slots)) {
            throw ValidationException::withMessages(['nodes' => 'Re-timed from the start, some comments would come past the latest moment the plan leaves. Choose an earlier start, or remove some comments.']);
        }

        $timed = array_map(fn (StudioDiscussionNodeData $node): StudioDiscussionNodeData => $node->at($offsets['n'.$node->id]), $nodes);

        return $this->save->handle($admin, $current, new StudioDiscussionData(self::placed($timed)), $expectedLockVersion);
    }

    /**
     * The comments by their moment, then their place, then id — keyed by
     * where each is in the discussion.
     *
     * @param  list<StudioDiscussionNodeData>  $nodes
     * @return array<int, StudioDiscussionNodeData>
     */
    private static function byMoment(array $nodes): array
    {
        uasort($nodes, fn (StudioDiscussionNodeData $a, StudioDiscussionNodeData $b): int => [$a->offsetSeconds, $a->sortOrder, $a->id] <=> [$b->offsetSeconds, $b->sortOrder, $b->id]);

        return $nodes;
    }

    /**
     * Each comment given its place among its siblings by its new moment, as
     * the editor places them.
     *
     * @param  list<StudioDiscussionNodeData>  $nodes
     * @return list<StudioDiscussionNodeData>
     */
    private static function placed(array $nodes): array
    {
        $places = [];
        $next = [];

        foreach (self::byMoment($nodes) as $index => $node) {
            $group = $node->parentId !== null ? 'n'.$node->parentId : ($node->replyToCommentId !== null ? 'c'.$node->replyToCommentId : 'post');
            $places[$index] = $next[$group] ?? 0;
            $next[$group] = $places[$index] + 1;
        }

        return array_map(fn (int $index, StudioDiscussionNodeData $node): StudioDiscussionNodeData => new StudioDiscussionNodeData(
            id: $node->id,
            parentId: $node->parentId,
            personaUserId: $node->personaUserId,
            body: $node->body,
            sortOrder: min(StudioDiscussionValidationRules::LATEST_SORT_ORDER, $places[$index]),
            offsetSeconds: $node->offsetSeconds,
            replyToCommentId: $node->replyToCommentId,
        ), array_keys($nodes), $nodes);
    }
}
