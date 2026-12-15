<?php

namespace App\Policies;

use App\Enums\CommentStatus;
use App\Models\Comment;
use App\Models\User;

class CommentPolicy
{
    /**
     * The panel's list of comments: staff's. The panel lets a translator in to
     * translate and nothing else, so it is not shown this list; without this
     * the panel would open it to whoever it lets in.
     */
    public function viewAny(User $user): bool
    {
        return $user->isStaff() && $user->canAccessPrivilegedPanel();
    }

    public function delete(User $user, Comment $comment): bool
    {
        // Author deletion is owner-only. Admins/moderators act through
        // hide/restore — deletion is an authored-content decision, not a
        // moderation shortcut, and there is deliberately no admin delete.
        // Lifecycle capability required: a sanctioned author cannot
        // manage their community content while restricted.
        return $user->canManageContent()
            && $comment->user_id === $user->id;
    }

    /**
     * As for a post: an account that still has voting, on someone else's
     * comment.
     */
    public function vote(User $user, Comment $comment): bool
    {
        return $user->canVote()
            && (int) $comment->user_id !== (int) $user->id;
    }

    public function report(User $user, Comment $comment): bool
    {
        // As for posts: a sanctioned account has lost reporting, and nobody
        // reports what they wrote themselves.
        return $user->canReport()
            && (int) $comment->user_id !== (int) $user->id;
    }

    public function hide(User $user, Comment $comment): bool
    {
        // Only a live, visible comment can be hidden: an author-deleted row
        // has left the moderation lifecycle entirely.
        return $this->canModerate($user)
            && ! $comment->trashed()
            && $comment->status === CommentStatus::Visible;
    }

    public function restore(User $user, Comment $comment): bool
    {
        // Restore only reverses a moderation hide. It must never resurrect
        // an author-deleted comment, and never a finalized removal: finalizing
        // sets moderation_removed_at without soft-deleting, so a finalized
        // comment is still a live Hidden row and the two checks above do not
        // exclude it. RestoreCommentAction and the admin table both refuse
        // one already — this makes the authorization layer agree with them
        // rather than relying on the two below it.
        return $this->canModerate($user)
            && ! $comment->trashed()
            && $comment->status === CommentStatus::Hidden
            && $comment->moderation_removed_at === null;
    }

    /**
     * Finalizing an irreversible moderation removal is Active-Admin-only.
     */
    public function finalizeRemoval(User $user, Comment $comment): bool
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
