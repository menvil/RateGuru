<?php

namespace App\Livewire\Posts;

use App\Enums\PostStatus;
use App\Livewire\Concerns\CountsPostViews;
use App\Models\Post;
use App\Models\User;
use App\Queries\Posts\PublishedPostDetailsQuery;
use App\Services\Feed\FeedPostDeletionService;
use App\Support\Rating\RatingConfigurationManager;
use App\Support\Rating\RatingVotingStateLoader;
use App\Support\Seo\PostOpenGraph;
use App\Support\Settings\ProjectSettingsManager;
use App\Support\Traffic\Capture\TrafficArrival;
use App\Support\View\AppLayoutData;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** @property-read Post $post */
final class PostShow extends Component
{
    use CountsPostViews;

    private PublishedPostDetailsQuery $publishedPostDetails;

    public int $postId;

    /**
     * The post the route read, for the page's first drawing: not read again for it. Protected, so it lives for that
     * request only — every later one reads the post as it is then.
     */
    protected ?Post $routePost = null;

    /**
     * Whether this request draws the post's questions: the first only. A later request of the page leaves its
     * question components as they are, so their answers are not read for them.
     */
    protected bool $drawsQuestions = false;

    public ?string $deleteError = null;

    /**
     * What a game that sent the visitor here asked them to do on the post:
     * vote, and answer these rating groups. Drawn as a highlight only; what
     * counts for the game is read back from the votes themselves.
     */
    #[Locked]
    public bool $askVote = false;

    /** @var list<string> */
    #[Locked]
    public array $askGroups = [];

    public function boot(PublishedPostDetailsQuery $publishedPostDetails): void
    {
        $this->publishedPostDetails = $publishedPostDetails;
    }

    public function mount(Post $post): void
    {
        // Deleted by its author after it was public: gone for good as far as anyone but its author knows, which search
        // engines are told. One that was never public stays not found (docs/architecture/seo.md, "Indexing").
        abort_if($post->trashed(), $post->deleted_from_status === PostStatus::Published ? 410 : 404);

        $this->postId = $post->id;
        $this->routePost = $post;
        $this->drawsQuestions = true;
        $this->askVote = request()->query('vote') === '1';
        $ask = request()->query('ask');
        $this->askGroups = is_string($ask)
            ? array_slice(array_values(array_filter(explode(',', $ask), fn (string $key): bool => preg_match('/^[a-z0-9]+(?:_[a-z0-9]+)*$/', $key) === 1)), 0, 8)
            : [];

        // A page given no arrival token — Record site visits is off and no paid click landed here — sends no
        // signal to count it by, so it is counted now, on the visit the browser is on, as the feed counts a post.
        if (app(TrafficArrival::class)->pending() === null) {
            $this->countPostView($post->id);
        }
    }

    public function getPostProperty(): Post
    {
        $routePost = $this->routePost !== null && $this->routePost->id === $this->postId
            ? $this->publishedPostDetails->loadedOnto($this->routePost)
            : null;

        return $routePost ?? $this->publishedPostDetails->findOrFail($this->postId);
    }

    public function deletePost(FeedPostDeletionService $feedPostDeletionService): void
    {
        $this->deleteError = null;

        $result = $feedPostDeletionService->deleteForUser(auth()->user(), $this->postId);

        if ($result->error !== null) {
            $this->deleteError = $result->error;

            return;
        }

        if (! $result->deleted) {
            return;
        }

        $this->redirect(route('feed'), navigate: true);
    }

    public function getCanSeeFollowButtonProperty(): bool
    {
        $post = $this->post;

        return auth()->check()
            && $post->user !== null
            && auth()->id() !== $post->user_id
            && app(ProjectSettingsManager::class)->featureEnabled('show_follow_buttons');
    }

    public function render(RatingConfigurationManager $configuration, ProjectSettingsManager $projectSettings, RatingVotingStateLoader $ratingVotingStates): View
    {
        $post = $this->post;
        $openGraph = app(PostOpenGraph::class);
        $ogImage = $openGraph->image($post);
        $user = auth()->user();
        $ratingGroups = $configuration->activeGroups();

        return view('livewire.posts.post-show', [
            'ogDescription' => $openGraph->description($post),
            'ogImage' => $ogImage,
            'ogLocale' => $openGraph->locale(),
            'ogSiteName' => $openGraph->siteName(),
            'ogTitle' => $openGraph->title($post),
            'searchDescription' => $openGraph->searchDescription($post),
            'pageTitle' => $openGraph->title($post).' · '.$openGraph->siteName(),
            'post' => $post,
            'activeRatingGroups' => $ratingGroups,
            // Every question's answers in one read, handed to each question (RatingVoting).
            'ratingVotingStates' => $this->drawsQuestions && $ratingGroups->isNotEmpty()
                ? $ratingVotingStates->forPosts(new Collection([$post]), $user instanceof User ? $user : null, $ratingGroups)
                : [],
            'projectSettings' => $projectSettings,
            'canReportPost' => $user?->can('report', $post) ?? false,
            'canDeletePost' => $user?->can('deleteFromFeed', $post) ?? false,
            'canModeratePost' => $user?->can('hide', $post) ?? false,
            'deleteError' => $this->deleteError,
        ])->layout('layouts.app', app(AppLayoutData::class)->toArray());
    }
}
