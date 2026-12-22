<?php

namespace App\Support\Studio;

use App\Data\Studio\BuiltStudioDiscussionVotes;
use App\Data\Studio\StudioDiscussionVotesSettings;
use App\Data\Studio\StudioDiscussionVoteTargetSettings;
use App\Data\Studio\StudioVoteData;
use App\Data\Studio\StudioVotesData;
use App\Enums\CommentStatus;
use App\Enums\StudioActionType;
use App\Enums\StudioPlanPublicationMode;
use App\Models\Comment;
use App\Models\StudioDiscussionNode;
use App\Models\StudioPlan;
use App\Models\StudioPlanVote;
use App\Queries\Personas\PersonasQuery;
use App\Support\Studio\Concerns\DrawsPersonaVotes;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Makes the votes on a plan's prepared comments and replies from what the
 * Comment votes editor asks for (StudioDiscussionVotesSettings): every vote a
 * Persona is to cast on one of them, as StudioVoteData — the votes a plan
 * saves (SaveStudioVotesAction), never a recipe of them. It only reads:
 * nothing is written, and the votes on the post and its rating questions are
 * not its to make.
 *
 * Who votes: the Personas chosen by hand, or as many as asked for drawn from
 * the active ones in the tiers of the plan's language — those whose own
 * language it is, then those that write it besides, then the others, each
 * only once those before are all drawn — on each comment, every one of them but
 * the comment's own Persona, who votes on the others all the same. A new vote only for an active
 * Persona able to vote; one chosen earlier and restricted since keeps the vote
 * it has, and a deleted one keeps none.
 *
 * A boost votes the same way on the comments already under its post
 * (`posted`), a member's or a Persona's: each one the post still shows and
 * the plan did not write itself, its votes from its own moment — counted from
 * the start, no earlier than the start itself — never by its own writer, nor
 * by a Persona that voted on it on the site already, nor by one another
 * approved or running plan of the post is still to vote on it with
 * (StudioBoostCastVotes::scheduled()).
 *
 * What they cast: each votes on a comment once, up or down, so a comment's
 * votes need as many of its voters; one Persona votes on as many comments as
 * it is given. Too few voters for a comment, a comment the discussion no
 * longer has — or votes asked for on one the post no longer shows; asked for
 * none, it is passed over — a vote past thirty days or the dates a post may carry, or more
 * votes than a plan may prepare with the post's own: the whole request is
 * refused, keyed by the comment to change, and nothing is cut to fit.
 *
 * Which Persona casts which: drawn in an order fixed by the settings' seed,
 * one of its own for each comment, so the votes are shared among the voters
 * rather than cast by the same few on every comment — tier by tier in each.
 * While the saved votes are preferred, a Persona keeps its saved vote on a
 * comment as far as the counts allow, and its place among the comment's votes
 * in time; a vote that must change goes first to a Persona already voting on
 * that comment, so its row is changed rather than replaced — and keeps its
 * id. Built again from the settings the saved votes were drawn as, the votes
 * are the saved ones.
 *
 * When: a comment's votes come one after another from its own moment, the
 * first `firstSeconds` after it and the last `spreadSeconds` later, most of
 * them soon and fewer and fewer after, at gaps of their own (StudioVoteSpread,
 * drawn for that comment, spreadSalt()):
 *
 *     offset(i) = comment + first + StudioVoteSpread::moments(n, spread, salt)[i],  i = 0 … n − 1
 *
 * — seconds after the post, as every prepared vote is kept — but a vote whose
 * Persona has a moment of its own (`moments`) comes then, and never before
 * the comment. Votes of one moment keep the order drawn (`sort_order`).
 */
final class BuildStudioDiscussionVotesData
{
    use DrawsPersonaVotes;

    public function __construct(
        private readonly PersonasQuery $personas,
    ) {}

