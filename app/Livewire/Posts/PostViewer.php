<?php

namespace App\Livewire\Posts;

use App\Models\Post;
use App\Queries\Posts\PublishedPostDetailsQuery;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;

/**
 * The page's one full-screen viewer: a post card's picture opens it for its
 * post (`open-post-viewer`), so a page carries one viewer instead of one per
 * card (docs/architecture/performance.md, "One dialog per page"). The viewer
 * shows at once, with the card's title, and fills in when the post is loaded;
 * a post that is not public, or any post for a guest while guests may not
 * view the site, leaves it empty.
 */
final class PostViewer extends Component
{
    /** The post last asked for, as asked: what the dialog shows only once it answers for it. */
    public ?int $requestedId = null;

    /** That post, when it may be shown; null for one that is not public, or for a guest kept out. */
    public ?int $postId = null;

    /**
     * The opening the dialog last answered, as the page numbered it: what the dialog shows only for the
     * opening on screen, so a request that failed — for another post, or for the same one again — leaves the
     * placeholder rather than what an earlier opening showed.
     */
    public int $answered = 0;

    public function show(int $postId, int $opening, PublishedPostDetailsQuery $posts): void
    {
        $this->requestedId = $postId;
        $this->answered = $opening;
        // Decided before anything is said: a guest kept out learns nothing of the post.
        $this->postId = Gate::allows('read', Post::class) && $posts->isPublished($postId) ? $postId : null;
    }

    public function render(PublishedPostDetailsQuery $posts): View
    {
        // Mounted on every page, the static ones too, which a guest reaches while guests may not view the
        // site: checked here too, as the post's id is the client's to set, not only where the viewer is opened.
        $post = $this->postId !== null && Gate::allows('read', Post::class) ? $posts->find($this->postId) : null;

        return view('livewire.posts.post-viewer', ['post' => $post instanceof Post ? $post : null]);
    }
}
