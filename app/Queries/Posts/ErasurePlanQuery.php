<?php

namespace App\Queries\Posts;

use App\Models\MediaAsset;
use App\Models\MediaVariant;
use App\Models\Post;
use App\Models\User;
use App\Queries\Media\OtherMediaUsesQuery;
use App\Services\Media\MediaFingerprints;
use App\Support\Moderation\ErasurePlan;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * What erasing a post takes with it. Copies are other assets that are the
 * same file by any fingerprint they are known by (MediaFingerprints::of()):
 * uploaded or stored as the same file, or one saved from the site and put
 * back — a complaint is about the picture, not about one of the posts that
 * show it. A copy may lead to another, so they are looked for until no new
 * one appears. Deleted posts and assets count too, since their files are
 * still there until they are purged.
 */
final readonly class ErasurePlanQuery
{
    public function __construct(
        private OtherMediaUsesQuery $otherUses,
    ) {}

    public function forPost(Post $post): ErasurePlan
    {
        $assetIds = $post->image_asset_id === null ? [] : $this->copiesOf((int) $post->image_asset_id);

        return new ErasurePlan(
            assetIds: $assetIds,
            postIds: $assetIds === [] ? [(int) $post->id] : self::ids(Post::withTrashed()->whereIn('image_asset_id', $assetIds)),
            avatarUserIds: $assetIds === [] ? [] : self::ids(User::query()->whereIn('avatar_asset_id', $assetIds)),
            otherUses: $this->otherUses->of($assetIds),
        );
    }

    /** @return list<int> the asset and every other that is the same file */
    private function copiesOf(int $assetId): array
    {
        $ids = [$assetId];

        do {
            $known = count($ids);
            $fingerprints = MediaFingerprints::of($ids);
            $ids = $fingerprints === [] ? $ids : self::ids(MediaAsset::withTrashed()->where(fn (Builder $same) => $same
                ->whereKey($ids)
                ->orWhereIn('checksum_sha256', $fingerprints)
                ->orWhereIn('source_sha256', $fingerprints)
                ->orWhereIn('id', MediaVariant::query()->whereIn('checksum_sha256', $fingerprints)->select('media_asset_id'))));
        } while (count($ids) > $known);

        return $ids;
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return list<int>
     */
    private static function ids(Builder $query): array
    {
        return $query->orderBy('id')
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->values()
            ->all();
    }
}
