<?php

namespace App\Actions\Moderation;

use App\Enums\ModerationActionType;
use App\Exceptions\Moderation\CannotEraseException;
use App\Models\Concerns\LocksActorForWrite;
use App\Models\MediaAsset;
use App\Models\MediaErasure;
use App\Models\Post;
use App\Models\User;
use App\Queries\Posts\ErasurePlanQuery;
use App\Services\Media\MediaEraser;
use App\Services\Posts\PostGraphDeletionService;
use App\Support\Moderation\ModerationReason;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Erases a post for good, with everything that shows its picture or video
 * (docs/architecture/moderation-content-lifecycle.md, "Erasing everywhere"):
 * for a complaint, someone's private photo, or what the law forbids to keep.
 * The one removal that waits for nothing — no retention period, no open
 * report, no state of the post — because it is what those are kept for.
 *
 * In one transaction: the moderation log says who, when and why, the posts go
 * with their comments, votes and reports, and each file to delete is written
 * down. The files go right after it. What is left is that log and the
 * fingerprints (MediaErasure), by which the same file is refused.
 */
final class ErasePostAction
{
    use LocksActorForWrite;

    /** Pictures and videos erased in 24 hours at most: what a stolen administrator's session could do before it is noticed. */
    public const int DAILY_LIMIT = 50;

    public function __construct(
        private readonly ErasurePlanQuery $plans,
        private readonly PostGraphDeletionService $graphs,
        private readonly MediaEraser $eraser,
        private readonly CreateModerationLogAction $createModerationLog,
    ) {}

    /**
     * @param  string  $signature  the plan the administrator confirmed (ErasurePlan::signature())
     * @return bool whether every file is gone already; false when some are left to media:finish-erasures
     */
    public function handle(User $admin, int $postId, string $reason, string $signature): bool
    {
        $reason = ModerationReason::normalize($reason);

        if ($reason === '') {
            throw CannotEraseException::becauseReasonIsRequired();
        }

        $erasures = DB::transaction(function () use ($admin, $postId, $reason, $signature): array {
            // Lock order: Actor User -> other Users -> Posts, ascending -> their children.
            $actor = $this->lockActor($admin);
            $post = Post::withTrashed()->find($postId);

            if ($post === null) {
                throw CannotEraseException::becausePostIsGone();
            }

            if ($actor === null || ! Gate::forUser($actor)->allows('erase', $post)) {
                throw CannotEraseException::becauseUserIsNotAllowed();
            }

            $plan = $this->plans->forPost($post);

            if (! hash_equals($plan->signature(), $signature)) {
                throw CannotEraseException::becauseContentChanged();
            }

            if (MediaErasure::query()->where('requested_at', '>', now()->subDay())->count() + count($plan->assetIds) > self::DAILY_LIMIT) {
                throw CannotEraseException::becauseOfTheDailyLimit(self::DAILY_LIMIT);
            }

            $assets = MediaAsset::withTrashed()->whereKey($plan->assetIds)->orderBy('id')->get();

            if ($assets->contains(MediaEraser::isBusy(...))) {
                throw CannotEraseException::becauseMediaIsBusy();
            }

            User::query()->whereKey($plan->avatarUserIds)->update(['avatar_asset_id' => null]);
            $posts = Post::withTrashed()->whereKey($plan->postIds)->orderBy('id')->lockForUpdate()->get();

            $log = $this->createModerationLog->handle(
                moderator: $actor,
                action: ModerationActionType::ErasePost,
                target: $post,
                reason: $reason,
                metadata: [
                    'post_ids' => $plan->postIds,
                    'media_asset_ids' => $plan->assetIds,
                    'avatars_removed_of' => $plan->avatarUserIds,
                ],
            );

            foreach ($posts as $shown) {
                $this->graphs->deleteGraph($shown);
            }

            return $assets->map(fn (MediaAsset $asset): MediaErasure => $this->eraser->record($asset->refresh(), (int) $log->id))->all();
        });

        return array_filter($erasures, fn (MediaErasure $erasure): bool => ! $this->eraser->finish($erasure)) === [];
    }
}
