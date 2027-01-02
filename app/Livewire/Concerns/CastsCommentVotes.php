<?php

namespace App\Livewire\Concerns;

use App\Actions\Votes\VoteCommentAction;
use App\Enums\AuthTrigger;
use App\Enums\VoteType;
use App\Exceptions\Votes\CannotVoteCommentException;
use App\Models\Comment;
use App\Support\Observability\GuestVoteAttemptLog;

/**
 * A comment's up and down vote as its buttons cast it, for the section that draws the comments (CommentsSection).
 * Used beside OpensAuthModal.
 */
trait CastsCommentVotes
{
    /**
     * @param  Comment|null  $comment  the comment as it is now; null once it is gone
     * @return string what to say beside the buttons, '' once the vote is in
     */
    private function castCommentVote(int $commentId, ?Comment $comment, VoteType $type): string
    {
        // Refused below, by VoteCommentAction; only recorded here.
        if (auth()->guest()) {
            app(GuestVoteAttemptLog::class)->record('comment', ['comment_id' => $commentId, 'vote' => $type->value]);
        }

        if ($comment === null) {
            return __('ui.comments.unavailable');
        }

        try {
            app(VoteCommentAction::class)->handle(auth()->user(), $comment, $type);
        } catch (CannotVoteCommentException $e) {
            if (! $e->isGuest()) {
                return $e->getMessage();
            }

            // The guest refusal comes before the comment's own checks. Signing in cannot make a hidden comment, or
            // one on a post that is gone, votable again: that is the answer then, as a member gets it, not the
            // sign-in dialog.
            if (! $comment->canReceiveVotes() || $comment->post?->canReceiveVotes() !== true) {
                return CannotVoteCommentException::becauseCommentIsNotVisible()->getMessage();
            }

            $this->askGuestToAuthenticate(AuthTrigger::CommentVote);

            return $e->getMessage();
        }

        return '';
    }
}
