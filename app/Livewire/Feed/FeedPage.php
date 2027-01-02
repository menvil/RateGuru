<?php

namespace App\Livewire\Feed;

use App\Enums\FeedContentMode;
use App\Livewire\Concerns\CountsPostViews;
use App\Models\RatingGroup;
use App\Models\RatingOption;
use App\Models\User;
use App\Queries\Categories\ActiveCategorySlugsQuery;
use App\Queries\Feed\MatchedUsersQuery;
use App\Queries\Seo\SitemapQuery;
use App\Services\Feed\FeedPostDeletionService;
use App\Support\Feed\ContentModePreference;
use App\Support\Feed\FeedAddress;
use App\Support\Rating\RatingConfigurationManager;
use App\Support\Seo\Indexing;
use App\Support\Seo\PageMeta;
use App\Support\Settings\ProjectSettingsManager;
use App\Support\View\AppLayoutData;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;

class FeedPage extends Component
{
    use CountsPostViews;

    /**
     * The feed of what is safe for work at an address of its own (`/sfw`), so
     * search engines index it beside the home page and show it where adult
     * results are filtered out (docs/architecture/seo.md, "The SFW feed").
     */
    public const string SFW_ROUTE = 'feed.sfw';

    private RatingConfigurationManager $ratingConfiguration;

    private ActiveCategorySlugsQuery $activeCategorySlugs;

    #[Url(as: 'search', except: '')]
    public string $search = '';

    #[Url(as: 'tag', except: null)]
    public ?string $tag = null;

    #[Url(as: 'category', except: [])]
    public mixed $category = [];

    #[Url(as: 'ratings', except: [])]
    public mixed $ratings = [];

    #[Url(as: 'sort', except: 'newest')]
    public string $sort = 'newest';

    #[Url(as: 'feed', except: null)]
    public ?string $feed = null;

    /**
     * Which posts it shows by their picture's rating: all, sfw or nsfw
     * (FeedContentMode); none given, or anything else, is the configured
     * default.
     */
    #[Url(as: 'mode', except: '')]
    public string $mode = '';

    /**
     * The mode shown while the address names none: the visitor's, as it was
     * when the page opened, then whatever a switcher on it chose. Fixed so a
     * choice made in another tab does not change this one's feed under it.
     */
    #[Locked]
    public string $preferredMode = '';

    /**
     * The mode the page's own address is for — sfw at the SFW feed's — and
     * nothing on the home page. It wins over the address's ?mode= and the
     * visitor's choice, and is never written into the address.
     */
    #[Locked]
    public string $pageMode = '';

    public ?int $selectedPostId = null;

    public ?string $deleteError = null;

    public function boot(
        RatingConfigurationManager $ratingConfiguration,
        ActiveCategorySlugsQuery $activeCategorySlugs,
    ): void {
        $this->ratingConfiguration = $ratingConfiguration;
        $this->activeCategorySlugs = $activeCategorySlugs;
    }

    /** @param  bool  $sfw  the SFW feed's own address (FeedPage::SFW_ROUTE), by its route's default */
    public function mount(bool $sfw = false): void
    {
        // One of the modes, or nothing: anything else reads as the default.
        // One asked for by the address is kept in this browser too: someone
        // who came by a link to the SFW feed stays in it as they browse.
        $this->mode = FeedContentMode::tryFromInput($this->mode)->value ?? '';
        $user = auth()->user();
        $preference = app(ContentModePreference::class);
        $this->preferredMode = $preference->current(request(), $user instanceof User ? $user : null)->value;

        // The SFW feed's own address names its mode, as ?mode=sfw would, and the address keeps no other.
        if ($sfw) {
            $this->pageMode = FeedContentMode::Sfw->value;
            $this->mode = '';
            $preference->rememberInBrowser(FeedContentMode::Sfw);
            $this->preferredMode = $this->pageMode;

            // No page for search results while it has nothing to show; the sitemap leaves it out as well.
            if (! app(SitemapQuery::class)->hasSafePosts()) {
                Indexing::leaveOut(request());
            }
        }

        // The address's mode is the visitor's from here on, on this page too.
        if ($this->mode !== '') {
            $preference->rememberInBrowser(FeedContentMode::from($this->mode));
            $this->preferredMode = $this->mode;
        }

        $this->normalizeSort();
        $this->normalizeFilters();
        $this->normalizeFeed();
    }

