<?php

namespace App\Actions\Moderation;

use App\Actions\Moderation\Concerns\LocksAndAuthorizesPostModeration;
use App\Actions\Moderation\Concerns\MovesPostPictures;
use App\Enums\ModerationActionType;
use App\Enums\PostStatus;
use App\Exceptions\Moderation\CannotModeratePostException;
use App\Models\Post;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class HidePostAction
{
    use LocksAndAuthorizesPostModeration;
    use MovesPostPictures;

    public function __construct(
        private readonly CreateModerationLogAction $createModerationLog,
    ) {}

    public function handle(User $moderator, Post $post, ?string $reason = null): void
    {
        if (! Gate::forUser($moderator)->allows('moderate-content')) {
            throw CannotModeratePostException::becauseUserIsNotAllowed();
        }

        // The status check, mutation, and audit log run inside a single
        // transaction with a row lock on the post so a concurrent moderation
        // cannot bypass the state guard between the check and the write.
        DB::transaction(function () use ($moderator, $post, $reason) {
            [$lockedActor, $locked] = $this->lockAndAuthorizePostModeration($moderator, $post, 'moderate-content', PostStatus::Published);

            $fromStatus = $locked->status;

            $persisted = $locked->forceFill([
                'status' => PostStatus::Hidden,
            ])->save();

            if ($persisted !== true) {
                throw CannotModeratePostException::becausePostStatusIsInvalid();
            }

            $this->createModerationLog->handle(
                moderator: $lockedActor,
                action: ModerationActionType::HidePost,
                target: $locked,
                reason: $reason,
                metadata: [
                    'from_status' => $fromStatus->value,
                    'to_status' => PostStatus::Hidden->value,
                ],
            );

            $post->setRawAttributes($locked->getAttributes(), true);
        });

        $this->reconcilePictureAfterCommit($post);
    }
}