    /**
     * @throws ValidationException keyed by what to change: `voterCount`, `targets.{node}`, `timing.{node}` — `targets.p{comment}` and `timing.p{comment}` for a comment already under the post — `votes`
     */
    public function handle(StudioPlan $plan, StudioDiscussionVotesSettings $settings): BuiltStudioDiscussionVotes
    {
        $nodes = StudioDiscussionNode::query()
            ->where('studio_plan_id', $plan->getKey())
            ->get(['id', 'persona_user_id', 'offset_seconds'])
            ->keyBy('id');
        $saved = StudioPlanVote::query()
            ->where('studio_plan_id', $plan->getKey())
            ->where('type', StudioActionType::VoteComment)
            ->orderBy('id')
            ->get();
        $errors = [];
        $cohort = $this->personas->activeCohort($plan->language);

        [$voters, $keepers] = $this->voters($settings, $cohort, $saved->pluck('persona_user_id')->map(intval(...))->unique()->values()->all(), $errors);
        $anchors = [
            ...array_map(fn (StudioDiscussionVoteTargetSettings $target): array => [$target, self::nodeAnchor($nodes->get($target->nodeId))], array_values($settings->targets)),
            ...self::postedAnchors($plan, $settings->posted),
        ];
        // By the comment's moment, a comment of the plan's own before one already there, then by id.
        $order = fn (array $pair): array => [$pair[1]['offset'] ?? PHP_INT_MAX, $pair[0]->isPosted() ? 1 : 0, $pair[0]->nodeId, $pair[0]->commentId ?? 0];
        usort($anchors, fn (array $a, array $b): int => $order($a) <=> $order($b));
        $blocks = [];

        foreach ($anchors as [$target, $anchor]) {
            $key = $target->isPosted() ? 'p'.$target->commentId : (string) $target->nodeId;
            $field = "targets.{$key}";

            // A comment already under the post that it no longer shows asks for nothing while it is given no votes: the
            // editor lists every one the post showed when it was opened, and one hidden since is no reason to refuse the rest.
            if ($anchor === null && $target->isPosted() && $target->up === 0 && $target->down === 0) {
                continue;
            }

            if ($anchor === null) {
                $errors[$field] = $target->isPosted()
                    ? 'This comment is no longer shown under the post. Reload the plan.'
                    : 'This comment is no longer in the discussion. Reload the plan.';

                continue;
            }

            if ($target->up < 0 || $target->down < 0) {
                $errors[$field] = 'Set no fewer than no votes.';

                continue;
            }

            if ($target->total() === 0) {
                continue;
            }

            // Its own writer never votes on it, and votes on every other comment all the same; nor does a Persona that voted
            // on a comment already there on the site. Each comment draws its voters in an order of its own, so the votes are
            // shared among all the voters rather than the same few on every comment, and the cohort's tiers come first in it
            // as they do in the draw of the voters.
            $others = fn (array $ids): array => array_values(array_filter($ids, fn (int $id): bool => ! in_array($id, $anchor['leftOut'], true)));
            $savedOn = $saved->filter(fn (StudioPlanVote $vote): bool => self::keyOfVote($vote) === $key);
            [$assigned, $short] = self::assign(
                self::drawnCohortFirst($others($voters), $cohort, $settings->seed, 'voters:'.$anchor['purpose']),
                $others($keepers),
                $savedOn->mapWithKeys(fn (StudioPlanVote $vote): array => [$vote->persona_user_id => (string) $vote->vote_type?->value])->all(),
                ['up' => $target->up, 'down' => $target->down],
                ['up' => true, 'down' => true],
                $settings->keepSaved,
            );

            if ($short > 0) {
                $need = $target->total();
                $errors[$field] = 'Its '.$need.' '.($need === 1 ? 'vote needs' : 'votes need').' '.$need.' '.($need === 1 ? 'persona' : 'personas').' who can vote on it; '
                    .($need - $short).' can — '.$short.' short. Choose more personas, or ask for fewer.';
            }

            $moments = self::moments($anchor['offset'], $target, self::spreadSalt($plan, $key), self::timeOrder(
                array_keys($assigned),
                $savedOn->mapWithKeys(fn (StudioPlanVote $vote): array => [$vote->persona_user_id => $vote->offset_seconds])->all(),
                $settings->keepSaved,
                $settings->seed,
                'comment:'.$anchor['purpose'],
            ));
            $errors += self::timingErrors($plan, $key, $anchor['offset'], $target, $moments);
            $blocks[] = ['key' => $key, 'node' => $target->isPosted() ? null : $target->nodeId, 'comment' => $target->commentId, 'assigned' => $assigned, 'moments' => $moments];
        }

        $others = StudioPlanVote::query()->where('studio_plan_id', $plan->getKey())->where('type', '!=', StudioActionType::VoteComment)->count();
        $total = $others + array_sum(array_map(fn (StudioDiscussionVoteTargetSettings $target): int => max(0, $target->total()), [...array_values($settings->targets), ...array_values($settings->posted)]));

        if ($total > StudioVoteValidationRules::MOST_VOTES) {
            $errors['votes'] = 'A plan prepares at most '.number_format(StudioVoteValidationRules::MOST_VOTES).' votes; these and the post’s come to '.number_format($total).'. Ask for fewer.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return new BuiltStudioDiscussionVotes(
            votes: new StudioVotesData(self::votes($blocks, $saved)),
            voters: [...$voters, ...$keepers],
        );
    }

