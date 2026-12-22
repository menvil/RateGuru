<?php

namespace App\Queries\Posts;

use App\Models\MediaAsset;
use App\Models\Post;
use App\Models\User;
use App\Support\Moderation\ErasurePlan;
use Illuminate\Database\Eloquent\Builder;

/**
 * What erasing a post takes with it. Copies are other assets with the same
 * file, stored or uploaded, by their fingerprints: a complaint is about the
 * picture, not about one of the posts that show it. Deleted posts and assets
 * count too, since their files are still there until they are purged.
 */
final readonly class ErasurePlanQuery
{
    public function forPost(Post $post): ErasurePlan
    {
        $asset = $post->image_asset_id === null ? null : MediaAsset::withTrashed()->find($post->image_asset_id);
        $assetIds = $asset === null ? [] : self::ids($this->copiesOf($asset)->pluck('id'));

        return new ErasurePlan(
            assetIds: $assetIds,
            postIds: $assetIds === [] ? [(int) $post->id] : self::ids(Post::withTrashed()->whereIn('image_asset_id', $assetIds)->pluck('id')),
            avatarUserIds: $assetIds === [] ? [] : self::ids(User::query()->whereIn('avatar_asset_id', $assetIds)->pluck('id')),
        );
    }

    /** @return Builder<MediaAsset> the asset and every other with the same file */
    private function copiesOf(MediaAsset $asset): Builder
    {
        $fingerprints = array_values(array_unique(array_filter([$asset->checksum_sha256, $asset->source_sha256])));

        return MediaAsset::withTrashed()->where(fn (Builder $same) => $same
            ->whereKey($asset->id)
            ->when($fingerprints !== [], fn (Builder $copies) => $copies->orWhereIn('checksum_sha256', $fingerprints)->orWhereIn('source_sha256', $fingerprints)));
    }

    /**
     * @param  iterable<mixed>  $ids
     * @return list<int>
     */
    private static function ids(iterable $ids): array
    {
        $ids = array_map(fn (mixed $id): int => (int) $id, [...$ids]);
        sort($ids);

        return $ids;
    }
}