    public function updatedSort(): void
    {
        $this->normalizeSort();
    }

    public function updatedCategory(): void
    {
        $this->normalizeFilters();
    }

    public function updatedRatings(): void
    {
        $this->normalizeFilters();
    }

    public function toggleCategory(string $category): void
    {
        $this->category = $this->toggleFilterValue($this->category, $category, $this->categoryValues());
    }

    public function clearCategoryFilters(): void
    {
        $this->category = [];
    }

    public function toggleRatingOption(string $groupKey, string $optionKey): void
    {
        $group = $this->activeGroups()->firstWhere('key', $groupKey);

        if ($group === null) {
            $this->normalizeFilters();

            return;
        }

        $ratings = is_array($this->ratings) ? $this->ratings : [];
        $ratings[$groupKey] = $this->toggleFilterValue(
            $ratings[$groupKey] ?? [],
            $optionKey,
            self::optionKeys($group),
        );
        $this->ratings = $ratings;
        $this->normalizeFilters();
    }

    public function clearRatingGroupFilters(string $groupKey): void
    {
        $ratings = is_array($this->ratings) ? $this->ratings : [];
        unset($ratings[$groupKey]);
        $this->ratings = $ratings;
    }

    // Called by the browser (feed-page.blade.php), not by a listener: in the
    // split view a selection opens the inline detail column only on a desktop,
    // and below it the mobile overlay shows the post, so a phone must not
    // also load it into the hidden column.
    //
    // The detail column mounts a drawer of its own for the post, which never
    // hears the selection, so the post is counted opened here — in the split
    // view only: with posts opening in the overlay, the overlay counts it.
    public function selectPost(int $postId, ?string $focus = null): void
    {
        $this->selectedPostId = $postId;

        if (! app(ProjectSettingsManager::class)->current()->featureFlag('post_detail_overlay_mode', false)) {
            $this->countPostView($postId);
        }

        $this->dispatch('post-selected', postId: $postId, focus: $focus);
    }

    #[On('clear-selected-post')]
    public function clearSelectedPost(): void
    {
        // Nothing of this page changes when no post was selected, or when the post opens over the page
        // (post_detail_overlay_mode) rather than in a column of it: drawing the page again would draw the
        // feed again, and fetch its pictures, for a panel closing elsewhere.
        $drawsTheColumn = $this->selectedPostId !== null
            && ! app(ProjectSettingsManager::class)->current()->featureFlag('post_detail_overlay_mode', false);

        $this->selectedPostId = null;

        if (! $drawsTheColumn) {
            $this->skipRender();
        }
    }

    #[On('delete-post')]
    public function deletePost(int $postId, FeedPostDeletionService $feedPostDeletionService): void
    {
        $this->deleteError = null;

        $result = $feedPostDeletionService->deleteForUser(auth()->user(), $postId);

        if ($result->error !== null) {
            $this->deleteError = $result->error;
            // Nothing on the feed shows deleteError: the toast says it.
            $this->dispatch('toast', message: $result->error);

            return;
        }

        if (! $result->deleted) {
            return;
        }

        if ($this->selectedPostId === $postId) {
            $this->selectedPostId = null;
        }

        $this->dispatch('post-deleted', postId: $postId);
    }

    public function openPostDrawer(int $postId): void
    {
        $this->selectPost($postId);
    }

    public function closePostDrawer(): void
    {
        $this->clearSelectedPost();
    }

    /** @return Collection<int, RatingGroup> */
    #[Computed]
    public function activeGroups(): Collection
    {
        return $this->ratingConfiguration->activeGroups();
    }

    private function normalizeSort(): void
    {
        if (! in_array($this->sort, ['newest', 'top', 'hot'], true)) {
            $this->sort = 'newest';
        }
    }

    private function normalizeFeed(): void
    {
        if ($this->feed !== 'following' || ! auth()->check()) {
            $this->feed = null;
        }
    }

    public function isFollowingFeed(): bool
    {
        return $this->feed === 'following' && auth()->check();
    }

    private function normalizeFilters(): void
    {
        $this->category = $this->normalizeFilterValues($this->category, $this->categoryValues());
        $this->ratings = $this->normalizeRatingFilters($this->ratings);
    }

    /** @return list<string> */
    private function categoryValues(): array
    {
        return $this->activeCategorySlugs->get();
    }