    /**
     * A whole number of votes shared among comments in proportion to their
     * priorities' weights (StudioDiscussionVoteTargetSettings::WEIGHTS), the
     * remainders to the largest fractions and, between equal ones, to the
     * comment first in the order given — the tree's, then the id. Nothing is
     * drawn.
     *
     * @param  array<int, string>  $priorities  each comment's priority, by node id, in the tree's order
     * @return array<int, int> each comment's share, by node id
     */
    public static function distribute(array $priorities, int $total): array
    {
        $weights = array_map(fn (string $priority): int => StudioDiscussionVoteTargetSettings::WEIGHTS[$priority] ?? StudioDiscussionVoteTargetSettings::WEIGHTS['normal'], $priorities);
        $sum = array_sum($weights);
        $shares = [];
        $rests = [];
        $place = 0;

        foreach ($weights as $node => $weight) {
            $exact = $sum > 0 ? max(0, $total) * $weight / $sum : 0;
            $shares[$node] = (int) floor($exact);
            $rests[] = [$exact - floor($exact), -$place++, $node];
        }

        rsort($rests);

        for ($left = max(0, $total) - array_sum($shares), $at = 0; $left > 0 && $rests !== []; $left--, $at++) {
            $shares[$rests[$at % count($rests)][2]]++;
        }

        return $shares;
    }

    /**
     * Who may take a new vote, in the order the seed draws them — active
     * Personas able to vote, the cohort's tiers first, those voting already first
     * while their votes are preferred — and who chosen by hand may only keep
     * the votes it has.
     *
     * @param  list<list<int>>  $cohort  the post language's tiers: whose own language it is, then who write it besides
     * @param  list<int>  $saved  the Personas with a saved vote on a comment
     * @param  array<string, string>  $errors
     * @return array{0: list<int>, 1: list<int>}
     */
    private function voters(StudioDiscussionVotesSettings $settings, array $cohort, array $saved, array &$errors): array
    {
        if ($settings->isManual()) {
            return self::chosenVoters($settings->voterIds, null, $settings->seed, $cohort);
        }

        $pool = $this->personas->activeIds();

        if ($settings->voterCount < 0 || $settings->voterCount > count($pool)) {
            $errors['voterCount'] = 'Choose from 0 to '.count($pool).' personas: that many can vote.';
        }

        return [self::randomVoters($pool, $cohort, $saved, $settings->voterCount, $settings->seed, $settings->keepSaved), []];
    }

    /**
     * When each of a comment's votes comes, in seconds after the post, in the
     * order they were drawn: at its Persona's own moment after the comment,
     * or else at its place in that order, spread from the first to the last.
     *
     * @param  int  $comment  the comment's own moment, in seconds after the post — or the start
     * @param  string  $salt  what the comment's votes are drawn by in the spread (spreadSalt())
     * @param  list<int>  $order
     * @return array<int, int> by Persona
     */
    private static function moments(int $comment, StudioDiscussionVoteTargetSettings $target, string $salt, array $order): array
    {
        $spread = StudioVoteSpread::moments(count($order), $target->spreadSeconds, $salt);
        $moments = [];

        foreach ($order as $place => $persona) {
            $moments[$persona] = $comment + ($target->moments[$persona] ?? $target->firstSeconds + $spread[$place]);
        }

        return $moments;
    }

