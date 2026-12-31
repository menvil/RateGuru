<?php

namespace App\Queries\Feed;

use App\Contracts\Persistence\RawSqlPersistenceBoundary;
use App\Contracts\Persistence\StablePaginationBoundary;
use App\Enums\FeedContentMode;
use App\Models\Category;
use App\Models\Follow;
use App\Models\Post;
use App\Models\RatingOption;
use App\Support\Database\LikePattern;
use App\Support\Rating\RatingConfigurationManager;
use App\Support\Rating\RatingScaleLine;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;

final class FeedQuery implements RawSqlPersistenceBoundary, StablePaginationBoundary
{
    /** A hit has gathered at least this much: 1 + three net votes up. */
    public const HIT_LEAST_GATHERED = 4.0;

    /** What a post has gathered, as a hit is measured by it: 1 + its net votes up + half its comments. */
    public static function gathered(Post $post): float
    {
        return 1 + max(0, (int) $post->upvotes_count - (int) $post->downvotes_count) + 0.5 * (int) $post->comments_count;
    }

    /** @return Builder<Post> */
    public function base(): Builder
    {
        return Post::query();
    }

    /**
     * @param  array<mixed>|string|null  $category  category slugs as the address gave them; anything not a slug is ignored
     * @param  array<mixed>  $ratingFilters  question keys to option keys, as the address gave them; anything else is ignored
     * @return Builder<Post>
     */
    public function query(
        ?string $search = null,
        ?string $tag = null,
        string $sort = 'newest',
        array|string|null $category = null,
        array $ratingFilters = [],
        ?int $followedByUserId = null,
        ?FeedLanguageOrder $languages = null,
        FeedContentMode $contentMode = FeedContentMode::All,
        ?int $ownPostsOf = null,
    ): Builder {
        $query = $this->base()
            ->published()
            ->with(['user.avatarAsset.variants', 'imageAsset.variants', 'tags', 'category'])
            ->withAuthorLevels();

        $contentMode->constrain($query, $ownPostsOf);

        if ($followedByUserId !== null) {
            $query->whereIn(
                'user_id',
                Follow::query()
                    ->where('follower_id', $followedByUserId)
                    ->select('author_id'),
            );
        }

        if ($tag !== null && $tag !== '') {
            $query->whereHas('tags', function (Builder $tagQuery) use ($tag) {
                $tagQuery->where('slug', $tag);
            });
        }

        $categorySlugs = $this->optionKeys($category);

        if ($categorySlugs !== []) {
            $query->whereIn(
                'category_id',
                Category::query()
                    ->active()
                    ->whereIn('slug', $categorySlugs)
                    ->select('id'),
            );
        }

        foreach ($this->normalizeRatingFilters($ratingFilters) as $groupKey => $optionKeys) {
            $readingAs = $this->answersReadingAs($groupKey, $optionKeys);

            $query->whereHas('authorAnswers', function (Builder $answerQuery) use ($groupKey, $optionKeys, $readingAs) {
                $answerQuery->whereHas('group', fn (Builder $groupQuery) => $groupQuery->where('key', $groupKey));
                $readingAs === null
                    ? $answerQuery->whereHas('option', fn (Builder $optionQuery) => $optionQuery->whereIn('key', $optionKeys))
                    : $answerQuery->whereIn('rating_option_id', $readingAs);
            });
        }

        if ($search !== null && trim($search) !== '') {
            $term = trim($search);
            $pattern = LikePattern::containing($term);

            $query->where(function (Builder $searchQuery) use ($pattern) {
                $searchQuery
                    ->whereRaw("LOWER(title) LIKE LOWER(?) ESCAPE '!'", [$pattern])
                    ->orWhereRaw("LOWER(description) LIKE LOWER(?) ESCAPE '!'", [$pattern]);
            });
        }

        if ($languages !== null) {
            $since = ($languages->since ?? CarbonImmutable::createFromTimestampUTC(0))->utc()->format('Y-m-d H:i:s');

            // One literal with bound values: the viewer's language and own posts while fresh (and, in Hot, above the
            // floor), then fresh English, then the rest — each group then in the sort's own order below. Top passes
            // no window, its groups covering all time; no floor lifts every post.
            $query->orderByRaw(
                'CASE WHEN (posts.language = ? OR posts.user_id = ?) AND posts.published_at >= ? AND posts.hot_score >= ? THEN 0 WHEN posts.language = ? AND posts.published_at >= ? THEN 1 ELSE 2 END',
                [
                    $languages->viewerLanguage,
                    $languages->viewerId ?? 0,
                    $since,
                    $languages->hotFloor ?? -1.0,
                    FeedLanguageOrder::SECOND_LANGUAGE,
                    $since,
                ],
            );
        }

        return match ($sort) {
            'newest' => $query->orderByDesc('published_at')->orderByDesc('created_at')->orderByDesc('id'),
            'top' => $query->orderByRaw('(upvotes_count - downvotes_count) DESC')->orderByDesc('published_at')->orderByDesc('id'),
            'hot' => $query->orderByDesc('hot_score')->orderByDesc('published_at')->orderByDesc('id'),
            default => $query->orderByDesc('published_at')->orderByDesc('created_at')->orderByDesc('id'),
        };
    }

