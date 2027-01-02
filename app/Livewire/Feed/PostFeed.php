<?php

namespace App\Livewire\Feed;

use App\Enums\FeedContentMode;
use App\Livewire\Concerns\ShowsAPageThatExists;
use App\Models\Post;
use App\Models\User;
use App\Queries\Feed\FeedLanguageOrder;
use App\Queries\Feed\FeedQuery;
use App\Support\Feed\PostCardViewerState;
use App\Support\Languages\FreshWindow;
use App\Support\Locale\LanguagePrefix;
use App\Support\Locale\LocalNumber;
use App\Support\Rating\RatingConfigurationManager;
use App\Support\Rating\RatingVotingStateLoader;
use App\Support\Settings\ProjectSettingsManager;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Renderless;
use Livewire\Component;
use Livewire\WithPagination;

class PostFeed extends Component
{
    use ShowsAPageThatExists;
    use WithPagination;

    public ?string $search = null;

    public ?string $tag = null;

    public mixed $category = [];

    /** @var array<mixed> question keys to option keys, as the feed page passed them; a public property the browser can change, so FeedQuery checks it again */
    public array $ratings = [];

    public string $sort = 'newest';

    public bool $followingOnly = false;

    public ?int $selectedPostId = null;

    /** The page's ?mode=, read as a FeedContentMode; fixed, like the hits chosen for it. */
    #[Locked]
    public string $mode = '';

    /** Whether the pages' links name the mode: not at the SFW feed's address, which names it itself. */
    #[Locked]
    public bool $modeInAddress = true;

    /**
     * The viewer's language first, as this feed was opened with it: the language, since when a post counts as fresh
     * and, in Hot, the score a post has to reach — fixed for as long as the feed is looked through, so its pages
     * never shift under the viewer (docs/architecture/language-ranking.md). Null while the feature is off, and in
     * the Following feed and a search, which the viewer narrowed themselves. A language edition's feed puts the
     * edition's language first instead, whoever reads it and whether or not the feature is on: that is what makes
     * it the edition's (docs/architecture/language-editions.md).
     *
     * @var array{language: string, since: string|null, hot_floor: float|null}|null
     */
    #[Locked]
    public ?array $languageOrder = null;

    /**
     * The strong posts in other languages this feed shows at every so many places, best first — fixed when it was
     * opened, like the order. Only on the home feed in New and Hot: a filter narrows the feed to what the viewer
     * asked for, and Top ranks all time, where a post of the last two days is weaker than its neighbours.
     *
     * @var list<int>
     */
    #[Locked]
    public array $hitIds = [];

    #[Locked]
    public int $hitEvery = 0;

    /**
     * Whether the feed goes on as the visitor nears its end, rather than page by page (Project settings,
     * `endless_feed`; docs/architecture/performance.md, "The endless feed"). Fixed as the feed was opened: a link to
     * one of its later pages opens that page, with the numbered links around it.
     */
    #[Locked]
    public bool $endless = false;

    /** @var list<int> the posts an endless feed has shown, in its order: what comes next is the first not among them */
    #[Locked]
    public array $shown = [];

    /** Whether an endless feed has more to show. */
    #[Locked]
    public bool $hasMore = false;

    #[Locked]
    public ?string $openedAt = null;

    /** Whether a post uploaded in this request takes the endless feed back to its beginning; for this request alone. */
    private bool $startsOver = false;

    public function mount(FeedQuery $feedQuery, ProjectSettingsManager $settings): void
    {
        $this->endless = $settings->featureEnabled('endless_feed') && (int) $this->getPage() === 1;
        $ranking = $settings->current()->languageRanking();
        $edition = app(LanguagePrefix::class)->current();

        if ((! $ranking->enabled && $edition === null) || $this->followingOnly || trim((string) $this->search) !== '') {
            return;
        }

        $language = $edition ?? app()->getLocale();

        $now = CarbonImmutable::now();
        $user = auth()->user();
        $since = $user instanceof User
            ? FreshWindow::forMember($user->previous_visit_at === null ? null : CarbonImmutable::instance($user->previous_visit_at), $ranking, $now)
            : FreshWindow::forGuest($ranking, $now);

        $this->languageOrder = [
            'language' => $language,
            // Top ranks all time: its groups are by language alone.
            'since' => $this->sort === 'top' ? null : $since->toIso8601String(),
            'hot_floor' => $this->sort === 'hot' && $ranking->hotFloorPercentile > 0
                ? $feedQuery->hotScoreAt($ranking->hotFloorPercentile, $now->subDays(2), FeedContentMode::fromQuery($this->mode))
                : null,
        ];

        $unfiltered = trim((string) $this->tag) === '' && in_array($this->category, [[], null, ''], true) && $this->ratings === [];

        if ($ranking->hitEvery > 0 && $unfiltered && in_array($this->sort, ['newest', 'hot'], true)) {
            $this->hitEvery = $ranking->hitEvery;
            $this->hitIds = $feedQuery->hitCandidates($language, $user?->id, $ranking->hitTopPercent, $now, contentMode: FeedContentMode::fromQuery($this->mode));
        }
    }