    /**
     * What a comment's votes are drawn by in the spread (StudioVoteSpread):
     * the plan and the comment, as the editor keys it — its node, or
     * `p{comment}` — so each comment's votes come at gaps of their own, and
     * the editor reads them back as they were laid out.
     */
    public static function spreadSalt(StudioPlan $plan, int|string $key): string
    {
        return 'comment:'.$plan->getKey().':'.$key;
    }

    /**
     * Whether a comment's votes fit their moments: from the comment's own to
     * thirty days after the post, the last no later than the dates a post may
     * carry.
     *
     * @param  string  $key  the comment's, as the editor keys it: its node, or `p{comment}`
     * @param  int  $comment  the comment's own moment, in seconds after the post — or the start
     * @param  array<int, int>  $moments  when each vote comes, after the post
     * @return array<string, string>
     */
    private static function timingErrors(StudioPlan $plan, string $key, int $comment, StudioDiscussionVoteTargetSettings $target, array $moments): array
    {
        $last = $moments !== [] ? max($moments) : $comment;
        $field = "timing.{$key}";

        return match (true) {
            $target->firstSeconds < 0, $target->spreadSeconds < 0, $moments !== [] && min($moments) < $comment => [$field => 'No vote can come before the comment it is on.'],
            $last > StudioVoteValidationRules::LATEST_OFFSET_SECONDS => [$field => 'Its votes would end more than 30 days after the post. Start sooner, or spread them over less time.'],
            ! StudioDiscussionValidationRules::fitsPostDates($plan->publication_mode, $plan->publish_at, $last) => [$field => 'Its votes would end after 2038, past the latest date a post may carry. Start sooner, or spread them over less time.'],
            default => [],
        };
    }

    /**
     * Every vote made, in the order they are cast: by moment, then comment,
     * then the order drawn within it — each keeping the id of the saved vote
     * of the same Persona on the same comment.
     *
     * @param  list<array{key: string, node: int|null, comment: int|null, assigned: array<int, string>, moments: array<int, int>}>  $blocks
     * @param  Collection<int, StudioPlanVote>  $saved
     * @return list<StudioVoteData>
     */
    private static function votes(array $blocks, Collection $saved): array
    {
        $ids = $saved->mapWithKeys(fn (StudioPlanVote $vote): array => [$vote->persona_user_id.'|'.self::keyOfVote($vote) => (int) $vote->id])->all();
        $entries = [];

        foreach ($blocks as $index => $block) {
            foreach (array_keys($block['moments']) as $place => $persona) {
                $offset = $block['moments'][$persona];

                $entries[] = [$offset, $index, $place, [
                    'id' => $ids[$persona.'|'.$block['key']] ?? null,
                    'type' => StudioActionType::VoteComment->value,
                    'personaUserId' => $persona,
                    'voteType' => $block['assigned'][$persona],
                    'discussionNodeId' => $block['node'],
                    'offsetSeconds' => $offset,
                    'commentId' => $block['comment'],
                ]];
            }
        }

        usort($entries, fn (array $a, array $b): int => [$a[0], $a[1], $a[2]] <=> [$b[0], $b[1], $b[2]]);

        return array_map(fn (array $entry, int $sort): StudioVoteData => new StudioVoteData(...$entry[3], sortOrder: $sort), $entries, array_keys($entries));
    }

    /**
     * A comment of the plan's discussion as its votes are made: its moment,
     * who never votes on it — its own Persona — and what its draws are named
     * after; none once the discussion no longer has it.
     *
     * @return array{offset: int, leftOut: list<int>, purpose: string}|null
     */
    private static function nodeAnchor(?StudioDiscussionNode $node): ?array
    {
        return $node === null ? null : [
            'offset' => (int) $node->offset_seconds,
            'leftOut' => [(int) $node->persona_user_id],
            'purpose' => (string) $node->id,
        ];
    }

