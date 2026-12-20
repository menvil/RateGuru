<?php

namespace App\Livewire\Posts;

use App\Actions\Posts\RestoreDeletedPostAction;
use App\Exceptions\Posts\CannotRestoreDeletedPostException;
use App\Livewire\Concerns\ShowsAPageThatExists;
use App\Models\Post;
use App\Queries\Posts\RecentlyDeletedPostsQuery;
use App\Support\Posts\PostRetention;
use App\Support\View\AppLayoutData;
use Illuminate\Contracts\View\View;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Private self-service surface for the retention window
 * (docs/architecture/post-lifecycle.md): the owner's own author-deleted
 * posts with their restore deadline. Deliberately minimal: no public post
 * links (the posts are publicly gone) and no permanent-delete-now button
 * (hard deletion belongs to the retention purge alone).
 */
final class RecentlyDeletedPostsPage extends Component
{
    use ShowsAPageThatExists;
    use WithPagination;

    public ?string $statusMessage = null;

    /**
     * The title of the post just restored: the page says so in a sentence of
     * its own, with the title read its own way in it.
     */
    public ?string $restoredTitle = null;

    public function restore(int $postId, RestoreDeletedPostAction $restoreAction): void
    {
        $this->restoredTitle = null;

        $post = Post::onlyTrashed()
            ->where('user_id', auth()->id())
            ->find($postId);

        if ($post === null) {
            $this->statusMessage = __('ui.recently_deleted.unavailable');

            return;
        }

        try {
            $restoreAction->handle(auth()->user(), $post);
            // Restoring may empty the current page; land back on a page
            // that still exists.
            $this->resetPage();
            $this->statusMessage = null;
            $this->restoredTitle = $post->title;
        } catch (CannotRestoreDeletedPostException $e) {
            $this->statusMessage = $e->getMessage();
        }
    }

    public function render(RecentlyDeletedPostsQuery $query): View
    {
        $posts = $this->pageThatExists(fn () => $query->forOwner(auth()->user()));

        return view('livewire.posts.recently-deleted-posts-page', [
            'posts' => $posts,
            'retentionDays' => PostRetention::days(),
        ])->layout('layouts.app', app(AppLayoutData::class)->toArray())->title(__('ui.recently_deleted.title'));
    }
}
