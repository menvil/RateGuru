<?php

namespace App\Support\Studio;

use App\Enums\StudioActionStatus;
use App\Enums\StudioActionType;
use App\Enums\StudioPlanStatus;
use App\Enums\UserRole;
use App\Models\Comment;
use App\Models\CommentVote;
use App\Models\Post;
use App\Models\PostVote;
use App\Models\RatingVote;
use App\Models\StudioAction;
use App\Models\StudioPlan;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Builder;

/**
 * The votes the Personas already cast, on the site, on the post a boost
 * targets (docs/architecture/studio-plans.md, "Comments for a published
 * post"): who voted it up or down, who answered each of its rating
 * questions, and who voted on each comment under it — whatever plan, or
 * none, cast them. Only reads.
 *
 * A boost's post votes are a visit of Personas new to the post: each voter
 * comes once and casts all its votes then, so a Persona already there — a
 * vote on the post, or an answer to any of its questions — is left out of the
 * draw and of the choice by hand (BuildStudioPostVotesData,
 * StudioPlanPostVotesEditor). A vote that slips in all the same, saved before
 * the Persona voted on the site, is found before it may be cast, on the very
 * target it is on (`vote_already_cast`, StudioVoteValidationRules). A
 * publication's post is still to be written: nobody voted on it yet.
 *
 * A comment already under the post is a target of its own: a Persona that
 * voted on it — up or down — never votes on it again, and is left out of
 * the voters drawn for it (BuildStudioDiscussionVotesData). It may still
 * vote on the post and on every other comment.
 *
 * Two boosts of one post may be open at once. A vote another approved or
 * running plan of the post — a boost of it, or the publication that made it —
 * still has waiting, held, sent or running (scheduled()) is the same Persona
 * at the same target, as good as cast: such a Persona is left out of the
 * draws and the choice by hand on that target as a voter on the site is
 * (`withScheduled`), and a prepared vote of it that slips in all the same is
 * found before the plan may be approved (`vote_already_scheduled`,
 * StudioVoteValidationRules). A vote failed holds nothing, so another plan may
 * be approved with its Persona on its target; a Retry of it is refused while
 * one is still to cast that vote (scheduledElsewhere()).
 */
final class StudioBoostCastVotes
{
    /**
     * The Personas with a vote on the boost's post, those with an answer to
     * each of its questions, and those with a vote on each of its comments —
     * every comment, whatever became of it, by id — each list ascending; none
     * of any for a publication, or a boost whose post is purged.
     *
     * @return array{post: list<int>, ratings: array<int, list<int>>, comments: array<int, list<int>>}
     */
    public static function of(StudioPlan $plan): array
    {
        if (! $plan->isBoost() || $plan->target_post_id === null) {
            return ['post' => [], 'ratings' => [], 'comments' => []];
        }

        $personas = User::query()->select('id')->where('role', UserRole::Persona);
        $post = array_values(PostVote::query()->where('post_id', $plan->target_post_id)->whereIn('user_id', $personas)
            ->orderBy('user_id')->pluck('user_id')->map(fn (mixed $id): int => (int) $id)->all());
        $ratings = [];

        foreach (RatingVote::query()->where('post_id', $plan->target_post_id)->whereIn('user_id', $personas)
            ->orderBy('rating_group_id')->orderBy('user_id')->get(['rating_group_id', 'user_id']) as $answer) {
            $ratings[(int) $answer->rating_group_id][] = (int) $answer->user_id;
        }

        return ['post' => $post, 'ratings' => $ratings, 'comments' => self::onComments((int) $plan->target_post_id, $personas)];
    }

    /**
     * The Personas with a vote on each comment of the boost's post, by
     * comment, each list ascending.
     *
     * @return array<int, list<int>>
     */
    public static function commentVoters(StudioPlan $plan, bool $withScheduled = false): array
    {
        $voters = $plan->isBoost() && $plan->target_post_id !== null
            ? self::onComments((int) $plan->target_post_id, User::query()->select('id')->where('role', UserRole::Persona))
            : [];

        return $withScheduled ? self::merged($voters, self::scheduled($plan)['comments']) : $voters;
    }

