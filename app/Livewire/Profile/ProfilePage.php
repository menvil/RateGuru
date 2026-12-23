<?php

namespace App\Livewire\Profile;

use App\Enums\ProfileActivityVisibility;
use App\Livewire\Concerns\ShowsAPageThatExists;
use App\Models\Post;
use App\Models\RatingVote;
use App\Models\User;
use App\Queries\Posts\AuthorProcessingVideosQuery;
use App\Queries\SavedPosts\SavedPostsQuery;
use App\Queries\UserPublicPostsQuery;
use App\Queries\UserRatingActivityQuery;
use App\Support\Engagement\EngagementOnSite;
use App\Support\Engagement\SiteMedals;
use App\Support\Feed\PostCardViewerState;
use App\Support\Profile\ProfileStats;
use App\Support\Profile\ProfileStatsData;
use App\Support\Rating\RatingConfigurationManager;
use App\Support\Rating\RatingVotingStateLoader;
use App\Support\Seo\Indexing;
use App\Support\Seo\PageMeta;
use App\Support\Seo\ProfileStructuredData;
use App\Support\Settings\ProjectSettingsManager;
use App\Support\View\AppLayoutData;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * @property-read bool $isOwner
 * @property-read bool $offersMedalsTab
 * @property-read list<array{name: string, earned: int, total: int, medals: list<array<string, mixed>>}> $medalShowcase
 * @property-read LengthAwarePaginator<int, Post> $posts
 * @property-read LengthAwarePaginator<int, Post>|null $savedPosts
 * @property-read ProfileStatsData $stats
 * @property-read string $displayName
 */
final class ProfilePage extends Component
{
    use ShowsAPageThatExists;
    use WithPagination;

    public User $profileUser;

    #[Url]
    public string $tab = 'posts';

    public function mount(string $username): void
    {
        // Tombstoned accounts have no public profile: the route 404s both
        // for the (non-identifying) tombstone username and, naturally, for
        // the pre-deletion username, which no longer exists on any row.
        $this->profileUser = User::query()
            ->withoutTombstoned()
            ->where('username', $username)
            ->withCount(['followerRelations', 'followingRelations'])
            ->firstOrFail();
    }

    /** @return list<string> */
    private function getAllowedTabs(): array
    {
        $tabs = ['posts', 'activity'];

        if (auth()->id() === $this->profileUser->id && app(ProjectSettingsManager::class)->featureEnabled('show_saved_posts')) {
            $tabs[] = 'saved';
        }

        if ($this->getOffersMedalsTabProperty()) {
            $tabs[] = 'medals';
        }

        return $tabs;
    }

    /** Whether the medals tab is offered: a member's profile, while Engagement is on the site. */
    public function getOffersMedalsTabProperty(): bool
    {
        return app(EngagementOnSite::class)->isForMember($this->profileUser);
    }

    /**
     * The member's showcase, collection by collection (SiteMedals::showcase()), on the medals tab.
     *
     * @return list<array{name: string, earned: int, total: int, medals: list<array<string, mixed>>}>
     */
    public function getMedalShowcaseProperty(): array
    {
        $viewer = auth()->user();

        return $this->tab === 'medals' ? app(SiteMedals::class)->showcase($this->profileUser, $viewer instanceof User ? $viewer : null) : [];
    }

    /** Whether the saved posts tab is offered: to the owner, while the feature is on. */
    public function getOffersSavedTabProperty(): bool
    {
        return in_array('saved', $this->getAllowedTabs(), true);
    }

    public function getStatsProperty(): ProfileStatsData
    {
        // The open tab's list already counted its posts (UserPublicPostsQuery, SavedPostsQuery: the same posts the
        // stats count), so its total is the stat, not a second count.
        return app(ProfileStats::class)->forUser(
            $this->profileUser,
            auth()->user(),
            publicPostsCount: $this->tab === 'posts' ? $this->posts->total() : null,
            savedPostsCount: $this->tab === 'saved' ? $this->savedPosts?->total() : null,
        );
    }

    /** @return LengthAwarePaginator<int, Post> */
    public function getPostsProperty(): LengthAwarePaginator
    {
        return $this->pageThatExists(fn () => app(UserPublicPostsQuery::class)->forProfile($this->profileUser));
    }

    /**
     * The owner's video posts still being processed — never anyone else's:
     * a draft is its author's alone.
     *
     * @return Collection<int, Post>
     */
    public function getProcessingVideosProperty(): Collection
    {
        $viewer = auth()->user();

        return $viewer instanceof User && $viewer->can('viewDrafts', $this->profileUser)
            ? app(AuthorProcessingVideosQuery::class)->forAuthor($viewer)
            : new Collection;
    }

