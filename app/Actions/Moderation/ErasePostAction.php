<?php

namespace App\Actions\Moderation;

use App\Enums\ModerationActionType;
use App\Exceptions\Moderation\CannotEraseException;
use App\Models\Concerns\LocksActorForWrite;
use App\Models\MediaAsset;
use App\Models\MediaErasure;
use App\Models\ModerationLog;
use App\Models\Post;
use App\Models\User;
use App\Queries\Posts\ErasurePlanQuery;
use App\Services\Media\MediaEraser;
use App\Services\Media\MediaFingerprints;
use App\Services\Media\MediaLifecycleService;
use App\Services\Posts\ErasedPostTraces;
use App\Services\Posts\PostGraphDeletionService;
use App\Support\Moderation\ErasurePlan;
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

    /** Erasures in 24 hours at most: what a stolen administrator's session could do before it is noticed. */
    public const int DAILY_LIMIT = 50;

    public function __construct(
        private readonly ErasurePlanQuery $plans,
        private readonly PostGraphDeletionService $graphs,
        private readonly MediaEraser $eraser,
        private readonly MediaFingerprints $fingerprints,
        private readonly ErasedPostTraces $traces,
        private readonly CreateModerationLogAction $createModerationLog,
    ) {}

    /**
     * All that erasing the post takes with it, for the administrator to
     * confirm. The fingerprints of its picture, and of each copy found, are
     * read first where they are not recorded yet: without them a copy is
     * missed, and nothing would refuse the file afterwards. Each under the
     * lock its files are moved under, so that none is looked for where it was.
     *
     * @throws CannotEraseException when a file of it is being moved or made right now
     */
    public function plan(Post $post): ErasurePlan
    {
        $found = array_filter([$post->image_asset_id]);
        $read = [];

        do {
            foreach (array_diff($found, $read) as $assetId) {
                $done = MediaLifecycleService::assetFilesLock((int) $assetId)->get(function () use ($assetId): bool {
                    $asset = MediaAsset::withTrashed()->find($assetId);

                    if ($asset !== null) {
                        $this->fingerprints->recordAllOf($asset);
                    }

                    return true;
                });

                if ($done !== true) {
                    throw CannotEraseException::becauseMediaIsBusy();
                }
            }

            [$read, $plan] = [$found, $this->plans->forPost($post)];
            $found = $plan->assetIds;
        } while (array_diff($found, $read) !== []);

        return $plan;
    }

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

        $post = Post::withTrashed()->find($postId);

        if ($post === null) {
            throw CannotEraseException::becausePostIsGone();
        }

        $expected = $this->plans->forPost($post);

        $erasures = DB::transaction(function () use ($admin, $post, $expected, $reason, $signature): array {
            // Lock order: Actor User -> other Users -> media assets -> Posts, each ascending -> their children: as a
            // post made of a stored picture (CreatePostAction) and a content rating take them. Nothing is read before
            // they are held, so what is read next is what is there now, on a database that keeps a snapshot too.
            $actor = $this->lockActor($admin);
            User::query()->whereKey($expected->avatarUserIds)->orderBy('id')->lockForUpdate()->get(['id']);
            $assets = MediaAsset::withTrashed()->whereKey($expected->assetIds)->orderBy('id')->lockForUpdate()->get();
            $posts = Post::withTrashed()->whereKey($expected->postIds)->orderBy('id')->lockForUpdate()->get();
            $post = $posts->firstWhere('id', $post->id);

            if ($post === null) {
                throw CannotEraseException::becausePostIsGone();
            }

            if ($actor === null || ! Gate::forUser($actor)->allows('erase', $post)) {
                throw CannotEraseException::becauseUserIsNotAllowed();
            }

            if (ModerationLog::query()->where('action', ModerationActionType::ErasePost)->where('created_at', '>', now()->subDay())->count() >= self::DAILY_LIMIT) {
                throw CannotEraseException::becauseOfTheDailyLimit(self::DAILY_LIMIT);
            }

            // Nobody can make another post of the picture now: what goes is what was confirmed.
            $plan = $this->plans->forPost($post);

            if (! hash_equals($plan->signature(), $signature) || $plan->signature() !== $expected->signature()) {
                throw CannotEraseException::becauseContentChanged();
            }

            if ($assets->contains(MediaEraser::isBusy(...))) {
                throw CannotEraseException::becauseMediaIsBusy();
            }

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

            User::query()->whereKey($plan->avatarUserIds)->update(['avatar_asset_id' => null]);
            $this->traces->forget($plan->postIds, $plan->assetIds);

            foreach ($posts as $shown) {
                $this->graphs->deleteGraph($shown);
            }

            return $assets->map(fn (MediaAsset $asset): MediaErasure => $this->eraser->record($asset->refresh(), (int) $log->id))->all();
        });

        return array_filter($erasures, fn (MediaErasure $erasure): bool => ! $this->eraser->finish($erasure)) === [];
    }
}
