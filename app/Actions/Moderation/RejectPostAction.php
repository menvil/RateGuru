<?php

namespace App\Actions\Moderation;

use App\Actions\Moderation\Concerns\LocksAndAuthorizesPostModeration;
use App\Actions\Posts\Concerns\MovesPostPictures;
use App\Enums\ModerationActionType;
use App\Enums\PostStatus;
use App\Exceptions\Moderation\CannotModeratePostException;
use App\Models\Post;
use App\Models\User;
use App\Notifications\PostRejectedNotification;
use Illuminate\Support\Facades\DB;
use Throwable;

final class RejectPostAction
{
    use LocksAndAuthorizesPostModeration;
    use MovesPostPictures;

    public function __construct(
        private readonly CreateModerationLogAction $createModerationLog,
    ) {}

    public function handle(User $moderator, Post $post, ?string $reason = null): void
    {
        if (! $moderator->can('reject', $post)) {
            throw CannotModeratePostException::becauseUserIsNotAllowed();
        }

        // The status check, mutation, and audit log run inside a single
        // transaction with a row lock on the post so a concurrent moderation
        // cannot bypass the state guard between the check and the write.
        DB::transaction(function () use ($moderator, $post, $reason) {
            [$lockedActor, $locked] = $this->lockAndAuthorizePostModeration($moderator, $post, 'reject', PostStatus::Pending);

            $fromStatus = $locked->status;

            $persisted = $locked->forceFill([
                'status' => PostStatus::Rejected,
                'needs_review' => false,
            ])->save();

            if ($persisted !== true) {
                throw CannotModeratePostException::becausePostStatusIsInvalid();
            }

            $this->createModerationLog->handle(
                moderator: $lockedActor,
                action: ModerationActionType::RejectPost,
                target: $locked,
                reason: $reason,
                metadata: [
                    'from_status' => $fromStatus->value,
                    'to_status' => PostStatus::Rejected->value,
                ],
            );

            $post->setRawAttributes($locked->getAttributes(), true);
        });

        if ($post->user_id !== $moderator->id) {
            try {
                $post->user?->notify(new PostRejectedNotification($post));
            } catch (Throwable $exception) {
                // The post is rejected all the same.
                report($exception);
            }
        }

        $this->reconcilePictureAfterCommit($post);
    }
}
