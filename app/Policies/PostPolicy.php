<?php

namespace App\Policies;

use App\Enums\PostStatus;
use App\Models\Post;
use App\Models\User;
use App\Support\Settings\ProjectSettingsManager;
use App\Support\Votes\WaitingVoters;

class PostPolicy
{
    /**
     * The panel's list of posts: staff's. The panel lets a translator in to
     * translate and nothing else, so it is not shown this list; without this
     * the panel would open it to whoever it lets in.
     */
    public function viewAny(User $user): bool
    {
        return $user->isStaff() && $user->canAccessPrivilegedPanel();
    }

    /**
     * Whether published posts may be read here: by a member always, by a guest
     * while guest viewing is on. What the guest-viewing gate keeps on the
     * routes, for what the layout draws on every page, the static ones too —
     * the post panel, the share dialog, the picture viewer.
     */
    public function read(?User $user): bool
    {
        return $user !== null || app(ProjectSettingsManager::class)->featureEnabled('allow_guest_viewing');
    }

    public function create(User $user): bool
    {
        return $user->canCreateContent();
    }

    public function update(User $user, Post $post): bool
    {
        // Editing a draft is authoring: a sanctioned owner may not touch
        // it even though the post never went public.
        return $user->canCreateContent()
            && $post->user_id === $user->id
            && $post->status === PostStatus::Draft;
    }

    public function approve(User $user, Post $post): bool
    {
        return $this->canModerate($user);
    }

    public function reject(User $user, Post $post): bool
    {
        return $this->canModerate($user);
    }

    public function hide(User $user, Post $post): bool
    {
        return $this->canModerate($user)
            && $post->status === PostStatus::Published;
    }

    public function restore(User $user, Post $post): bool
    {
        return $this->canModerate($user);
    }

    /** Saying whether the post's picture is SFW or NSFW, over the classifiers. */
    public function rateContent(User $user, Post $post): bool
    {
        return $this->canModerate($user);
    }

    /**
     * Author deletion is owner-only: admin/moderator roles act through
     * Hide/Restore moderation, never through the author-retention path.
     */
    public function deleteFromFeed(User $user, Post $post): bool
    {
        return $user->canManageContent()
            && (int) $post->user_id === (int) $user->id;
    }

    /**
     * Author self-service restore of an author-deleted post. Owner-only,
     * mirroring deleteFromFeed; distinct from the moderation `restore`
     * ability above, which targets Hidden posts.
     */
    public function restoreDeleted(User $user, Post $post): bool
    {
        return $user->canManageContent()
            && (int) $post->user_id === (int) $user->id;
    }

    public function report(User $user, Post $post): bool
    {
        return $user->canReport()
            && (int) $post->user_id !== (int) $user->id;
    }

    public function vote(User $user, Post $post): bool
    {
        return $user->canVote()
            && (int) $post->user_id !== (int) $user->id;
    }

    /**
     * A vote that waits for an account (docs/architecture/guest-votes.md): a
     * guest's, or an account's that never confirmed an address and may vote
     * once it does — never on its own post. Whether guest votes are on at all
     * is Settings', asked by WaitingVoters; the vote counts later under `vote`.
     */
    public function voteWhileWaiting(?User $user, Post $post): bool
    {
        return $user === null
            || (WaitingVoters::accountWaits($user) && (int) $post->user_id !== (int) $user->id);
    }

    /**
     * Finalizing an irreversible moderation removal is Active-Admin-only:
     * moderators may hide/restore but never finalize
     * (docs/architecture/moderation-content-lifecycle.md).
     */
    public function finalizeRemoval(User $user, Post $post): bool
    {
        return $user->isAdmin()
            && $user->canAccessPrivilegedPanel();
    }

    /**
     * Erasing a post for good, with its files and every copy of them, is an
     * active administrator's, whatever state the post is in
     * (docs/architecture/moderation-content-lifecycle.md).
     */
    public function erase(User $user, Post $post): bool
    {
        return $user->isAdmin()
            && $user->canAccessPrivilegedPanel();
    }

    private function canModerate(User $user): bool
    {
        // Role AND lifecycle: a sanctioned moderator/admin loses
        // moderation capability until restored to Active.
        return ($user->isModerator() || $user->isAdmin())
            && $user->canAccessPrivilegedPanel();
    }
}
