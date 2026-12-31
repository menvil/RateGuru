<?php

namespace App\Queries\Rating;

use App\Contracts\Persistence\RawSqlPersistenceBoundary;
use App\Models\PostRatingTotal;
use App\Models\RatingOption;
use App\Models\RatingVote;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * How many answers each option of a question has on a post
 * (docs/rating/configurable-voting.md, "Stored totals"): as stored in
 * post_rating_totals, for the cards; and counted from the votes themselves,
 * for what the totals are written from and checked against.
 */
final class RatingVoteCountsQuery implements RawSqlPersistenceBoundary
{
    /** @var list<string> the columns counted() selects, in order: post_rating_totals' own */
    public const array COLUMNS = ['post_id', 'rating_group_id', 'rating_option_id', 'votes'];

    /**
     * The stored answers of these posts to these questions, in one read of post_rating_totals: rows of
     * `rating_option_id` and its count as `aggregate`, grouped by post and question. An option nobody chose has no row.
     *
     * @param  list<int>  $postIds
     * @param  list<int>  $groupIds
     * @return Collection<array-key, Collection<array-key, Collection<int, PostRatingTotal>>> by post id, then by question id
     */
    public function forPostsAndGroups(array $postIds, array $groupIds): Collection
    {
        if ($postIds === [] || $groupIds === []) {
            return collect();
        }

        $rows = PostRatingTotal::query()
            ->whereIn('post_id', $postIds)
            ->whereIn('rating_group_id', $groupIds)
            ->get(['post_id', 'rating_group_id', 'rating_option_id', 'votes as aggregate']);

        // By post, then each post's rows by question: what groupBy(['post_id', 'rating_group_id']) does, one level at
        // a time so each level keeps its type.
        return collect($rows->all())
            ->groupBy('post_id')
            ->map(fn (Collection $ofPost) => $ofPost->groupBy('rating_group_id'));
    }

    /**
     * A question's stored answers over every post, by option: what its admin page reads its results from.
     *
     * @return array<int, int> option id => answers
     */
    public function overEveryPost(int $groupId): array
    {
        // By the question's options, as the totals are indexed by option, not by question.
        return PostRatingTotal::query()
            ->whereIn('rating_option_id', RatingOption::query()->select('id')->where('rating_group_id', $groupId))
            ->selectRaw('rating_option_id, SUM(votes) as votes')
            ->groupBy('rating_option_id')
            ->pluck('votes', 'rating_option_id')
            ->mapWithKeys(fn (mixed $votes, mixed $option): array => [(int) $option => (int) $votes])
            ->all();
    }

    /**
     * The answers given to these options, from a question's totals over every post (overEveryPost): pass every
     * option of a set, archived ones too, since their votes still count.
     *
     * @param  array<int, int>  $totals  option id => answers
     * @param  iterable<RatingOption>  $options
     */
    public static function votesOf(array $totals, iterable $options): int
    {
        $ids = collect($options)->map(fn (RatingOption $option): int => (int) $option->getKey())->all();

        return array_sum(array_intersect_key($totals, array_flip($ids)));
    }

    /**
     * The answers of these posts counted from their votes, by question and option (COLUMNS): what
     * RefreshPostRatingTotalsAction inserts into post_rating_totals, and what they are checked against. Every
     * question's when none are named.
     *
     * @param  list<int>  $postIds
     * @param  list<int>|null  $groupIds
     * @return Builder<RatingVote>
     */
    public function counted(array $postIds, ?array $groupIds = null): Builder
    {
        return RatingVote::query()
            ->whereIn('post_id', $postIds)
            ->when($groupIds !== null, fn (Builder $votes) => $votes->whereIn('rating_group_id', $groupIds))
            ->select(['post_id', 'rating_group_id', 'rating_option_id'])
            ->selectRaw('COUNT(*) as votes')
            ->groupBy('post_id', 'rating_group_id', 'rating_option_id');
    }

    /**
     * The posts among these whose stored totals are not their votes counted: an option counted otherwise, an
     * option chosen with no row, or a row with no votes behind it. In ascending id.
     *
     * @param  list<int>  $postIds
     * @return list<int>
     */
    public function differingPosts(array $postIds): array
    {
        if ($postIds === []) {
            return [];
        }

        $counted = self::byOption($this->counted($postIds)->get());
        $stored = self::byOption(PostRatingTotal::query()->whereIn('post_id', $postIds)->get(self::COLUMNS));
        $differing = [];

        foreach (array_keys($counted + $stored) as $key) {
            if (($counted[$key] ?? null) !== ($stored[$key] ?? null)) {
                $differing[(int) explode(':', (string) $key)[0]] = true;
            }
        }

        $ids = array_keys($differing);
        sort($ids);

        return $ids;
    }

    /**
     * @param  iterable<RatingVote|PostRatingTotal>  $rows
     * @return array<string, int> "post id:question id:option id" => answers
     */
    private static function byOption(iterable $rows): array
    {
        $byOption = [];

        foreach ($rows as $row) {
            $byOption[$row->post_id.':'.$row->rating_group_id.':'.$row->rating_option_id] = (int) $row->getAttribute('votes');
        }

        return $byOption;
    }
}
