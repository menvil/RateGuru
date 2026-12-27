<?php

namespace App\Services\Media;

use App\Enums\PostStatus;
use App\Enums\StudioPlanStatus;
use App\Models\EngagementMedal;
use App\Models\EngagementMedalTier;
use App\Models\Game;
use App\Models\GameResultProfile;
use App\Models\GameRoundOption;
use App\Models\MediaAsset;
use App\Models\Post;
use App\Models\StudioPlan;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Whether a MediaAsset is still owned by anything, checked against the real
 * foreign-key usages that exist in this app — posts.image_asset_id,
 * users.avatar_asset_id, studio_plans.image_asset_id (a Content Studio
 * plan's photo, before any post has it), and the pictures of Growth → Games:
 * a game's cover, a round option's upload, a result profile's share image,
 * and the uploads a published game version keeps (game_version_assets). A
 * post's picture shown in a game is not a game's reference: the post owns it.
 * Deliberately not
 * reflection/schema-driven: a hardcoded, explicit check of the actual
 * references that exist, not a generic "scan every table for this column
 * name" mechanism.
 *
 * Not final: DeleteUserAccountActionMediaLifecycleTest binds an anonymous
 * subclass to simulate a mid-transaction release failure without
 * reflection, matching how MediaStorage's test doubles work elsewhere in
 * this codebase. There is still exactly one real implementation.
 */
class MediaReferenceChecker
{
    /** The states of a post that left the site: its picture is served to nobody. */
    public const array REMOVED = [PostStatus::Hidden, PostStatus::Rejected, PostStatus::Deleted];

    public function isReferenced(MediaAsset $asset): bool
    {
        // withTrashed(): a soft-deleted-but-restorable post must still count
        // as referencing its image — the default query scope excludes
        // trashed rows, which would make every soft-deleted post's image
        // look orphaned the instant the post itself is soft-deleted, even
        // though the post (and its image) may still be restored.
        return Post::withTrashed()->where('image_asset_id', $asset->id)->exists()
            || User::where('avatar_asset_id', $asset->id)->exists()
            || StudioPlan::query()->where('image_asset_id', $asset->id)->exists()
            || Game::query()->where('cover_asset_id', $asset->id)->exists()
            || GameRoundOption::query()->where('asset_id', $asset->id)->exists()
            || GameResultProfile::query()->where('share_asset_id', $asset->id)->exists()
            || EngagementMedal::query()->where('art_asset_id', $asset->id)->exists()
            || EngagementMedalTier::query()->where('art_asset_id', $asset->id)->exists()
            || $asset->gameVersions()->exists();
    }

    /**
     * Whether anything may still show the asset: everything isReferenced()
     * counts but a post that left the site (REMOVED) — a moderator hid it, its
     * removal perhaps finalised, or rejected it, or its author deleted it —
     * which nobody outside moderation sees,
     * and a Content Studio plan done with — completed, its post made, or
     * cancelled — which shows its photo to no one: the test
     * MediaLifecycleService::withdraw() takes a picture off the public disk
     * by, and reinstate() puts it back by. Their references stay: purging
     * still waits for them.
     */
    public function isServedBeyondRemovedPosts(MediaAsset $asset): bool
    {
        return Post::withTrashed()->where('image_asset_id', $asset->id)->whereNotIn('status', self::REMOVED)->exists()
            || User::where('avatar_asset_id', $asset->id)->exists()
            || StudioPlan::query()->where('image_asset_id', $asset->id)->whereNotIn('status', [StudioPlanStatus::Completed, StudioPlanStatus::Cancelled])->exists()
            || Game::query()->where('cover_asset_id', $asset->id)->exists()
            || GameRoundOption::query()->where('asset_id', $asset->id)->exists()
            || GameResultProfile::query()->where('share_asset_id', $asset->id)->exists()
            || EngagementMedal::query()->where('art_asset_id', $asset->id)->exists()
            || EngagementMedalTier::query()->where('art_asset_id', $asset->id)->exists()
            || $asset->gameVersions()->exists();
    }

    /**
     * Batched form of isReferenced(), for chunked reporting callers
     * (media:audit) that would otherwise issue a query per source and asset.
     * One query per source, regardless of how many ids are passed — and none
     * for no ids at all.
     *
     * @param  Collection<int, int>  $assetIds
     * @return Collection<int, int> the subset of $assetIds that are
     *                              referenced by something, keyed by value
     *                              so callers can check membership with
     *                              ->has($id)
     */
    public function referencedAssetIds(Collection $assetIds): Collection
    {
        if ($assetIds->isEmpty()) {
            return new Collection;
        }

        return Post::withTrashed()->whereIn('image_asset_id', $assetIds)->pluck('image_asset_id')
            ->merge(User::whereIn('avatar_asset_id', $assetIds)->pluck('avatar_asset_id'))
            ->merge(StudioPlan::query()->whereIn('image_asset_id', $assetIds)->pluck('image_asset_id'))
            ->merge(Game::query()->whereIn('cover_asset_id', $assetIds)->pluck('cover_asset_id'))
            ->merge(GameRoundOption::query()->whereIn('asset_id', $assetIds)->pluck('asset_id'))
            ->merge(GameResultProfile::query()->whereIn('share_asset_id', $assetIds)->pluck('share_asset_id'))
            ->merge(EngagementMedal::query()->whereIn('art_asset_id', $assetIds)->pluck('art_asset_id'))
            ->merge(EngagementMedalTier::query()->whereIn('art_asset_id', $assetIds)->pluck('art_asset_id'))
            ->merge(MediaAsset::withTrashed()->whereIn('id', $assetIds)->whereHas('gameVersions')->pluck('id'))
            ->unique()
            ->flip();
    }
}