    public function getCanSeeActivityProperty(): bool
    {
        return $this->isOwner
            || $this->profileUser->rating_activity_visibility === ProfileActivityVisibility::Public;
    }

    /** @return Collection<int, RatingVote> */
    public function getRatingActivityProperty(): Collection
    {
        return app(UserRatingActivityQuery::class)->forProfile($this->profileUser, auth()->user());
    }

    /** @return LengthAwarePaginator<int, Post>|null */
    public function getSavedPostsProperty(): ?LengthAwarePaginator
    {
        if (! $this->isOwner || ! app(ProjectSettingsManager::class)->featureEnabled('show_saved_posts')) {
            return null;
        }

        // Its pages' links keep the tab, as the address does.
        return $this->pageThatExists(fn () => app(SavedPostsQuery::class)->forUser($this->profileUser))->appends(['tab' => 'saved']);
    }

    public function getDisplayNameProperty(): string
    {
        return $this->profileUser->display_name
            ?: ($this->profileUser->name ?: $this->profileUser->username);
    }

    public function getIsOwnerProperty(): bool
    {
        return auth()->id() === $this->profileUser->id;
    }

    public function getCanSeeFollowButtonProperty(): bool
    {
        return auth()->check()
            && auth()->id() !== $this->profileUser->id
            && app(ProjectSettingsManager::class)->featureEnabled('show_follow_buttons');
    }

    public function getCanSeeReportUserPlaceholderProperty(): bool
    {
        // Offered only to someone who could send it: a sanctioned account has
        // lost reporting, and the action would refuse every attempt.
        return auth()->user()?->can('report', $this->profileUser) ?? false;
    }

    #[On('follow-state-changed')]
    public function onFollowStateChanged(int $authorId): void
    {
        if ($authorId === $this->profileUser->id) {
            $this->profileUser->loadCount(['followerRelations', 'followingRelations']);
        }
    }

    public function setTab(string $tab): void
    {
        if (in_array($tab, $this->getAllowedTabs(), true)) {
            $this->tab = $tab;
            $this->resetPage();
        }
    }

    public function render(
        RatingConfigurationManager $ratingConfiguration,
        PostCardViewerState $viewerState,
        RatingVotingStateLoader $ratingVotingStateLoader,
    ): View {
        // A tab the viewer may not have — from the address, or the saved tab
        // of a page drawn before saved posts were switched off — shows the
        // posts instead, from their first page, never an empty tab.
        if (! in_array($this->tab, $this->getAllowedTabs(), true)) {
            $this->tab = 'posts';
            $this->resetPage();
        }

        $cards = match (true) {
            $this->tab === 'posts' => $this->posts->getCollection(),
            $this->tab === 'saved' && $this->isOwner => $this->savedPosts?->getCollection() ?? new Collection,
            default => new Collection,
        };
        // The questions are drawn on the cards alone: a tab without any — activity, medals, an empty list — reads none.
        $ratingGroups = $cards->isEmpty() ? new Collection : $ratingConfiguration->activeGroups();

        // A profile below the bar — new, empty, or of an account that isn't active — stays out of search results; one
        // worth a result says who it is about, on its first page (ProfileStructuredData).
        $indexable = Indexing::profileIsIndexable($this->profileUser, $this->stats->publicPostsCount, CarbonImmutable::now());

        if (! $indexable) {
            Indexing::leaveOut(request());
        }

        return view('livewire.profile.profile-page', [
            'structuredData' => $indexable && $this->getPage() === 1 ? ProfileStructuredData::json($this->profileUser, $this->displayName, $this->stats) : null,
            'ratingGroups' => $ratingGroups,
            'viewerStates' => $viewerState->forPosts($cards, auth()->user()),
            // Every card's ratings read at once, as the feed and Saved posts do.
            'ratingVotingStates' => $ratingVotingStateLoader->forPosts($cards, auth()->user(), $ratingGroups),
        ])
            ->layout('layouts.app', [
                ...app(AppLayoutData::class)->toArray(),
                // The member's own words, or what the page is (PageMeta).
                'metaDescription' => PageMeta::description($this->profileUser->bio) ?? __('seo.profile.description', [
                    'name' => $this->displayName,
                    'username' => $this->profileUser->username,
                    'site' => app(ProjectSettingsManager::class)->current()->siteName(),
                ]),
            ])
            ->title(__('seo.profile.title', ['name' => $this->displayName, 'username' => $this->profileUser->username]));
    }
}
