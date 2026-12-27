<?php

namespace App\Actions\Notifications;

use App\Enums\CommentStatus;
use App\Enums\NoticeKind;
use App\Models\Comment;
use App\Models\Post;
use App\Models\User;
use App\Notifications\CommentRepliedNotification;
use App\Services\Notifications\LifecycleSafeDatabaseNotifier;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Tells of a new reply: the author of the comment it is under, and everyone who replied there before. Never the replier,
 * and never the post's author as one who replied before — of every comment on their post they are told already
 * (AddCommentAction), unless they switched that off.
 */
final readonly class TellOfReplyAction
{
    public function __construct(private LifecycleSafeDatabaseNotifier $notifier) {}

    /**
     * Safe to repeat: whoever was told of this reply, or of a later one there, is not told again
     * (LifecycleSafeDatabaseNotifier::sendTogether()).
     *
     * @throws Throwable the last failure, once everyone else was told
     */
    public function handle(Comment $reply): void
    {
        $post = $reply->post;
        $comment = $reply->parent;

        // Deleted or hidden by the time this runs: there is nothing left to be told of.
        if ($comment === null || $post === null || ! $post->canReceiveComments() || ! $reply->canReceiveVotes()) {
            return;
        }

        $failed = null;

        foreach ($this->members($post, $comment, $reply) as $member) {
            try {
                // Identity-bearing, as every notice that names someone: under the locks of both.
                $this->notifier->sendTogether(
                    recipientId: $member,
                    identitySourceId: (int) $reply->user_id,
                    together: CommentRepliedNotification::together($reply),
                    commentId: (int) $reply->id,
                    notification: fn (User $replier, array $others) => new CommentRepliedNotification(
                        post: $post,
                        reply: $reply,
                        actor: $replier,
                        toTheCommentsAuthor: $member === (int) $comment->user_id,
                        others: $others,
                    ),
                );
            } catch (Throwable $exception) {
                $failed = $exception;
            }
        }

        if ($failed !== null) {
            throw $failed;
        }
    }

    /**
     * The comment's author first, then those who replied before.
     *
     * @return Collection<int, int>
     */
    private function members(Post $post, Comment $comment, Comment $reply): Collection
    {
        $author = (int) $comment->user_id;
        $replier = (int) $reply->user_id;
        $postsAuthor = $post->user?->wantsNotice(NoticeKind::PostComments) ? (int) $post->user_id : $replier;

        return Comment::query()
            ->where('parent_id', $comment->id)
            ->where('status', CommentStatus::Visible)
            ->where('id', '<', $reply->id)
            ->whereNotIn('user_id', array_unique([$replier, $author, $postsAuthor]))
            ->distinct()
            ->orderBy('user_id')
            ->pluck('user_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->when($author !== $replier, fn (Collection $members): Collection => $members->prepend($author))
            ->values();
    }
}
