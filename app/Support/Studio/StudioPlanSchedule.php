<?php

namespace App\Support\Studio;

use App\Data\Studio\PlannedStudioAction;
use App\Enums\StudioActionType;
use App\Enums\StudioPlanPublicationMode;
use App\Models\StudioDiscussionNode;
use App\Models\StudioPlan;
use App\Models\StudioPlanVote;
use Carbon\CarbonImmutable;

/**
 * Every action a plan's approval writes, worked out from what the plan holds
 * now (docs/architecture/studio-plans.md, "The action it writes") — the one
 * source of that set: ApproveStudioPlanAction writes exactly these, and the
 * Publication step's Action plan shows exactly these before anything is
 * written. It only reads.
 *
 * In the order they are written: the CreatePost; a CreateComment under it for
 * each comment of the discussion, then a CreateReply under its comment for
 * each reply — each by its own Persona, its text and its comment's id kept in
 * its payload — and one action for each prepared vote, by its Persona: a
 * VotePost or a VoteRating under the CreatePost, a VoteComment under the
 * action of the comment it is on, found by the comment's id. Comments and
 * votes are each written by time, then place, then id, so those due at once
 * are sent in the order they come.
 *
 * The moment of approval decides when each may run. Published at once, the
 * post happens then and may run from then. On a date, the post happens on
 * that date; a past date may run at once, a future one only from that date.
 * Each comment and each vote happens its `offset_seconds` after the post, and
 * may run from then, or from the approval when that is later — and never
 * before the action it depends on is done, which the dispatcher asks besides.
 *
 * A boost writes no post: its comments and votes are on the post it
 * targets, so a comment on that post depends on nothing, nor does a vote on
 * it or an answer to one of its questions; a reply to one of its own
 * comments on that comment's action, and a reply to a comment already on
 * the post on nothing either — that comment, named in its payload
 * (`reply_to_comment_id`), is asked for when it runs. So is a vote on a
 * comment already under the post: it depends on no action, the comment named
 * in its payload (`comment_id`). Its date is the start its comments and votes
 * are timed from, read as a post's date is.
 */
final class StudioPlanSchedule
{
    /**
     * @return list<PlannedStudioAction> a publication's post first; a boost's comments, none when it has none
     */
    public function of(StudioPlan $plan, CarbonImmutable $approvedAt): array
    {
        [$occursAt, $runAfter] = self::moments($plan, $approvedAt);

        if ($plan->isBoost()) {
            return [
                ...self::discussionActions($plan, $occursAt, $approvedAt),
                ...self::voteActions($plan, $occursAt, $approvedAt),
            ];
        }

        $post = new PlannedStudioAction('post', null, StudioActionType::CreatePost, $plan->author_user_id, [], $occursAt, $runAfter);

        return [
            $post,
            ...self::discussionActions($plan, $occursAt, $approvedAt),
            ...self::voteActions($plan, $occursAt, $approvedAt),
        ];
    }

    /**
     * When the post happens, and when it may run.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public static function moments(StudioPlan $plan, CarbonImmutable $approvedAt): array
    {
        if ($plan->publication_mode !== StudioPlanPublicationMode::AtDate || $plan->publish_at === null) {
            return [$approvedAt, $approvedAt];
        }

        $occursAt = $plan->publish_at->utc()->startOfSecond();

        return [$occursAt, self::runAfter($occursAt, $approvedAt)];
    }

    /**
     * The comments of the discussion, then the replies — each reply under its
     * comment, taken from the discussion's own tree, never from its text or
     * its order.
     *
     * @return list<PlannedStudioAction>
     */
    private static function discussionActions(StudioPlan $plan, CarbonImmutable $postOccursAt, CarbonImmutable $approvedAt): array
    {
        $nodes = StudioDiscussionNode::query()
            ->where('studio_plan_id', $plan->id)
            ->orderBy('offset_seconds')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
        $planned = [];

        foreach ([false, true] as $replies) {
            foreach ($nodes as $node) {
                if ($node->isRoot() === $replies) {
                    continue;
                }

                $occursAt = $postOccursAt->addSeconds($node->offset_seconds);
                $planned[] = new PlannedStudioAction(
                    'node:'.$node->id,
                    match (true) {
                        // A comment already on the post: asked for when the reply runs.
                        $node->reply_to_comment_id !== null => null,
                        $node->parent_id !== null => 'node:'.$node->parent_id,
                        // A boost's comment on the post it targets, which no action of it writes.
                        $plan->isBoost() => null,
                        default => 'post',
                    },
                    $replies ? StudioActionType::CreateReply : StudioActionType::CreateComment,
                    $node->persona_user_id,
                    [
                        'discussion_node_id' => $node->id,
                        'body' => trim($node->body),
                        ...($node->reply_to_comment_id !== null ? ['reply_to_comment_id' => $node->reply_to_comment_id] : []),
                    ],
                    $occursAt,
                    self::runAfter($occursAt, $approvedAt),
                );
            }
        }

        return $planned;
    }

    /**
     * A vote's payload keeps only what was approved — its way or its option,
     * its question, its comment's id and the prepared vote's own id — never a
     * post or a user a run would act on, and a comment only when it is one
     * already under a boost's post, which no action of the plan writes.
     *
     * @return list<PlannedStudioAction>
     */
    private static function voteActions(StudioPlan $plan, CarbonImmutable $postOccursAt, CarbonImmutable $approvedAt): array
    {
        $votes = StudioPlanVote::query()
            ->where('studio_plan_id', $plan->id)
            ->orderBy('offset_seconds')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
        $planned = [];
        // A boost's votes on the post and for its questions are on the post it targets, which no action of it writes.
        $post = $plan->isBoost() ? null : 'post';

        foreach ($votes as $vote) {
            [$parentKey, $payload] = match (true) {
                $vote->type === StudioActionType::VotePost => [$post, ['vote_type' => $vote->vote_type?->value, 'studio_plan_vote_id' => $vote->id]],
                // A comment already under a boost's post: asked for when the vote runs.
                $vote->type === StudioActionType::VoteComment && $vote->comment_id !== null => [null, [
                    'vote_type' => $vote->vote_type?->value,
                    'comment_id' => $vote->comment_id,
                    'studio_plan_vote_id' => $vote->id,
                ]],
                $vote->type === StudioActionType::VoteComment => ['node:'.(int) $vote->discussion_node_id, [
                    'vote_type' => $vote->vote_type?->value,
                    'discussion_node_id' => $vote->discussion_node_id,
                    'studio_plan_vote_id' => $vote->id,
                ]],
                $vote->type === StudioActionType::VoteRating => [$post, [
                    'rating_group_id' => $vote->rating_group_id,
                    'rating_option_id' => $vote->rating_option_id,
                    'studio_plan_vote_id' => $vote->id,
                ]],
                // Not a vote: a row no save writes, which the preflight refuses.
                default => [null, []],
            };

            $occursAt = $postOccursAt->addSeconds($vote->offset_seconds);
            $planned[] = new PlannedStudioAction('vote:'.$vote->id, $parentKey, $vote->type, $vote->persona_user_id, $payload, $occursAt, self::runAfter($occursAt, $approvedAt));
        }

        return $planned;
    }

    /** A moment past may run from the approval; one still to come waits for itself. */
    private static function runAfter(CarbonImmutable $occursAt, CarbonImmutable $approvedAt): CarbonImmutable
    {
        return $occursAt->greaterThan($approvedAt) ? $occursAt : $approvedAt;
    }
}