    /**
     * @param  array<mixed>|string|null  $category  category slugs as the address gave them; anything not a slug is ignored
     * @param  array<mixed>  $ratingFilters  question keys to option keys, as the address gave them; anything else is ignored
     * @return Collection<int, Post>
     */
    public function get(
        ?string $search = null,
        ?string $tag = null,
        string $sort = 'newest',
        array|string|null $category = null,
        array $ratingFilters = [],
    ): Collection {
        return $this->query(
            search: $search,
            tag: $tag,
            sort: $sort,
            category: $category,
            ratingFilters: $ratingFilters,
        )->get();
    }

    /**
     * @param  array<mixed>|string|null  $category  category slugs as the address gave them; anything not a slug is ignored
     * @param  array<mixed>  $ratingFilters  question keys to option keys, as the address gave them; anything else is ignored
     * @return LengthAwarePaginator<int, Post>
     */
    public function paginate(
        ?string $search = null,
        ?string $tag = null,
        string $sort = 'newest',
        ?int $perPage = null,
        array|string|null $category = null,
        array $ratingFilters = [],
        ?int $followedByUserId = null,
        ?FeedLanguageOrder $languages = null,
        FeedContentMode $contentMode = FeedContentMode::All,
        ?int $ownPostsOf = null,
    ): LengthAwarePaginator {
        return $this->query(
            search: $search,
            tag: $tag,
            sort: $sort,
            category: $category,
            ratingFilters: $ratingFilters,
            followedByUserId: $followedByUserId,
            languages: $languages,
            contentMode: $contentMode,
            ownPostsOf: $ownPostsOf,
        )
            ->paginate($this->normalizePerPage($perPage));
    }

    /**
     * A feed page with a strong post in another language at every so many places (docs/architecture/language-ranking.md):
     * the hits go to places every, 2 × every… in the order given, the rest of the feed — without them — around them.
     *
     * The page is put together by place, not paged by the database: how far into the feed a page starts depends on
     * how many hits came before it. A hit that would sit past the end of a short feed is not placed and stays in
     * the feed where its own order puts it, so no post is shown twice or left out. The places are those of the list
     * the feed was opened with: a hit hidden since leaves its place empty rather than letting the others move up,
     * so the pages after it still start where the ones before them ended. The total counts both.
     *
     * @param  list<int>  $hitIds  best first (hitCandidates), fixed for as long as the feed is looked through
     * @return LengthAwarePaginator<int, Post>
     */
    public function paginateWithHits(string $sort, FeedLanguageOrder $languages, array $hitIds, int $every, ?int $perPage = null, FeedContentMode $contentMode = FeedContentMode::All, ?int $ownPostsOf = null): LengthAwarePaginator
    {
        $perPage = $this->normalizePerPage($perPage);
        $page = max(1, Paginator::resolveCurrentPage('page'));
        $every = max(2, $every);

        $withoutHits = $this->query(sort: $sort, languages: $languages, contentMode: $contentMode, ownPostsOf: $ownPostsOf)->whereNotIn('posts.id', $hitIds)->reorder()->count();
        // Hit k sits at place k × every, after k × every − k posts of the feed: only as many as the feed can carry.
        $placed = array_slice($hitIds, 0, min(count($hitIds), intdiv($withoutHits, $every - 1)));
        $total = $withoutHits + count($hitIds);

        $start = ($page - 1) * $perPage;
        $before = min(count($placed), intdiv($start, $every));
        $slots = [];

        for ($k = $before + 1; $k <= count($placed) && $k * $every <= $start + $perPage; $k++) {
            $slots[$k * $every - 1] = $placed[$k - 1];
        }

        $feed = $this->query(sort: $sort, languages: $languages, contentMode: $contentMode, ownPostsOf: $ownPostsOf)
            ->whereNotIn('posts.id', $placed)
            ->offset($start - $before)
            ->limit($perPage - count($slots))
            ->get();
        $hits = $this->query(contentMode: $contentMode)->whereIn('posts.id', array_values($slots))->get()->keyBy('id');

        $items = [];
        $next = 0;

        for ($place = $start; $place < $start + $perPage; $place++) {
            if (isset($slots[$place])) {
                // A hit hidden since the feed was opened leaves its place empty.
                $hit = $hits->get($slots[$place]);

                if ($hit instanceof Post) {
                    $items[] = $hit;
                }

                continue;
            }

            if ($next < $feed->count()) {
                $items[] = $feed[$next++];
            }
        }

        return new LengthAwarePaginator(new Collection($items), $total, $perPage, $page, ['path' => Paginator::resolveCurrentPath(), 'pageName' => 'page']);
    }