    /**
     * The votes another approved or running plan of the boost's post — a
     * boost of it, or the publication that made it — still has waiting,
     * held, sent or running, by Persona, shaped as of() is: who votes on the
     * post, who answers each question, who votes on each comment under it —
     * one the plan wrote from its discussion counted once it is written. A
     * vote done is on the site, and of(); one failed or cancelled is no vote.
     * None for a publication, or a boost whose post is purged.
     *
     * @return array{post: list<int>, ratings: array<int, list<int>>, comments: array<int, list<int>>}
     */
    public static function scheduled(StudioPlan $plan): array
    {
        $scheduled = ['post' => [], 'ratings' => [], 'comments' => []];
        $post = $plan->isBoost() && $plan->target_post_id !== null ? Post::withTrashed()->find($plan->target_post_id, ['id', 'image_asset_id']) : null;

        foreach ($post !== null ? self::scheduledOn($post, (int) $plan->getKey()) : [] as $vote) {
            [$on, $id] = $vote['target'];

            if ($on === 'post') {
                $scheduled['post'][] = $vote['persona'];
            } else {
                $scheduled[$on][(int) $id][] = $vote['persona'];
            }
        }

        return [
            'post' => self::sorted($scheduled['post']),
            'ratings' => array_map(self::sorted(...), $scheduled['ratings']),
            'comments' => array_map(self::sorted(...), $scheduled['comments']),
        ];
    }

    /**
     * The other approved or running plan of the vote's post — a boost of it,
     * or the publication that made it — that still has the vote's Persona
     * vote on that same target, waiting, held, sent or running (scheduled()):
     * the post, the same rating question, or the same comment. A failed vote
     * holds nothing, so such a plan may have been approved after it failed;
     * a Retry asks this before the vote is pending again
     * (RetryStudioActionAction), rather than leave the two to compete. None
     * when no plan does, for an action that is no vote, or while what the
     * vote is on is not written yet — a publication's post, or the plan's
     * own comment it votes on.
     */
    public static function scheduledElsewhere(StudioAction $vote): ?int
    {
        $plan = $vote->type->isVote() ? StudioPlan::query()->find($vote->studio_plan_id, ['id', 'kind', 'target_post_id']) : null;
        $postId = match (true) {
            $plan === null => null,
            $plan->isBoost() => $plan->target_post_id,
            default => self::publishedBy($plan),
        };
        $post = $postId !== null ? Post::withTrashed()->find($postId, ['id', 'image_asset_id']) : null;
        $target = $plan !== null && $post !== null ? self::targetOf($vote, fn (int $planId): array => array_flip(StudioBoostThread::writtenBy($plan))) : null;

        if ($target === null) {
            return null;
        }

        foreach (self::scheduledOn($post, (int) $plan->getKey()) as $other) {
            if ($other['persona'] === (int) $vote->actor_user_id && $other['target'] === $target) {
                return $other['plan'];
            }
        }

        return null;
    }

    /**
     * Every vote another approved or running plan of the post — a boost of
     * it, or the publication that made it — still has waiting, held, sent or
     * running, in the order the actions were written: its plan, its Persona
     * and what it is on (targetOf()). A vote done is on the site, and of();
     * one failed or cancelled is no vote.
     *
     * @return list<array{plan: int, persona: int, target: array{0: 'post'|'ratings'|'comments', 1: int|null}}>
     */
    private static function scheduledOn(Post $post, int $exceptPlanId): array
    {
        $plans = StudioBoostThread::openPlansOf((int) $post->id, $post->image_asset_id !== null ? (int) $post->image_asset_id : null, [StudioPlanStatus::Approved, StudioPlanStatus::Running], $exceptPlanId);
        $actions = $plans === [] ? collect() : StudioAction::query()
            ->whereIn('studio_plan_id', $plans)
            ->whereIn('type', [StudioActionType::VotePost, StudioActionType::VoteRating, StudioActionType::VoteComment])
            ->whereIn('status', [StudioActionStatus::Pending, StudioActionStatus::Held, StudioActionStatus::Dispatched, StudioActionStatus::Running])
            ->orderBy('id')
            ->get(['id', 'studio_plan_id', 'type', 'actor_user_id', 'payload']);
        $written = [];
        $writtenOf = function (int $planId) use (&$written): array {
            return $written[$planId] ??= array_flip(StudioBoostThread::writtenBy(StudioPlan::query()->findOrFail($planId)));
        };
        $votes = [];

        foreach ($actions as $action) {
            $target = self::targetOf($action, $writtenOf);

            if ($target !== null) {
                $votes[] = ['plan' => (int) $action->studio_plan_id, 'persona' => (int) $action->actor_user_id, 'target' => $target];
            }
        }

        return $votes;
    }

