<?php

namespace App\Support\Studio;

use App\Enums\UserRole;
use App\Models\Comment;
use App\Models\CommentVote;
use App\Models\PostVote;
use App\Models\RatingVote;
use App\Models\StudioPlan;
use App\Models\User;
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
        $post = PostVote::query()->where('post_id', $plan->target_post_id)->whereIn('user_id', $personas)
            ->orderBy('user_id')->pluck('user_id')->map(fn (mixed $id): int => (int) $id)->all();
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
    public static function commentVoters(StudioPlan $plan): array
    {
        return $plan->isBoost() && $plan->target_post_id !== null
            ? self::onComments((int) $plan->target_post_id, User::query()->select('id')->where('role', UserRole::Persona))
            : [];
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
     *
     * @param  array{post: list<int>, ratings: array<int, list<int>>, comments?: array<int, list<int>>}|null  $cast  of(), when already read
     * @return list<int>
     */
    public static function voters(StudioPlan $plan, ?array $cast = null): array
    {
        $cast ??= self::of($plan);
        $ids = array_values(array_unique([...$cast['post'], ...array_merge([], ...array_values($cast['ratings']))]));
        sort($ids);

        return $ids;
    }
}