    /**
     * The comments already under a boost's post its votes are asked for, each
     * with what its votes are made from: its own moment after the start
     * (postedMoment()), who never votes on it — its writer, and every Persona
     * that voted on it on the site — and what its draws are named after; none
     * for a comment the post no longer shows, nor for one the plan wrote.
     *
     * @param  array<int, StudioDiscussionVoteTargetSettings>  $posted
     * @return list<array{0: StudioDiscussionVoteTargetSettings, 1: array{offset: int, leftOut: list<int>, purpose: string}|null}>
     */
    private static function postedAnchors(StudioPlan $plan, array $posted): array
    {
        if ($posted === []) {
            return [];
        }

        $ids = array_values(array_filter(array_map(fn (StudioDiscussionVoteTargetSettings $target): ?int => $target->commentId, $posted)));
        $comments = $plan->isBoost() && $plan->target_post_id !== null
            ? Comment::query()->whereKey($ids)->where('post_id', $plan->target_post_id)->where('status', CommentStatus::Visible)
                ->whereKeyNot(array_keys(StudioBoostThread::writtenBy($plan)))->get(['id', 'user_id', 'created_at'])->keyBy('id')
            : new Collection;
        $voted = StudioBoostCastVotes::commentVoters($plan, withScheduled: true);

        return array_map(function (StudioDiscussionVoteTargetSettings $target) use ($plan, $comments, $voted): array {
            $comment = $target->commentId !== null ? $comments->get($target->commentId) : null;

            return [$target, $comment === null ? null : [
                'offset' => self::postedMoment($plan, CarbonImmutable::instance($comment->created_at ?? now())),
                'leftOut' => array_values(array_unique([(int) $comment->user_id, ...$voted[(int) $comment->id] ?? []])),
                'purpose' => 'p'.$comment->id,
            ]];
        }, array_values($posted));
    }

    /**
     * The moment of a comment already under a boost's post, as its votes are
     * timed: in seconds after the start, never before the start itself — a
     * vote comes after both. A start of `now` is the approval, later than any
     * comment there is.
     */
    public static function postedMoment(StudioPlan $plan, CarbonInterface $createdAt): int
    {
        $start = $plan->publication_mode === StudioPlanPublicationMode::AtDate ? $plan->publish_at?->utc() : null;

        return $start === null ? 0 : max(0, (int) $start->diffInSeconds(CarbonImmutable::instance($createdAt)->utc(), false));
    }

    /** What a saved vote on a comment is on, as the editor keys it: its node, or `p{comment}`. */
    private static function keyOfVote(StudioPlanVote $vote): string
    {
        return $vote->comment_id !== null ? 'p'.$vote->comment_id : (string) $vote->discussion_node_id;
    }

    /**
     * Many votes spread over the comments already under a boost's post at
     * once, as a thread really gathers them: never evenly. They are placed
     * one at a time, each on a comment drawn in proportion to its weight —
     * one, and one more for every point its score stands at above nothing,
     * the votes the site counts on it now with those placed so far — so a
     * comment that already scores higher draws more, and every vote placed
     * up makes its comment likelier still (a Pólya urn). Which of them go up
     * is drawn too: `upPercent` of all of them, rounded, up, the rest down.
     * A comment takes no more than as many as can vote on it (`capacity`),
     * and the votes no comment can take any more are left out.
     *
     * The seed fixes the draw: the same settings spread the same counts.
     *
     * @param  array<int|string, int>  $scores  each comment's score on the site now, up less down, by its key
     * @param  array<int|string, int>  $capacity  how many can vote on each comment, by its key
     * @return array<int|string, array{up: int, down: int}> by the same key, every comment given
     */
    public static function spreadOverPosted(array $scores, array $capacity, int $votes, int $upPercent, int $seed): array
    {
        $random = new Randomizer(new Mt19937($seed));
        $votes = max(0, $votes);
        $up = (int) round($votes * max(0, min(100, $upPercent)) / 100);
        $ways = $random->shuffleArray([...array_fill(0, $up, 'up'), ...array_fill(0, $votes - $up, 'down')]);
        $spread = array_map(fn (): array => ['up' => 0, 'down' => 0], $scores);

        foreach ($ways as $way) {
            $weights = [];

            foreach ($scores as $key => $score) {
                if ($spread[$key]['up'] + $spread[$key]['down'] < ($capacity[$key] ?? 0)) {
                    $weights[$key] = 1 + max(0, $score + $spread[$key]['up'] - $spread[$key]['down']);
                }
            }

            if ($weights === []) {
                break;
            }

            $draw = $random->getInt(1, array_sum($weights));

            foreach ($weights as $key => $weight) {
                $draw -= $weight;

                if ($draw <= 0) {
                    $spread[$key][$way]++;

                    break;
                }
            }
        }

        return $spread;
    }
}
