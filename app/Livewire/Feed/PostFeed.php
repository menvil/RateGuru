<?php

namespace App\Livewire\Feed;

use App\Enums\FeedContentMode;
use App\Livewire\Concerns\ShowsAPageThatExists;
use App\Models\User;
use App\Queries\Feed\FeedLanguageOrder;
use App\Queries\Feed\FeedQuery;
use App\Support\Feed\PostCardViewerState;
use App\Support\Languages\FreshWindow;
use App\Support\Locale\LanguagePrefix;
use App\Support\Rating\RatingConfigurationManager;
use App\Support\Rating\RatingVotingStateLoader;
use App\Support\Settings\ProjectSettingsManager;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithPagination;

class PostFeed extends Component
{
    use ShowsAPageThatExists;
    use WithPagination;

    public ?string $search = null;

    public ?string $tag = null;

    public mixed $category = [];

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

    public function mount(FeedQuery $feedQuery, ProjectSettingsManager $settings): void
    {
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
            $this->hitIds = $feedQuery->hitCandidates($language, auth()->id(), $ranking->hitTopPercent, $now, contentMode: FeedContentMode::fromQuery($this->mode));
        }
    }

    #[On('post-uploaded')]
    public function refreshAfterUpload(): void {}

    #[On('post-moderated')]
    public function refreshAfterPostModerated(): void {}

    #[On('post-deleted')]
    public function refreshAfterPostDeleted(): void {}

    #[On('comment-created')]
    #[On('comment-deleted')]
    public function refreshAfterCommentChange(): void {}

    public function render(
        FeedQuery $feedQuery,
        RatingConfigurationManager $ratingConfiguration,
        RatingVotingStateLoader $ratingVotingStateLoader,
        PostCardViewerState $viewerState,
    ): View {
        $languages = $this->languageOrder === null ? null : new FeedLanguageOrder(
            viewerLanguage: $this->languageOrder['language'],
            viewerId: auth()->id(),
            since: $this->languageOrder['since'] === null ? null : CarbonImmutable::parse($this->languageOrder['since']),
            hotFloor: $this->languageOrder['hot_floor'],
        );

        $contentMode = FeedContentMode::fromQuery($this->mode);

        $paginator = $this->pageThatExists(fn () => $languages !== null && $this->hitIds !== []
            ? $feedQuery->paginateWithHits($this->sort, $languages, $this->hitIds, $this->hitEvery, contentMode: $contentMode, ownPostsOf: auth()->id())
            : $feedQuery->paginate(
                search: $this->search !== '' ? $this->search : null,
                tag: $this->tag !== '' ? $this->tag : null,
                sort: $this->sort,
                category: $this->category,
                ratingFilters: $this->ratings,
                followedByUserId: $this->followingOnly ? auth()->id() : null,
                languages: $languages,
                contentMode: $contentMode,
                ownPostsOf: auth()->id(),
            ))->onEachSide(1)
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
        $posts = $paginator->getCollection();
        $user = auth()->user();
        $canModerate = Gate::allows('moderate-content');
        $ratingGroups = $ratingConfiguration->activeGroups();

        return view('livewire.feed.post-feed', [
            'posts' => $posts,
            'paginator' => $paginator,
            'selectedPostId' => $this->selectedPostId,
            'ratingGroups' => $ratingGroups,
            'ratingVotingStates' => $ratingVotingStateLoader->forPosts($posts, $user, $ratingGroups),
            'viewerStates' => $viewerState->forPosts($posts, $user),
            'deletePermissions' => $posts
                ->mapWithKeys(fn ($post): array => [(int) $post->id => $user?->can('deleteFromFeed', $post) ?? false])
                ->all(),
            'reportPermissions' => $posts
                ->mapWithKeys(fn ($post): array => [(int) $post->id => $user?->can('report', $post) ?? false])
                ->all(),
            'moderationPermissions' => $posts
                ->mapWithKeys(fn ($post): array => [(int) $post->id => $canModerate])
                ->all(),
        ]);
    }
}