    /**
     * A new post is at the feed's beginning: an endless feed is drawn from there again, and the page goes back to it.
     *
     * Livewire skips the render only when every call of a request is renderless, and this one is not: the feed is
     * drawn again whatever else the request carries. The page sends several calls at once when it asked for them while
     * an answer was on its way: a post deleted as the upload finished, or the next posts as the feed's end came near.
     */
    #[On('post-uploaded')]
    public function refreshAfterUpload(): void
    {
        if ($this->endless) {
            $this->startsOver = true;
            $this->dispatch('feed-started-over');
        }
    }

    /**
     * The page takes the card of a post deleted or hidden out by the same event (rgEndlessFeed): drawing an endless
     * feed again would take the visitor back to its beginning. It is drawn again only when no post of it is left, for
     * what to say instead. A hidden post is shown no longer, so one put back comes with the feed's next posts. A feed
     * of pages is drawn again, with the posts that move up into the page.
     *
     * Renderless rather than skipping the render itself, so that it does not keep a post uploaded in the same request
     * from drawing the feed again (refreshAfterUpload()).
     */
    #[On('post-moderated')]
    #[On('post-deleted')]
    #[Renderless]
    public function refreshAfterPostRemoved(?int $postId = null, ?string $action = null): void
    {
        if (! $this->endless) {
            $this->forceRender();

            return;
        }

        if ($action === 'restored') {
            $this->hasMore = $this->hasMore || ! in_array($postId, $this->shown, true);
        } else {
            $this->shown = array_values(array_diff($this->shown, [$postId]));
        }

        if ($this->shown === []) {
            $this->forceRender();
        }
    }

    /**
     * An endless feed is not drawn again for a count: the page puts it on the post's card (rgEndlessFeed). A feed of
     * pages is. Renderless for the same reason as refreshAfterPostRemoved().
     */
    #[On('comment-created')]
    #[On('comment-deleted')]
    #[Renderless]
    public function refreshAfterCommentChange(?int $postId = null): void
    {
        if (! $this->endless) {
            $this->forceRender();

            return;
        }

        if ($postId !== null && in_array($postId, $this->shown, true)) {
            $count = (int) Post::query()->whereKey($postId)->value('comments_count');
            $shown = LocalNumber::format($count);
            // As the card writes it, in the reader's language, and the sentence read out beside it.
            $this->dispatch('post-comments-counted', postId: $postId, shown: $shown, label: trans_choice('ui.comments.count', $count, ['count' => $shown]));
        }
    }

    /**
     * The endless feed's next posts, as their cards, for the page to put after the last (rgEndlessFeed). None after a
     * post uploaded in the same request: the feed is drawn again from its beginning. Asked for before it, they are not
     * among the posts the feed shows once drawn again, and the page puts only those after its last card.
     */
    #[Renderless]
    public function more(FeedQuery $feedQuery): string
    {
        if (! $this->endless || ! $this->hasMore || $this->openedAt === null || $this->startsOver) {
            return '';
        }

        ['posts' => $posts, 'more' => $this->hasMore] = $feedQuery->following(
            $feedQuery->query(...$this->filters()),
            $this->shown,
            CarbonImmutable::parse($this->openedAt),
            hits: array_values(array_diff($this->hitIds, $this->shown)),
            every: $this->hitEvery,
        );

        $this->shown = [...$this->shown, ...$this->idsOf($posts)];

        return $posts->isEmpty() ? '' : view('livewire.feed.partials.cards', [...$this->cards($posts), 'selectedPostId' => $this->selectedPostId, 'opensTheFeed' => false])->render();
    }