    /**
     * The next posts of a feed looked through without pages (docs/architecture/performance.md, "The endless feed"):
     * the first of it that were not shown yet, so nothing a page of twelve is counted by — a post published or
     * deleted meanwhile, a score that moved — shows one twice or leaves one out. A post published after the feed was
     * opened belongs above its beginning, and waits for the feed to be opened again.
     *
     * The hits still to come keep their places, every so many posts from the feed's first; those left when the feed
     * runs out end it.
     *
     * @param  Builder<Post>  $feed  as query() builds it
     * @param  list<int>  $shown  the posts shown so far
     * @param  list<int>  $hits  the hits still to come, best first
     * @return array{posts: Collection<int, Post>, more: bool}
     */
    public function following(Builder $feed, array $shown, CarbonImmutable $openedAt, array $hits = [], int $every = 0, ?int $perPage = null): array
    {
        $perPage = $this->normalizePerPage($perPage);
        $upTo = $openedAt->utc()->format('Y-m-d H:i:s');

        // One more than is shown, to know whether the feed goes on.
        $posts = (clone $feed)->where('posts.published_at', '<=', $upTo)->whereNotIn('posts.id', [...$shown, ...$hits])->limit($perPage + 1)->get()->all();
        // A batch has room for one or two: those still in the feed are told by their ids, and only the ones placed read.
        $waiting = $hits === [] ? [] : array_values(array_intersect($hits, (clone $feed)->toBase()->reorder()->whereIn('posts.id', $hits)->pluck('posts.id')->map(intval(...))->all()));
        $next = [];

        while (count($next) < $perPage && ($posts !== [] || $waiting !== [])) {
            $forAHit = $waiting !== [] && ($posts === [] || ($every > 0 && (count($shown) + count($next) + 1) % $every === 0));
            $next[] = $forAHit ? array_shift($waiting) : array_shift($posts);
        }

        $placed = array_filter($next, is_int(...));
        $strong = $placed === [] ? new Collection : (clone $feed)->whereIn('posts.id', $placed)->get()->keyBy('id');
        $cards = array_filter(array_map(fn (Post|int $post): ?Post => $post instanceof Post ? $post : $strong->get($post), $next));

        return ['posts' => (new Post)->newCollection(array_values($cards)), 'more' => $posts !== [] || $waiting !== []];
    }

    /**
     * The strong posts of the last two days in languages other than the viewer's, best first: those whose votes and
     * comments gathered — 1 + net votes up + half the comments — reach the top percent of the week's posts, and at
     * least three net votes up. Not the hot score: it falls so fast with age that a post with one early vote would
     * outrank a day-old favourite. Read in PHP, a week of posts at a time; the viewer's own posts are never hits.
     *
     * @return list<int>
     */
    public function hitCandidates(string $viewerLanguage, ?int $viewerId, int $topPercent, CarbonImmutable $now, int $limit = 20, FeedContentMode $contentMode = FeedContentMode::All): array
    {
        $week = $contentMode->constrain(Post::query())
            ->published()
            ->where('published_at', '>=', $now->subDays(7))
            ->get(['id', 'user_id', 'language', 'published_at', 'upvotes_count', 'downvotes_count', 'comments_count']);

        if ($week->isEmpty()) {
            return [];
        }

        $gathered = self::gathered(...);
        $scores = $week->map($gathered)->sort()->values();
        $threshold = max(self::HIT_LEAST_GATHERED, $scores[(int) floor((100 - max(0, min(100, $topPercent))) / 100 * ($scores->count() - 1))]);
        $twoDays = $now->subDays(2);

        return $week
            ->filter(fn (Post $post): bool => $post->published_at !== null
                && $post->published_at->greaterThanOrEqualTo($twoDays)
                && $post->language !== $viewerLanguage
                && $post->user_id !== $viewerId
                && $gathered($post) >= $threshold)
            ->sortBy([fn (Post $a, Post $b): int => $gathered($b) <=> $gathered($a), fn (Post $a, Post $b): int => $b->id <=> $a->id])
            ->take($limit)
            ->map(fn (Post $post): int => (int) $post->id)
            ->values()
            ->all();
    }

