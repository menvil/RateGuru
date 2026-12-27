<?php

namespace App\Actions\Comments;

use App\Actions\Comments\Concerns\RefreshesPostCommentsCount;
use App\Actions\Languages\QueueLanguageCheckAction;
use App\Enums\CommentStatus;
use App\Enums\NoticeKind;
use App\Exceptions\Abuse\RateLimitExceededException;
use App\Exceptions\Comments\CannotCommentException;
use App\Jobs\TellOfReplyJob;
use App\Models\Comment;
use App\Models\Concerns\LocksActorForWrite;
use App\Models\Post;
use App\Models\User;
use App\Notifications\PostCommentedNotification;
use App\Services\Languages\LocalLanguageDetector;
use App\Services\Notifications\LifecycleSafeDatabaseNotifier;
use App\Support\AbuseGuards\ActionRateLimiter;
use App\Support\AbuseGuards\RateLimitKey;
use App\Support\Text\InvisibleEdges;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class AddCommentAction
{
    use LocksActorForWrite;
    use RefreshesPostCommentsCount;

    /** The longest a comment may be — also the bound of a comment Content Studio prepares. */
    public const MAX_BODY_LENGTH = 1000;

    public function __construct(
        private readonly ActionRateLimiter $rateLimiter,
        private readonly LifecycleSafeDatabaseNotifier $safeNotifier,
        private readonly LocalLanguageDetector $languageDetector,
        private readonly QueueLanguageCheckAction $languageChecks,
    ) {}

    /**
     * @param  CarbonImmutable|null  $createdAt  the comment's own date, for its `created_at` and `updated_at` —
     *                                           given by Content Studio's executor alone, for a comment it
     *                                           publishes at the date its plan set; none for everyone else,
     *                                           whose comment is dated as it is written
     *
     * @throws CannotCommentException with the reason why, the commenting limit's included
     */
    public function handle(?User $user, Post $post, string $body, ?Comment $parent = null, ?CarbonImmutable $createdAt = null): Comment
    {
        if ($user === null) {
            throw CannotCommentException::becauseGuest();
        }

        if (! $user->canComment()) {
            throw CannotCommentException::becauseUserIsNotAllowed();
        }

        if (! $post->canReceiveComments()) {
            throw CannotCommentException::becausePostIsNotPublic();
        }

        try {
            $this->rateLimiter->hitOrFail(
                key: RateLimitKey::userAction('comment', $user),
                maxAttempts: (int) config('rate_limits.comment.max_attempts'),
                decaySeconds: (int) config('rate_limits.comment.decay_seconds'),
                message: __('ui.rate_limit.commenting'),
            );
        } catch (RateLimitExceededException $e) {
            throw CannotCommentException::becauseRateLimited($e->getMessage(), $e->retryAfterSeconds());
        }

        // Not trim(): a comment of only a no-break or zero-width space would
        // pass the empty check below and show as a blank comment.
        $body = InvisibleEdges::strip($body);

        if ($body === '') {
            throw CannotCommentException::becauseBodyIsInvalid(__('ui.comments.errors.body_required'));
        }

        if (mb_strlen($body) > self::MAX_BODY_LENGTH) {
            throw CannotCommentException::becauseBodyIsInvalid(__('ui.comments.errors.body_too_long'));
        }

        if ($parent !== null) {
            if (! $parent->exists) {
                throw CannotCommentException::becauseReplyTargetUnavailable();
            }

            if ((int) $parent->post_id !== (int) $post->id || $parent->parent_id !== null) {
                throw CannotCommentException::becauseReplyTargetUnavailable();
            }
        }

        // The comment's language, told on this server before the transaction (CPU work); OpenAI reads it again in
        // the background (languages:work).
        $text = $this->languageDetector->read($body);

        $comment = DB::transaction(function () use ($user, $post, $body, $parent, $createdAt, $text) {
            // Lock order: Actor User -> Post -> parent Comment -> insert
            // (docs/architecture/user-lifecycle.md). Every pre-check above
            // ran on possibly stale instances: an admin sanction, an author
            // delete or a moderation hide may have landed since.
            $lockedActor = $this->lockActor($user);

            if ($lockedActor === null || ! $lockedActor->canComment()) {
                throw CannotCommentException::becauseUserIsNotAllowed();
            }

            $lockedPost = Post::withTrashed()
                ->whereKey($post->id)
                ->lockForUpdate()
                ->first();

            if ($lockedPost === null || ! $lockedPost->canReceiveComments()) {
                throw CannotCommentException::becausePostIsNotPublic();
            }

            // The pre-transaction parent checks above are only a fast path:
            // the parent may be deleted or hidden between validation and
            // insert. Re-read it under lock and revalidate every reply-target
            // condition (same post, top-level, not author-deleted, Visible)
            // so a reply can never be created beneath a parent that became a
            // tombstone during this request — the losing side of that race
            // must fail, not silently attach to removed content.
            if ($parent !== null) {
                $lockedParent = Comment::query()
                    ->whereKey($parent->id)
                    ->where('post_id', $post->id)
                    ->whereNull('parent_id')
                    ->where('status', CommentStatus::Visible)
                    ->lockForUpdate()
                    ->first();

                if ($lockedParent === null) {
                    throw CannotCommentException::becauseReplyTargetUnavailable();
                }
            }

            $comment = Comment::create([
                'user_id' => $user->id,
                'post_id' => $post->id,
                'parent_id' => $parent?->id,
                'body' => $body,
                'status' => CommentStatus::Visible,
                'language' => $text->language(),
                // A date given is the comment's own, kept as given; otherwise Eloquent dates it now.
                ...($createdAt !== null ? ['created_at' => $createdAt, 'updated_at' => $createdAt] : []),
            ]);

            $this->languageChecks->forComment($comment, $text);

            $this->refreshCommentsCount($lockedPost);

            return $comment;
        });

        $replyIsTold = false;

        if ($parent !== null) {
            try {
                // In the background, once everything around this is committed: it locks the rows of everyone it tells.
                TellOfReplyJob::dispatch((int) $comment->id)->afterCommit();
                $replyIsTold = true;
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        // An author whose own comment was answered under their own post is told of the reply, and of nothing more —
        // unless they switched replies off, and it is a comment on their post like any other.
        $toldOfTheReply = $replyIsTold && (int) $parent->user_id === (int) $post->user_id
            && ($post->user?->wantsNotice(NoticeKind::CommentReplies) ?? false);

        if ($post->user_id !== $user->id && ! $toldOfTheReply) {
            try {
                // Identity-bearing DB notification: serialized against
                // anonymization, constructed from the FRESH locked actor.
                $this->safeNotifier->sendTogether(
                    recipientId: (int) $post->user_id,
                    identitySourceId: (int) $user->id,
                    together: PostCommentedNotification::together($post),
                    commentId: (int) $comment->id,
                    notification: fn (User $freshActor, array $others) => new PostCommentedNotification(
                        post: $post,
                        comment: $comment,
                        actor: $freshActor,
                        others: $others,
                    ),
                );
            } catch (Throwable $exception) {
                report($exception);

                Log::error('Failed to send post commented notification.', [
                    'post_id' => $post->id,
                    'comment_id' => $comment->id,
                    'actor_id' => $user->id,
                    'exception' => $exception->getMessage(),
                ]);
            }
        }

        return $comment;
    }
}
