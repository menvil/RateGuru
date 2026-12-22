<?php

namespace App\Support\Studio;

use App\Enums\UserRole;
use App\Models\PostVote;
use App\Models\RatingVote;
use App\Models\StudioPlan;
use App\Models\User;

/**
 * The votes the Personas already cast, on the site, on the post a boost
 * targets (docs/architecture/studio-plans.md, "Comments for a published
 * post"): who voted it up or down, and who answered each of its rating
 * questions — whatever plan, or none, cast them. Only reads.
 *
 * A boost's post votes are a visit of Personas new to the post: each voter
 * comes once and casts all its votes then, so a Persona already there — a
 * vote on the post, or an answer to any of its questions — is left out of the
 * draw and of the choice by hand (BuildStudioPostVotesData,
 * StudioPlanPostVotesEditor). A vote that slips in all the same, saved before
 * the Persona voted on the site, is found before it may be cast, on the very
 * target it is on (`vote_already_cast`, StudioVoteValidationRules). A
 * publication's post is still to be written: nobody voted on it yet.
 */
final class StudioBoostCastVotes
{
    /**
     * The Personas with a vote on the boost's post, and those with an answer
     * to each of its questions, each list ascending; none of either for a
     * publication, or a boost whose post is purged.
     *
     * @return array{post: list<int>, ratings: array<int, list<int>>}
     */
    public static function of(StudioPlan $plan): array
    {
        if (! $plan->isBoost() || $plan->target_post_id === null) {
            return ['post' => [], 'ratings' => []];
        }

        $personas = User::query()->select('id')->where('role', UserRole::Persona);
        $post = PostVote::query()->where('post_id', $plan->target_post_id)->whereIn('user_id', $personas)
            ->orderBy('user_id')->pluck('user_id')->map(fn (mixed $id): int => (int) $id)->all();
        $ratings = [];

        foreach (RatingVote::query()->where('post_id', $plan->target_post_id)->whereIn('user_id', $personas)
            ->orderBy('rating_group_id')->orderBy('user_id')->get(['rating_group_id', 'user_id']) as $answer) {
            $ratings[(int) $answer->rating_group_id][] = (int) $answer->user_id;
        }

        return ['post' => $post, 'ratings' => $ratings];
    }

    /**
     * Every Persona already at the boost's post — a vote on it, or an answer
     * to any of its questions — ascending: who a boost's post votes leave out.
     *
     * @param  array{post: list<int>, ratings: array<int, list<int>>}|null  $cast  of(), when already read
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