    /** @return array<string, list<string>> */
    private function normalizeRatingFilters(mixed $filters): array
    {
        if (! is_array($filters)) {
            return [];
        }

        $normalized = [];

        foreach ($this->activeGroups() as $group) {
            $values = $this->normalizeFilterValues(
                $filters[$group->key] ?? [],
                self::optionKeys($group),
            );

            if ($values !== []) {
                $normalized[$group->key] = $values;
            }
        }

        return $normalized;
    }

    /** @return list<string> */
    private static function optionKeys(RatingGroup $group): array
    {
        return array_values($group->options->map(fn (RatingOption $option): string => $option->key)->all());
    }

    /**
     * @param  list<string>  $allowed
     * @return list<string>
     */
    private function normalizeFilterValues(mixed $value, array $allowed): array
    {
        return array_values(collect((array) $value)
            ->filter(fn ($item): bool => is_string($item) && in_array($item, $allowed, true))
            ->unique()
            ->all());
    }

    /**
     * @param  list<string>  $allowed
     * @return list<string>
     */
    private function toggleFilterValue(mixed $current, string $value, array $allowed): array
    {
        if (! in_array($value, $allowed, true)) {
            return $this->normalizeFilterValues($current, $allowed);
        }

        $values = $this->normalizeFilterValues($current, $allowed);

        if (in_array($value, $values, true)) {
            return array_values(array_diff($values, [$value]));
        }

        $values[] = $value;

        return $this->normalizeFilterValues($values, $allowed);
    }

    /** The mode this feed shows: its page's (the SFW feed's), else the address's, else the visitor's (preferredMode). */
    public function effectiveMode(): string
    {
        return match (true) {
            $this->pageMode !== '' => $this->pageMode,
            $this->mode !== '' => $this->mode,
            default => $this->preferredMode,
        };
    }

    /**
     * A switcher on the page chose: the feed follows it, and its address no
     * longer names another. The SFW feed shows nothing else: another choice,
     * kept by the switcher, is the home page's.
     */
    #[On('content-mode-changed')]
    public function followContentMode(mixed $mode = null): void
    {
        $chosen = FeedContentMode::tryFromInput($mode);

        if ($chosen !== null && $this->pageMode !== '') {
            if ($chosen->value !== $this->pageMode) {
                $this->redirectRoute('feed', navigate: true);
            }

            return;
        }

        if ($chosen !== null) {
            $this->mode = '';
            $this->preferredMode = $chosen->value;
        }
    }

    /**
     * The feed as it is now, without its tag: where removing the tag filter
     * leads. The sort stays only when it is not the default one, as the
     * address carries it. The mode is not carried: the visitor's choice,
     * which a ?mode= became when the page opened, applies there.
     */
    public function urlWithoutTag(): string
    {
        return (new FeedAddress([
            'search' => $this->search,
            'category' => $this->category,
            'ratings' => $this->ratings,
            'sort' => $this->sort === 'newest' ? null : $this->sort,
            'feed' => $this->feed,
        ]))->with(['tag' => null]);
    }

    public function effectiveSearch(): ?string
    {
        $search = trim($this->search);

        // Characters, not bytes: "ко" is two letters and four bytes.
        return mb_strlen($search) >= 3 ? $search : null;
    }

    /** @return \Illuminate\Database\Eloquent\Collection<int, User> */
    #[Computed]
    public function matchedUsers(): \Illuminate\Database\Eloquent\Collection
    {
        $search = $this->effectiveSearch();

        if ($search === null) {
            return new \Illuminate\Database\Eloquent\Collection;
        }

        return app(MatchedUsersQuery::class)->search($search);
    }

    public function render(): View
    {
        // The home page's title and description are the project's own, the SFW feed's its own; a later page of
        // either is numbered (PageMeta).
        $page = (int) request()->query('page', '1');
        $settings = app(ProjectSettingsManager::class)->current();
        $sfw = $this->pageMode !== '';
        $numbered = $page > 1 ? __('seo.feed.page_title', ['page' => $page]) : '';

        return view('livewire.feed.feed-page')
            ->layout('layouts.app', [
                ...app(AppLayoutData::class)->toArray(),
                'metaDescription' => $sfw
                    ? __('seo.sfw_feed.description', ['site' => $settings->siteName()])
                    : PageMeta::homeDescription($settings),
            ])
            ->title($sfw ? __('seo.sfw_feed.title').($numbered !== '' ? ' · '.$numbered : '') : $numbered);
    }
}
