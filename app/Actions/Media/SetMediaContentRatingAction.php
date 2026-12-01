<?php

namespace App\Actions\Media;

use App\Enums\ContentRating;
use App\Enums\ContentRatingSource;
use App\Models\MediaAsset;
use App\Models\Post;
use Illuminate\Support\Facades\DB;

/**
 * Sets an asset's content rating, and the rating of every post showing it, in
 * one transaction (docs/architecture/content-rating.md): what the classifiers
 * decided, or what a moderator said.
 *
 * A moderator's word is final: the classifiers never change a rating a
 * moderator set. A moderator may set any rating over anyone's.
 */
final class SetMediaContentRatingAction
{
    /**
     * @param  array<string, float>|null  $scores  the deciding classifiers' scores per category, kept with an automatic rating
     * @return bool whether the rating was set: false when the classifiers would have changed a moderator's
     */
    public function handle(MediaAsset $asset, ContentRating $rating, ContentRatingSource $source, ?array $scores = null): bool
    {
        return DB::transaction(function () use ($asset, $rating, $source, $scores): bool {
            $locked = MediaAsset::withTrashed()->whereKey($asset->id)->lockForUpdate()->first();

            if ($locked === null || ($source === ContentRatingSource::Auto && $locked->content_rating_source === ContentRatingSource::Moderator)) {
                return false;
            }

            $locked->forceFill([
                'content_rating' => $rating,
                'content_rating_source' => $source,
                'content_rated_at' => now(),
                ...($source === ContentRatingSource::Auto ? ['content_scores' => $scores] : []),
            ])->save();

            // A post keeps the time it was last edited: a rating is not an edit,
            // and Content Studio's posts keep the dates they were given.
            Post::withoutTimestamps(fn () => Post::withTrashed()->where('image_asset_id', $locked->id)->update(['content_rating' => $rating]));

            $asset->setRawAttributes($locked->getAttributes(), true);

            return true;
        });
    }
}
