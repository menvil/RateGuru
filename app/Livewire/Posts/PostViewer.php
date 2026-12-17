<?php

namespace App\Livewire\Posts;

use App\Models\Post;
use App\Queries\Posts\PublishedPostDetailsQuery;
use App\Support\Settings\ProjectSettingsManager;
use Illuminate\Contracts\View\View;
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
    public ?int $postId = null;

    public function show(int $postId, PublishedPostDetailsQuery $posts): void
    {
        $this->postId = $posts->isPublished($postId) ? $postId : null;
    }

    public function render(PublishedPostDetailsQuery $posts, ProjectSettingsManager $settings): View
    {
        // Mounted on every page, the static ones too, which a guest reaches while guests may not view the
        // site: checked here, as the post's id is the client's to set, not only where the viewer is opened.
        $mayRead = auth()->check() || $settings->featureEnabled('allow_guest_viewing');
        $post = $this->postId !== null && $mayRead ? $posts->find($this->postId) : null;

        return view('livewire.posts.post-viewer', ['post' => $post instanceof Post ? $post : null]);
    }
}
