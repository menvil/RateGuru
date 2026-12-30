<?php

namespace App\Queries\Votes;

use App\Enums\VoteType;
use App\Models\Post;
use App\Models\RatingGroup;
use App\Models\WaitingVote;
use App\Queries\Rating\RatingVoteCountsQuery;
use App\Support\Rating\RatingConfigurationManager;
use App\Support\Rating\RatingScaleLine;
use App\Support\Votes\TasteMatch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * The votes waiting for an account (docs/architecture/guest-votes.md), read
 * by their owner's key (WaitingVoter::$owner): for a page of cards at once,
 * for the bar that counts them, and for the dialog that lists them.
 */
final class WaitingVotesQuery
{
    public function __construct(
        private readonly RatingVoteCountsQuery $ratingCounts,
        private readonly RatingConfigurationManager $ratingConfiguration,
    ) {}

    /**
     * The owner's waiting votes on these posts.
     *
     * @param  list<int>  $postIds
     * @return array<int, string> post id => `up` or `down`
     */
    public function postVotes(string $owner, array $postIds): array
    {
        if ($postIds === []) {
            return [];
        }

        return WaitingVote::query()
            ->where('owner', $owner)
            ->whereIn('post_id', $postIds)
            ->where('target', WaitingVote::TARGET_POST)
            ->get(['post_id', 'vote_type'])
            ->mapWithKeys(fn (WaitingVote $vote): array => [(int) $vote->post_id => $vote->vote_type instanceof VoteType ? $vote->vote_type->value : (string) $vote->vote_type])
            ->all();
    }

    /**
     * The owner's waiting answers to these posts' questions.
     *
     * @param  list<int>  $postIds
     * @return array<string, int> "post id:question id" => option id
     */
    public function ratingAnswers(string $owner, array $postIds): array
    {
        if ($postIds === []) {
            return [];
        }

        return WaitingVote::query()
            ->where('owner', $owner)
            ->whereIn('post_id', $postIds)
            ->whereNotNull('rating_group_id')
            ->get(['post_id', 'rating_group_id', 'rating_option_id'])
            ->mapWithKeys(fn (WaitingVote $vote): array => [$vote->post_id.':'.$vote->rating_group_id => (int) $vote->rating_option_id])
            ->all();
    }

    /** The owner's waiting votes on posts still published: one on a post hidden or removed since is not shown. */
    public function count(string $owner): int
    {
        return $this->onPublished(WaitingVote::query()->where('owner', $owner))->count();
    }

    /**
     * The owner's waiting votes, the latest first, with their posts as the bar and the dialog show them.
     *
     * @return Collection<int, WaitingVote>
     */
    public function latest(string $owner, int $limit): Collection
    {
        return $this->onPublished(WaitingVote::query()->where('owner', $owner))
            ->with('post.imageAsset.variants')
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();
    }

    /**
     * How often the owner's waiting votes agree with most voters, by the counts as they are now: a vote on a post
     * gone is left out, and so is one nobody else has voted beside.
     */
    public function tasteMatch(string $owner): TasteMatch
    {
        $votes = $this->all($owner);

        if ($votes->isEmpty()) {
            return new TasteMatch(0, 0);
        }

        $posts = Post::query()->published()->whereKey($votes->pluck('post_id')->unique()->values()->all())
            ->get(['id', 'upvotes_count', 'downvotes_count'])
            ->keyBy('id');
        $answers = $votes->reject(fn (WaitingVote $vote): bool => $vote->isPostVote());
        $counts = $this->ratingCounts->forPostsAndGroups(
            $answers->pluck('post_id')->unique()->values()->all(),
            $answers->pluck('rating_group_id')->unique()->values()->all(),
        );
        // The questions in use as the page read them, their scales with them; one switched off since an answer
        // waited, read with its own.
        $groups = $this->ratingConfiguration->activeGroups()->keyBy('id');
        $off = $answers->pluck('rating_group_id')->unique()->reject(fn (mixed $id): bool => $groups->has((int) $id))->values()->all();

        if ($off !== []) {
            $groups = $groups->union(RatingGroup::query()->whereKey($off)->with(['options', 'scales.options'])->get()->keyBy('id'));
        }

        $lines = [];
        $entries = [];

        foreach ($votes as $vote) {
            $post = $posts->get($vote->post_id);

            if (! $post instanceof Post) {
                continue;
            }

            if ($vote->isPostVote()) {
                $entries[] = [
                    'chosen' => $vote->vote_type instanceof VoteType ? $vote->vote_type->value : (string) $vote->vote_type,
                    'counts' => [VoteType::Up->value => (int) $post->upvotes_count, VoteType::Down->value => (int) $post->downvotes_count],
                ];

                continue;
            }

            $chosen = (int) $vote->rating_option_id;
            $answers = collect($counts[$vote->post_id][$vote->rating_group_id] ?? [])
                ->mapWithKeys(fn ($row): array => [(int) $row->rating_option_id => (int) $row->aggregate])
                ->all();
            $group = $groups->get($vote->rating_group_id);

            // Where the question has regional scales, the answers are read in the scale of the one chosen, those
            // cast in another shared by how they overlap (docs/rating/configurable-voting.md, "Regional scales").
            if ($group instanceof RatingGroup && $group->scales->isNotEmpty()) {
                $line = $lines[$group->id] ??= RatingScaleLine::forGroup($group);
                $view = RatingScaleLine::viewOf($group, $chosen);
                // An answer no longer among the buttons reads as the one it overlaps most; one with no place on the
                // line is compared as it was counted.
                $reads = $line->mainReading($chosen, $view);

                if ($reads !== null) {
                    $answers = array_map(fn (array $result): float => $result['exact'], $line->results($answers, $view));
                    $chosen = $reads;
                }
            }

            $entries[] = ['chosen' => $chosen, 'counts' => $answers];
        }

        return TasteMatch::of($entries);
    }

    /**
     * @param  Builder<WaitingVote>  $query
     * @return Builder<WaitingVote>
     */
    private function onPublished(Builder $query): Builder
    {
        return $query->whereIn('post_id', Post::query()->published()->select('id'));
    }

    /**
     * Every vote waiting for the owner, the oldest first: what counts once the account may vote.
     *
     * @return Collection<int, WaitingVote>
     */
    public function all(string $owner): Collection
    {
        return WaitingVote::query()
            ->where('owner', $owner)
            ->orderBy('id')
            ->get();
    }
}