    /**
     * The hot score at a percentile of the posts published since a moment — what a post has to reach in Hot to be
     * lifted by its language — or null when none was published. Read in PHP, the window holding a couple of days.
     */
    public function hotScoreAt(int $percentile, CarbonImmutable $since, FeedContentMode $contentMode = FeedContentMode::All): ?float
    {
        $scores = $contentMode->constrain(Post::query())->published()->where('published_at', '>=', $since)->pluck('hot_score')->map(fn ($score): float => (float) $score)->sort()->values();

        if ($scores->isEmpty()) {
            return null;
        }

        return $scores[(int) floor(max(0, min(100, $percentile)) / 100 * ($scores->count() - 1))];
    }

    /**
     * @param  array<mixed>|string|null  $values
     * @return list<string>
     */
    private function optionKeys(array|string|null $values): array
    {
        return collect((array) $values)
            ->filter(fn ($value): bool => is_string($value) && trim($value) !== '')
            ->map(fn (string $value): string => trim($value))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @param  array<mixed>  $filters
     * @return array<string, list<string>>
     */
    private function normalizeRatingFilters(array $filters): array
    {
        $normalized = [];

        foreach ($filters as $groupKey => $optionKeys) {
            if (! is_string($groupKey) || trim($groupKey) === '') {
                continue;
            }

            $options = $this->optionKeys(is_array($optionKeys) ? $optionKeys : null);

            if ($options !== []) {
                $normalized[trim($groupKey)] = $options;
            }
        }

        return $normalized;
    }

    /**
     * The options an author's answer may be to read as one of these options of the question: the options
     * themselves, and those of its regional scales that read as one of them — given at least a fifth of a vote,
     * or covering it where the vote is wider than that, as the answer reads under a card ("≈ D or E",
     * RatingScaleLine::reading(), docs/rating/configurable-voting.md, "Regional scales"). Null for a question
     * without scales, whose answers are matched by their option's key as they always were; the questions are the
     * ones the page read.
     *
     * @param  list<string>  $optionKeys
     * @return list<int>|null
     */
    private function answersReadingAs(string $groupKey, array $optionKeys): ?array
    {
        $group = app(RatingConfigurationManager::class)->activeGroupByKey($groupKey);

        if ($group === null || $group->scales->isEmpty()) {
            return null;
        }

        // By key, as the filter always matched: an option switched off since keeps the answers given to it.
        $chosen = RatingOption::query()->where('rating_group_id', $group->id)->whereNull('rating_scale_id')->whereIn('key', $optionKeys)->pluck('id')->map(intval(...))->all();
        $view = $group->currentOptions()->modelKeys();
        $line = RatingScaleLine::forGroup($group);
        $regional = $group->scales
            ->flatMap(fn ($scale) => $scale->options)
            ->filter(fn (RatingOption $option): bool => array_intersect($line->reading((int) $option->id, $view), $chosen) !== [])
            ->map(fn (RatingOption $option): int => (int) $option->id)
            ->values()
            ->all();

        return array_map(intval(...), [...$chosen, ...$regional]);
    }

    /** How many posts a page of the feed holds, and an endless feed takes at a time. */
    public function perPage(): int
    {
        return $this->normalizePerPage(null);
    }

    private function normalizePerPage(?int $perPage): int
    {
        $default = (int) config('feed.default_per_page', 12);
        $max = (int) config('feed.max_per_page', 50);

        if ($perPage === null || $perPage < 1) {
            return max(1, min($default, $max));
        }

        return max(1, min($perPage, $max));
    }
}
