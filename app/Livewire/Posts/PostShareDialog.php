<?php

namespace App\Livewire\Posts;

use App\Models\Post;
use App\Queries\Posts\PublishedPostDetailsQuery;
use App\Support\Settings\ProjectSettingsManager;
use Illuminate\Contracts\View\View;
use Livewire\Component;

/**
 * The page's one share dialog: a post card's Share opens it for its post
 * (`open-share`), so a page carries one set of share buttons instead of a
 * set per card (docs/architecture/performance.md, "One dialog per page").
 * The dialog shows at once and fills in when the post is loaded; a post
 * that is not public, or any post for a guest while guests may not view the
 * site, leaves it empty.
 */
final class PostShareDialog extends Component
{
    public ?int $postId = null;

    public function show(int $postId, PublishedPostDetailsQuery $posts): void
    {
        $this->postId = $posts->isPublished($postId) ? $postId : null;
    }

    public function render(PublishedPostDetailsQuery $posts, ProjectSettingsManager $settings): View
    {
        // Mounted on every page, the static ones too, which a guest reaches while guests may not view the
        // site: checked here, as the post's id is the client's to set, not only where the dialog is opened.
        $mayRead = auth()->check() || $settings->featureEnabled('allow_guest_viewing');
        $post = $this->postId !== null && $mayRead && $settings->featureEnabled('show_share_buttons') ? $posts->find($this->postId) : null;

        return view('livewire.posts.post-share-dialog', ['post' => $post instanceof Post ? $post : null]);
    }
}