    public function render(FeedQuery $feedQuery): View
    {
        $languages = $this->languages();
        $contentMode = FeedContentMode::fromQuery($this->mode);

        $paginator = $this->pageThatExists(fn () => $languages !== null && $this->hitIds !== []
            ? $feedQuery->paginateWithHits($this->sort, $languages, $this->hitIds, $this->hitEvery, contentMode: $contentMode, ownPostsOf: auth()->user()?->id)
            : $feedQuery->paginate(...$this->filters()))->onEachSide(1)
            // The pages' links carry the feed's filters, as its address does (FeedPage's URL names), so one opened
            // in a new tab is the same list.
            ->appends(array_filter([
                'search' => $this->search,
                'tag' => $this->tag,
                'category' => $this->category,
                'ratings' => $this->ratings,
                'sort' => $this->sort === 'newest' ? null : $this->sort,
                'feed' => $this->followingOnly ? 'following' : null,
                // As the address names it: only a mode other than the one a page starts in.
                'mode' => ! $this->modeInAddress || $this->mode === FeedContentMode::default()->value ? null : $this->mode,
            ], fn (mixed $value): bool => $value !== null && $value !== '' && $value !== []));
        $posts = (new Post)->newCollection($paginator->items());

        if ($this->endless) {
            $this->shown = $this->idsOf($posts);
            $this->hasMore = $paginator->hasMorePages();
            // Or as late as the latest post shown, where one is dated ahead of the clock.
            $this->openedAt = CarbonImmutable::now()->max($posts->max('published_at'))->toIso8601String();
        }

        return view('livewire.feed.post-feed', [
            ...$this->cards($posts),
            'paginator' => $paginator,
            'selectedPostId' => $this->selectedPostId,
        ]);
    }

    private function languages(): ?FeedLanguageOrder
    {
        return $this->languageOrder === null ? null : new FeedLanguageOrder(
            viewerLanguage: $this->languageOrder['language'],
            viewerId: auth()->user()?->id,
            since: $this->languageOrder['since'] === null ? null : CarbonImmutable::parse($this->languageOrder['since']),
            hotFloor: $this->languageOrder['hot_floor'],
        );
    }

    /**
     * Which posts this feed shows, and in what order: for its first page, and for what an endless feed goes on with.
     *
     * @return array{search: ?string, tag: ?string, sort: string, category: mixed, ratingFilters: array<mixed>, followedByUserId: ?int, languages: ?FeedLanguageOrder, contentMode: FeedContentMode, ownPostsOf: ?int}
     */
    private function filters(): array
    {
        return [
            'search' => $this->search !== '' ? $this->search : null,
            'tag' => $this->tag !== '' ? $this->tag : null,
            'sort' => $this->sort,
            'category' => $this->category,
            'ratingFilters' => $this->ratings,
            'followedByUserId' => $this->followingOnly ? auth()->user()?->id : null,
            'languages' => $this->languages(),
            'contentMode' => FeedContentMode::fromQuery($this->mode),
            'ownPostsOf' => auth()->user()?->id,
        ];
    }

    /**
     * @param  Collection<int, Post>  $posts
     * @return list<int>
     */
    private function idsOf(Collection $posts): array
    {
        return array_values($posts->map(fn (Post $post): int => (int) $post->id)->all());
    }

    /**
     * What the cards of these posts are drawn from, read for all of them at once.
     *
     * @param  Collection<int, Post>  $posts
     * @return array<string, mixed>
     */
    private function cards(Collection $posts): array
    {
        $user = auth()->user();
        $canModerate = Gate::allows('moderate-content');
        $ratingGroups = app(RatingConfigurationManager::class)->activeGroups();

        return [
            'posts' => $posts,
            'ratingGroups' => $ratingGroups,
            'ratingVotingStates' => app(RatingVotingStateLoader::class)->forPosts($posts, $user, $ratingGroups),
            'viewerStates' => app(PostCardViewerState::class)->forPosts($posts, $user),
            'deletePermissions' => $posts
                ->mapWithKeys(fn ($post): array => [(int) $post->id => $user?->can('deleteFromFeed', $post) ?? false])
                ->all(),
            'reportPermissions' => $posts
                ->mapWithKeys(fn ($post): array => [(int) $post->id => $user?->can('report', $post) ?? false])
                ->all(),
            'moderationPermissions' => $posts
                ->mapWithKeys(fn ($post): array => [(int) $post->id => $canModerate])
                ->all(),
        ];
    }
}
