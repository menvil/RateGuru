<?php

namespace App\Livewire\Feed;

use App\Actions\Posts\DeletePostAction;
use App\Enums\PostStatus;
use App\Exceptions\Posts\CannotDeletePostException;
use App\Livewire\Concerns\CountsPostViews;
use App\Models\Post;
use App\Models\User;
use App\Queries\Posts\PublishedPostDetailsQuery;
use App\Support\Rating\RatingConfigurationManager;
use App\Support\Rating\RatingVotingStateLoader;
use App\Support\Settings\ProjectSettingsManager;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\On;
use Livewire\Component;

final class PostDrawer extends Component
{
    use CountsPostViews;

    public ?int $postId = null;

    public ?string $deleteError = null;

    // Renders its own fixed/animated <aside> chrome (site-wide sliding overlay,
    // mounted once in the layout) instead of just content for a parent-owned wrapper.
    public bool $asOverlay = false;

    // Only meaningful when $asOverlay is true.
    public bool $isOpen = false;

    // Split mode keeps its inline detail column on desktop, but uses this
    // dedicated overlay below the desktop breakpoint.
    public bool $mobileOnly = false;

    /**
     * The post whose questions this request draws anew — the one the panel is mounted with, or one just selected
     * into it — read for all of them at once (RatingVotingStateLoader). Any other request of the panel leaves its
     * question components as they are, so their answers are not read for them.
     */
    protected ?int $drawsQuestionsOf = null;

    public function mount(?int $postId = null): void
    {
        $this->postId = $postId;
        $this->drawsQuestionsOf = $postId;
    }

    // Vote events are handled by the nested post-voting / rating-voting
    // components, which self-update in place. The drawer intentionally does
    // not re-render on votes so the card does not reload.

    /**
     * Only the global overlay hears a selected post from the server: it is
     * hosted by the layout and has no parent to mount it afresh. The split
     * view's two drawers would each load and draw the post, while only one is
     * on screen. The feed page mounts the inline one afresh for each selection
     * on a desktop, and the browser hands the mobile overlay its selection only
     * below the desktop breakpoint (post-drawer.blade.php).
     *
     * @return array<string, string>
     */
    protected function getListeners(): array
    {
        return $this->asOverlay && ! $this->mobileOnly ? ['select-post' => 'setSelectedPost'] : [];
    }

    // Lets an overlay track the selected post without being re-mounted by a
    // parent component, since it isn't fed :post-id as a reactive prop like
    // the feed's inline drawer. Every overlay — the site-wide one and the
    // split view's phone panel — opens a post through here, so here it is
    // counted opened.
    public function setSelectedPost(int $postId, ?string $focus = null): void
    {
        // The same post again keeps its questions on the page; another, or one opened after the panel was emptied,
        // draws them anew.
        if ($postId !== $this->postId) {
            $this->drawsQuestionsOf = $postId;
        }

        $this->postId = $postId;
        $this->isOpen = true;
        $this->countPostView($postId);
        // A failed deletion is said about the post it was for, not the next.
        $this->deleteError = null;

        // Mirrors FeedPage::selectPost's forwarding of the same event/payload for the
        // split-grid path, so the drawer's own scroll-to-target listener (see
        // post-drawer.blade.php) can bring the requested section (e.g. comments) into
        // view once the panel has rendered — same event name/shape, reused rather than
        // inventing a second one.
        $this->dispatch('post-selected', postId: $postId, focus: $focus);
    }

    #[On('clear-selected-post')]
    public function closeOverlay(): void
    {
        $this->isOpen = false;
        $this->postId = null;
        $this->deleteError = null;
    }

    public function deleteSelectedPost(DeletePostAction $deletePostAction): void
    {
        $this->deleteError = null;

        if (! auth()->check() || $this->postId === null) {
            return;
        }

        $postId = $this->postId;
        // An already deleted post too: deleting it again is the action's
        // idempotent case, and its card still has to leave the list.
        $post = Post::withTrashed()->find($postId);

        if ($post === null) {
            // Purged meanwhile: its card leaves the list all the same.
            $this->deleteError = null;
            $this->dispatch('post-deleted', postId: $postId);
            $this->dispatch('clear-selected-post');

            return;
        }

        try {
            $deletePostAction->handle(auth()->user(), $post);
        } catch (CannotDeletePostException $e) {
            $this->deleteError = $e->getMessage();

            return;
        }

        $this->postId = null;
        $this->deleteError = null;
        // The list behind the drawer drops the card, as for a delete from it.
        $this->dispatch('post-deleted', postId: $postId);
        $this->dispatch('clear-selected-post');
    }

    public function placeholder(): View
    {
        return view('livewire.feed.post-drawer-placeholder');
    }

    public function render(
        RatingConfigurationManager $configuration,
        PublishedPostDetailsQuery $publishedPostDetails,
        RatingVotingStateLoader $ratingVotingStates,
    ): View {
        $post = null;

        // The layout draws this panel on every page, the static ones too, which
        // the guest-viewing gate does not cover: with guest viewing off, it shows
        // a guest no post, whatever was selected into it.
        $mayRead = Gate::allows('read', Post::class);

        if ($this->postId !== null && $mayRead) {
            $post = $publishedPostDetails->find($this->postId);
        }

        // An empty panel draws no questions.
        $ratingGroups = $post === null ? new Collection : $configuration->activeGroups();
        $user = auth()->user();

        return view('livewire.feed.post-drawer', [
            'post' => $post,
            'activeRatingGroups' => $ratingGroups,
            // Every question's answers in one read, handed to each question (RatingVoting).
            'ratingVotingStates' => $post !== null && $post->id === $this->drawsQuestionsOf && $ratingGroups->isNotEmpty()
                ? $ratingVotingStates->forPosts(new Collection([$post]), $user instanceof User ? $user : null, $ratingGroups)
                : [],
            'canDeletePost' => $post ? (auth()->user()?->can('deleteFromFeed', $post) ?? false) : false,
            'canReportPost' => $post ? (auth()->user()?->can('report', $post) ?? false) : false,
            'canModeratePost' => $post ? (auth()->user()?->can('hide', $post) ?? false) : false,
            'showSharePanel' => $post?->status === PostStatus::Published,
            'canSeeFollowButton' => $post !== null
                && $post->user !== null
                && auth()->check()
                && auth()->id() !== $post->user_id
                && app(ProjectSettingsManager::class)->featureEnabled('show_follow_buttons'),
        ]);
    }
}