    /**
     * What a vote action is on: the post, a rating question by its id, or a
     * comment by its id — the one its payload names, or, for a comment of its
     * plan's own discussion, the comment the plan wrote from it, once
     * written. None for an action that is no vote, a payload that names
     * nothing, or a comment not written yet.
     *
     * @param  Closure(int): array<int, int>  $writtenOf  the comments a plan wrote, by the comment of its discussion each was written from
     * @return array{0: 'post'|'ratings'|'comments', 1: int|null}|null
     */
    private static function targetOf(StudioAction $action, Closure $writtenOf): ?array
    {
        $payload = $action->payload;

        $comment = match (true) {
            $action->type !== StudioActionType::VoteComment => null,
            is_numeric($payload['comment_id'] ?? null) => (int) $payload['comment_id'],
            is_numeric($payload['discussion_node_id'] ?? null) => $writtenOf((int) $action->studio_plan_id)[(int) $payload['discussion_node_id']] ?? null,
            default => null,
        };

        return match (true) {
            $action->type === StudioActionType::VotePost => ['post', null],
            $action->type === StudioActionType::VoteRating && is_numeric($payload['rating_group_id'] ?? null) => ['ratings', (int) $payload['rating_group_id']],
            $comment !== null => ['comments', $comment],
            default => null,
        };
    }

    /** The post a publication's own CreatePost wrote, once it is done. */
    private static function publishedBy(StudioPlan $plan): ?int
    {
        $id = StudioAction::query()
            ->where('studio_plan_id', $plan->getKey())
            ->where('type', StudioActionType::CreatePost)
            ->where('status', StudioActionStatus::Done)
            ->where('result_type', (new Post)->getMorphClass())
            ->value('result_id');

        return $id !== null ? (int) $id : null;
    }

    /**
     * Two lists of Personas by target, each target's merged, ascending.
     *
     * @param  array<int, list<int>>  $a
     * @param  array<int, list<int>>  $b
     * @return array<int, list<int>>
     */
    public static function merged(array $a, array $b): array
    {
        foreach ($b as $key => $ids) {
            $a[$key] = self::sorted([...$a[$key] ?? [], ...$ids]);
        }

        return $a;
    }

    /**
     * @param  list<int>  $ids
     * @return list<int>
     */
    private static function sorted(array $ids): array
    {
        $ids = array_values(array_unique($ids));
        sort($ids);

        return $ids;
    }

    /**
     * @param  Builder<User>  $personas  the ids of the Personas, as a subquery
     * @return array<int, list<int>>
     */
    private static function onComments(int $postId, Builder $personas): array
    {
        $voters = [];

        foreach (CommentVote::query()->whereIn('comment_id', Comment::withTrashed()->select('id')->where('post_id', $postId))
            ->whereIn('user_id', $personas)->orderBy('comment_id')->orderBy('user_id')->get(['comment_id', 'user_id']) as $vote) {
            $voters[(int) $vote->comment_id][] = (int) $vote->user_id;
        }

        return $voters;
    }

    /**
     * Every Persona already at the boost's post — a vote on it, or an answer
     * to any of its questions — ascending: who a boost's post votes leave out.
     * With `withScheduled`, every one another approved or running plan of the
     * post is still to bring there too (scheduled()).
     *
     * @param  array{post: list<int>, ratings: array<int, list<int>>, comments?: array<int, list<int>>}|null  $cast  of(), when already read
     * @return list<int>
     */
    public static function voters(StudioPlan $plan, ?array $cast = null, bool $withScheduled = false): array
    {
        $cast ??= self::of($plan);
        $scheduled = $withScheduled ? self::scheduled($plan) : ['post' => [], 'ratings' => []];

        return self::sorted([
            ...$cast['post'], ...array_merge([], ...array_values($cast['ratings'])),
            ...$scheduled['post'], ...array_merge([], ...array_values($scheduled['ratings'])),
        ]);
    }
}
